<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates;

use App\Facades\Notifier;
use App\Models\Server;
use App\Notifications\GenericNotification;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Shell;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Throwable;

/**
 * Finds out whether the images of a server's containers have updates, and keeps the answer with its time.
 *
 * Two questions per image. Is there a newer image for the same tag: the digest the registry has for the tag is
 * compared with the digest Docker recorded when it pulled the image. And is there a newer version: the tags of
 * the registry are searched for ones of the same kind above the tag in use. Nothing is pulled and nothing changes.
 *
 * No answer is ever an error of the page: an image that cannot be asked about is "unknown", with the reason.
 */
class UpdateChecker
{
    public function __construct(private readonly Registry $registry) {}

    public function check(Server $server, DockerServer $record): DockerServer
    {
        if (! $record->hasDocker() || $record->status !== DockerServer::CHECKED) {
            return $record;
        }

        $before = $record->outdatedImages();
        $known = $record->updates_checked_at !== null;
        $updates = [];
        $ask = [];

        foreach ($this->imagesInUse($record) as $name => $ids) {
            $updates[$name] = $this->local($record, (string) $name, $ids);

            if ($updates[$name]['state'] === null) {
                $ask[] = (string) $name;
            }
        }

        $remote = $ask === [] ? [] : $this->askServer($server, $ask);

        foreach ($ask as $name) {
            $image = ImageReference::parse($name);
            $answer = $remote[$name] ?? ['digest' => null, 'reason' => 'The server was not asked.'];
            $source = 'server';

            // Where the server cannot tell (no buildx, or its question failed), Vito asks the registry itself.
            if ($answer['digest'] === null && $image !== null) {
                try {
                    $answer = ['digest' => $this->registry->digest($image), 'reason' => null];
                    $source = 'registry';
                } catch (RegistryException $exception) {
                    $answer['reason'] = trim(($answer['reason'] ?? '').' '.$exception->getMessage());
                }
            }

            $updates[$name] = [
                ...$updates[$name],
                'state' => match (true) {
                    $answer['digest'] === null => DockerServer::UNKNOWN,
                    in_array($answer['digest'], $updates[$name]['local_digests'], true) => DockerServer::CURRENT,
                    default => DockerServer::OUTDATED,
                },
                'remote_digest' => $answer['digest'],
                'source' => $answer['digest'] === null ? null : $source,
                'reason' => $answer['digest'] === null ? mb_substr((string) $answer['reason'], 0, 400) : null,
            ];
        }

        foreach ($updates as $name => $update) {
            $updates[$name] = [...$update, ...$this->versions((string) $name, $update['state']), 'checked_at' => now()->toIso8601String()];
        }

        $record->forceFill(['updates' => $updates, 'updates_checked_at' => now()])->save();

        $new = array_values(array_diff($record->outdatedImages(), $before));

        if ($known && $new !== [] && config('docker-overview.notify_on_new_updates', true)) {
            rescue(fn () => Notifier::send($server, new GenericNotification(
                "Newer Docker images on {$server->name}: ".implode(', ', $new).'. '.Urls::index(['show' => 'outdated']),
            )), report: false);
        }

        return $record;
    }

    /**
     * The images the containers name, each with the IDs of the images that are actually running under that name.
     * After a pull without "up" a container still runs the old image, so a name can stand for more than one.
     *
     * @return array<string, list<string>>
     */
    private function imagesInUse(DockerServer $record): array
    {
        $images = [];

        foreach ($record->containerList() as $container) {
            $name = (string) ($container['image'] ?? '');

            if ($name !== '') {
                $images[$name] ??= [];
                $images[$name][] = (string) ($container['image_id'] ?? '');
            }
        }

        return array_map(fn (array $ids): array => array_values(array_unique($ids)), $images);
    }

    /**
     * What can be said about an image without asking anyone. The state stays null where a registry has to be asked.
     *
     * @param  list<string>  $ids
     * @return array{state: ?string, reason: ?string, local_digests: list<string>, remote_digest: ?string, source: ?string}
     */
    private function local(DockerServer $record, string $name, array $ids): array
    {
        $entry = fn (?string $state, ?string $reason = null, array $digests = []): array => [
            'state' => $state, 'reason' => $reason, 'local_digests' => $digests, 'remote_digest' => null, 'source' => null,
        ];

        $image = Shell::validImage($name) ? ImageReference::parse($name) : null;
        $recorded = collect($ids)->map(fn (string $id): array => ($record->images ?? [])[$id]['repo_digests'] ?? []);

        // Built on the server or loaded from a file: Docker recorded no registry for it.
        if ($image === null || $recorded->contains(fn (array $digests): bool => $digests === [])) {
            return $entry(DockerServer::LOCAL);
        }

        if ($image->digest !== null) {
            return $entry(DockerServer::PINNED, 'The container names its image by digest, so it never changes by itself.');
        }

        // Per running image the digests it was pulled with from this repository. All of them have to be the
        // registry's present one for the image to count as current, so only what they share is kept.
        $perImage = $recorded->map(fn (array $digests): array => array_values(array_filter(array_map($image->digestIn(...), $digests))));

        if ($perImage->contains(fn (array $digests): bool => $digests === [])) {
            // It has a digest, but of another repository: it was tagged on the server under this name.
            return $entry(DockerServer::LOCAL);
        }

        // Two containers of the same name on different images share none: one of them is behind for certain.
        return $entry(null, null, $perImage->reduce(fn (?array $shared, array $digests): array => $shared === null ? $digests : array_values(array_intersect($shared, $digests))) ?? []);
    }

    /**
     * Have the server ask the registries: it is signed in where its images are private, and it is the one whose
     * pulls count against a registry's limit anyway.
     *
     * @param  list<string>  $names
     * @return array<string, array{digest: ?string, reason: ?string}>
     */
    private function askServer(Server $server, array $names): array
    {
        try {
            $sections = Shell::sections($server->ssh()->exec($this->script($names), timeout: 300));
        } catch (Throwable $exception) {
            return array_fill_keys($names, ['digest' => null, 'reason' => 'The server could not be asked: '.mb_substr($exception->getMessage(), 0, 200)]);
        }

        $answers = [];

        foreach ($names as $index => $name) {
            $answers[$name] = match (true) {
                array_key_exists('no_buildx', $sections) => ['digest' => null, 'reason' => 'The server has no "docker buildx" to ask the registry with.'],
                array_key_exists("digest:{$index}", $sections) => $this->parseManifest($sections["digest:{$index}"]),
                default => ['digest' => null, 'reason' => 'The server gave no answer for this image.'],
            };
        }

        return $answers;
    }

    /**
     * @param  list<string>  $names
     */
    public function script(array $names): string
    {
        $marker = Shell::MARKER;
        $locate = Shell::locateDocker();
        $questions = '';

        foreach ($names as $index => $name) {
            if (Shell::validImage($name)) {
                $questions .= "echo \"{$marker}digest:{$index}\"; dkt 30 buildx imagetools inspect ".escapeshellarg($name)." --format '{{json .Manifest}}' 2>&1 | tail -c 60000 || true; echo\n";
            }
        }

        return <<<BASH
        {$locate}
        if dk buildx version >/dev/null 2>&1; then :
        {$questions}
        else echo "{$marker}no_buildx"; fi
        echo "{$marker}end"
        BASH;
    }

    /**
     * What `docker buildx imagetools inspect --format '{{json .Manifest}}'` said: the digest, or why there is none.
     *
     * @return array{digest: ?string, reason: ?string}
     */
    public function parseManifest(string $output): array
    {
        $manifest = json_decode(trim($output), true);

        if (! is_array($manifest)) {
            $manifest = Shell::jsonLines($output)[0] ?? null;
        }

        $digest = is_array($manifest) ? ($manifest['digest'] ?? null) : null;

        if (is_string($digest) && preg_match('/\Asha256:[a-f0-9]{64}\z/', $digest) === 1) {
            return ['digest' => $digest, 'reason' => null];
        }

        $said = trim((string) preg_replace('/\s+/', ' ', $output));

        return ['digest' => null, 'reason' => match (true) {
            $said === '' => 'The registry did not answer the server in time.',
            (bool) preg_match('/toomanyrequests|rate limit|429/i', $said) => 'The registry limits the requests of the server at the moment.',
            (bool) preg_match('/unauthorized|denied|authentication required|401|403/i', $said) => 'The registry wants a sign-in the server does not have for this image.',
            (bool) preg_match('/not found|manifest unknown|404/i', $said) => 'The registry does not know this image or tag.',
            default => 'The server could not ask the registry: '.mb_substr($said, 0, 200),
        }];
    }

    /**
     * Newer version tags of the same kind, where the tag is a version and the registry can be asked.
     *
     * @return array{newer: list<string>, newest: ?string, tags_reason: ?string}
     */
    private function versions(string $name, ?string $state): array
    {
        $none = ['newer' => [], 'newest' => null, 'tags_reason' => null];
        $image = ImageReference::parse($name);

        if ($image === null || $image->tag === null || $state === DockerServer::LOCAL || ! TagShape::isVersion($image->tag)) {
            return $none;
        }

        try {
            $newer = TagShape::newer($image->tag, $this->registry->tags($image, TagShape::hint($image->tag)));
        } catch (RegistryException $exception) {
            return [...$none, 'tags_reason' => $exception->getMessage()];
        }

        return ['newer' => array_slice($newer, 0, 10), 'newest' => $newer[0] ?? null, 'tags_reason' => null];
    }
}
