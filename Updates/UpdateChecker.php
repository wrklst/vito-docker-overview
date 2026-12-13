<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates;

use App\Facades\Notifier;
use App\Models\Server;
use App\Notifications\GenericNotification;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Control\Shell;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Finds out whether the images of a server's containers have updates, and keeps the answer with its time.
 *
 * Two questions per image. Is there a newer image for the same tag: the digest the registry has for the tag is
 * compared with the digest Docker recorded when it pulled the image. And is there a newer version: the tags of
 * the registry are searched for ones of the same kind above the tag in use. Nothing is pulled and nothing changes.
 *
 * Who asks for the digest. Vito asks first, with a HEAD request and without signing in: that works for every
 * public image and Docker Hub does not count it against its limit on pulls. Where the registry refuses Vito or
 * Vito may not ask it (a private image, a registry on the server's own network), the server asks, with the
 * sign-in it has: `docker buildx imagetools inspect --raw`, one request, of which the checksum is the digest.
 *
 * An image nobody knows is a local one. Whether Docker recorded a digest for an image says nothing about that:
 * with the containerd image store an image built on the server has one, too.
 *
 * No answer is ever an error of the page: an image that cannot be asked about is "unknown", with the reason. A
 * registry that limits requests is left alone, and what was known about its images stays.
 */
class UpdateChecker
{
    /** What the server's own question ended with, besides the kinds of RegistryException. */
    private const string NO_BUILDX = 'no_buildx';

    public function __construct(private readonly Registry $registry) {}

    public function check(Server $server, DockerServer $record): DockerServer
    {
        if (! $record->hasDocker() || $record->status !== DockerServer::CHECKED) {
            return $record;
        }

        $before = $record->outdatedImages();
        $previous = $record->updates ?? [];
        $known = $record->updates_checked_at !== null;
        $updates = [];
        $answers = [];

        foreach ($this->imagesInUse($record) as $name => $ids) {
            $name = (string) $name;
            $updates[$name] = $this->local($record, $name, $ids);

            if ($updates[$name]['state'] === null) {
                $answers[$name] = $this->askRegistry($name);
            }
        }

        // What Vito could not find out and the server may know better.
        $forServer = array_keys(array_filter($answers, fn (array $answer): bool => $answer['digest'] === null
            && (RegistryException::meansAbsent($answer['kind']) || $answer['kind'] === RegistryException::NOT_ASKED)));
        $fromServer = $forServer === [] ? [] : $this->askServer($server, $forServer);

        foreach ($answers as $name => $answer) {
            $updates[$name] = $this->decide($updates[$name], $answer, $fromServer[$name] ?? null, $previous[$name] ?? null);
        }

        foreach ($updates as $name => $update) {
            $updates[$name] = [...$update, ...$this->versions((string) $name, $update['state'], $previous[$name] ?? null), 'checked_at' => now()->toIso8601String()];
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

        // Not a name a registry could be asked for, or Docker recorded no digest at all: never pulled from anywhere.
        if ($image === null || $recorded->contains(fn (array $digests): bool => $digests === [])) {
            return $entry(DockerServer::LOCAL, 'Built or loaded on the server: Docker recorded no registry for this image.');
        }

        if ($image->digest !== null) {
            return $entry(DockerServer::PINNED, 'The container names its image by digest, so it never changes by itself.');
        }

        // Per running image the digests Docker recorded for this repository. All running images have to be the
        // registry's present one for the image to count as current, so only what they share is kept. Two
        // containers of the same name on different images share none: one of them is behind for certain.
        $shared = $recorded
            ->map(fn (array $digests): array => array_values(array_filter(array_map($image->digestIn(...), $digests))))
            ->reduce(fn (?array $shared, array $digests): array => $shared === null ? $digests : array_values(array_intersect($shared, $digests)));

        return $entry(null, null, $shared ?? []);
    }

    /**
     * @return array{digest: ?string, kind: ?string, reason: ?string}
     */
    private function askRegistry(string $name): array
    {
        $image = ImageReference::parse($name);

        if ($image === null) {
            return ['digest' => null, 'kind' => RegistryException::ERROR, 'reason' => 'The name of the image cannot be read.'];
        }

        try {
            return ['digest' => $this->registry->digest($image), 'kind' => null, 'reason' => null];
        } catch (RegistryException $exception) {
            return ['digest' => null, 'kind' => $exception->kind, 'reason' => $exception->getMessage()];
        }
    }

    /**
     * The state of an image from what the registry told Vito and, where it was asked, the server.
     *
     * @param  array{state: ?string, reason: ?string, local_digests: list<string>, remote_digest: ?string, source: ?string}  $update
     * @param  array{digest: ?string, kind: ?string, reason: ?string}  $registry
     * @param  array{digest: ?string, kind: ?string, reason: ?string}|null  $server
     * @param  array<string, mixed>|null  $previous
     * @return array<string, mixed>
     */
    private function decide(array $update, array $registry, ?array $server, ?array $previous): array
    {
        $digest = $registry['digest'] ?? $server['digest'] ?? null;

        if ($digest !== null) {
            return [
                ...$update,
                'state' => in_array($digest, $update['local_digests'], true) ? DockerServer::CURRENT : DockerServer::OUTDATED,
                'remote_digest' => $digest,
                'source' => $registry['digest'] !== null ? 'registry' : 'server',
            ];
        }

        // Nobody has it: the registry refused or does not know it, and so did the server's own question (or the
        // server has nothing to ask with). Docker Hub answers the same for "does not exist" and "is private".
        $vitoSaysAbsent = RegistryException::meansAbsent($registry['kind']);
        $serverSaysAbsent = $server !== null && RegistryException::meansAbsent($server['kind']);

        if (($vitoSaysAbsent && ($serverSaysAbsent || ($server['kind'] ?? null) === self::NO_BUILDX))
            || ($registry['kind'] === RegistryException::NOT_ASKED && $serverSaysAbsent)) {
            return [...$update, 'state' => DockerServer::LOCAL, 'reason' => 'No registry has this image under that name: it was built or tagged on the server, '
                .'its tag is gone from the registry, or it is private and the server is not signed in.'];
        }

        $reason = trim($registry['reason'].' '.($server['reason'] ?? ''));
        $limited = in_array(RegistryException::RATE_LIMITED, [$registry['kind'], $server['kind'] ?? null], true);

        // A registry that limits requests is not a reason to forget what was known an hour or a day ago.
        if ($limited && is_array($previous) && in_array($previous['state'] ?? null, [DockerServer::CURRENT, DockerServer::OUTDATED], true)
            && ($previous['local_digests'] ?? []) === $update['local_digests']) {
            return [
                ...$update,
                'state' => $previous['state'],
                'remote_digest' => $previous['remote_digest'] ?? null,
                'source' => $previous['source'] ?? null,
                'reason' => 'As of '.Carbon::parse($previous['asked_at'] ?? $previous['checked_at'] ?? now())->format('M j, H:i').' UTC. '.$reason,
                'asked_at' => $previous['asked_at'] ?? $previous['checked_at'] ?? null,
            ];
        }

        return [...$update, 'state' => DockerServer::UNKNOWN, 'reason' => mb_substr($reason, 0, 500)];
    }

    /**
     * Have the server ask the registries for the images Vito could not ask about: it is signed in where its
     * images are private, and it reaches registries on its own network.
     *
     * @param  list<string>  $names
     * @return array<string, array{digest: ?string, kind: ?string, reason: ?string}>
     */
    private function askServer(Server $server, array $names): array
    {
        $answers = [];
        $ask = [];

        foreach ($names as $name) {
            $registry = ImageReference::parse($name)?->registry;
            $until = $registry === null ? null : Registry::backedOffUntil($registry, "server-{$server->id}");

            if ($until !== null) {
                $answers[$name] = ['digest' => null, 'kind' => RegistryException::RATE_LIMITED, 'reason' => 'The registry limits the requests of the server. It is asked again after '.Carbon::createFromTimestamp($until)->format('H:i').' UTC.'];
            } elseif ($registry !== null) {
                $ask[] = $name;
            }
        }

        if ($ask === []) {
            return $answers;
        }

        try {
            $sections = Shell::sections($server->ssh()->exec($this->script($ask), timeout: 300));
        } catch (Throwable $exception) {
            $failed = ['digest' => null, 'kind' => RegistryException::ERROR, 'reason' => 'The server could not be asked: '.mb_substr($exception->getMessage(), 0, 200)];

            return [...$answers, ...array_fill_keys($ask, $failed)];
        }

        $why = array_key_exists('no_buildx', $sections) ? [self::NO_BUILDX, 'The server has no "docker buildx" to ask the registry with.'] : null;

        foreach (['no_docker' => 'Docker is not installed on the server.', 'no_access' => 'Docker answers neither the SSH user nor sudo on the server.'] as $flag => $message) {
            $why = array_key_exists($flag, $sections) ? [RegistryException::ERROR, $message] : $why;
        }

        foreach ($ask as $index => $name) {
            $answers[$name] = match (true) {
                $why !== null => ['digest' => null, 'kind' => $why[0], 'reason' => $why[1]],
                array_key_exists("digest:{$index}", $sections) => $this->parseAnswer($sections["digest:{$index}"]),
                default => ['digest' => null, 'kind' => RegistryException::ERROR, 'reason' => 'The server gave no answer for this image.'],
            };

            if ($answers[$name]['kind'] === RegistryException::RATE_LIMITED) {
                Registry::backOff((string) ImageReference::parse($name)?->registry, 3600, "server-{$server->id}");
            }
        }

        return $answers;
    }

    /**
     * The script that has the server ask for digests. Per image one request for the manifest as the registry
     * stores it; its checksum is the digest. (The same command with a --format template costs a request per
     * platform of the image, which a registry that counts pulls does not forgive.) After the first "too many
     * requests" of a registry, no further image of that registry is asked.
     *
     * @param  list<string>  $names
     */
    public function script(array $names): string
    {
        $marker = Shell::MARKER;
        $locate = Shell::locateDocker();
        $questions = '';

        foreach ($names as $index => $name) {
            $image = Shell::validImage($name) ? ImageReference::parse($name) : null;

            if ($image !== null) {
                $questions .= "digest {$index} ".escapeshellarg($image->registry).' '.escapeshellarg($name)."\n";
            }
        }

        return <<<BASH
        {$locate}
        if ! dk buildx version >/dev/null 2>&1; then echo "{$marker}no_buildx"; echo "{$marker}end"; exit 0; fi
        WORK=\$(mktemp -d)
        LIMITED=" "
        digest() {
            echo "{$marker}digest:\$1"
            case "\$LIMITED" in *" \$2 "*) echo "limited"; return 0 ;; esac
            CODE=0
            dkt 30 buildx imagetools inspect --raw "\$3" > "\$WORK/manifest" 2> "\$WORK/said" || CODE=\$?
            if [ "\$CODE" = "0" ] && [ -s "\$WORK/manifest" ]; then
                echo "digest sha256:\$( (sha256sum < "\$WORK/manifest" 2>/dev/null || shasum -a 256 < "\$WORK/manifest") | cut -d' ' -f1)"
            else
                echo "failed \$CODE"
                tail -c 600 "\$WORK/said"
                if grep -qiE 'toomanyrequests|too many requests|429' "\$WORK/said"; then LIMITED="\$LIMITED\$2 "; fi
            fi
            echo
        }
        {$questions}
        rm -rf "\$WORK"
        echo "{$marker}end"
        BASH;
    }

    /**
     * What the server's question for one image ended with: the digest, or why there is none.
     *
     * @return array{digest: ?string, kind: ?string, reason: ?string}
     */
    public function parseAnswer(string $output): array
    {
        $output = trim($output);

        if (preg_match('/\Adigest (sha256:[a-f0-9]{64})\z/', $output, $match) === 1) {
            return ['digest' => $match[1], 'kind' => null, 'reason' => null];
        }

        if ($output === 'limited') {
            return ['digest' => null, 'kind' => RegistryException::RATE_LIMITED, 'reason' => 'The registry limits the requests of the server, so this image was not asked about.'];
        }

        $said = Shell::reason((string) preg_replace('/\Afailed \d+/', '', $output));

        [$kind, $reason] = match (true) {
            (bool) preg_match('/toomanyrequests|too many requests|rate limit|\b429\b/i', $output) => [RegistryException::RATE_LIMITED, 'The registry limits the requests of the server at the moment.'],
            str_starts_with($output, 'failed 124') => [RegistryException::UNREACHABLE, 'The registry did not answer the server in time.'],
            (bool) preg_match('/unauthorized|denied|insufficient_scope|authentication required|authorization failed|\b40[13]\b/i', $output) => [RegistryException::DENIED, 'The registry wants a sign-in the server does not have for this image.'],
            (bool) preg_match('/not found|manifest unknown|name unknown|\b404\b/i', $output) => [RegistryException::NOT_FOUND, 'The registry does not know this image or tag, the server was told.'],
            default => [RegistryException::ERROR, 'The server could not ask the registry: '.$said],
        };

        return ['digest' => null, 'kind' => $kind, 'reason' => $reason];
    }

    /**
     * Newer version tags of the same kind, where the tag is a version and the registry can be asked.
     *
     * @param  array<string, mixed>|null  $previous
     * @return array{newer: list<string>, newest: ?string, tags_reason: ?string}
     */
    private function versions(string $name, ?string $state, ?array $previous): array
    {
        $none = ['newer' => [], 'newest' => null, 'tags_reason' => null];
        $image = ImageReference::parse($name);

        if ($image === null || $image->tag === null || $state === DockerServer::LOCAL || ! TagShape::isVersion($image->tag)) {
            return $none;
        }

        try {
            $newer = TagShape::newer($image->tag, $this->registry->tags($image, TagShape::hint($image->tag)));
        } catch (RegistryException $exception) {
            // What was found before a registry started limiting requests still holds.
            $kept = $exception->kind === RegistryException::RATE_LIMITED && is_array($previous) ? array_values((array) ($previous['newer'] ?? [])) : [];

            return ['newer' => $kept, 'newest' => $kept[0] ?? null, 'tags_reason' => $exception->getMessage()];
        }

        return ['newer' => array_slice($newer, 0, 10), 'newest' => $newer[0] ?? null, 'tags_reason' => null];
    }
}
