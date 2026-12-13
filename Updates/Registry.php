<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Asks registries from Vito, without signing in: which tags a repository has, and which digest a tag points to.
 *
 * Only public images can be asked this way. Whatever goes wrong ends in a RegistryException with a sentence that
 * can be shown; the overview then says "unknown" and why.
 */
class Registry
{
    /** Index first: for an image of several architectures the digest of the index is what Docker records. */
    private const string MANIFESTS = 'application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json, '
        .'application/vnd.oci.image.manifest.v1+json, application/vnd.docker.distribution.manifest.v2+json';

    /** @var array<string, string> */
    private array $tokens = [];

    /**
     * The tags of a repository. For Docker Hub the most recently pushed ones, which is where newer versions are.
     *
     * @return list<string>
     */
    public function tags(ImageReference $image, ?string $hint = null): array
    {
        $this->guard($image);

        return $image->onDockerHub() ? $this->dockerHubTags($image, $hint) : $this->registryTags($image);
    }

    /**
     * The digest the registry has for the tag of the image right now.
     */
    public function digest(ImageReference $image): string
    {
        $this->guard($image);

        if ($image->tag === null) {
            throw new RegistryException('The image names no tag.');
        }

        $response = $this->ask($image, "manifests/{$image->tag}", 'head', ['Accept' => self::MANIFESTS]);
        $digest = (string) $response->header('Docker-Content-Digest');

        if (preg_match('/\Asha256:[a-f0-9]{64}\z/', $digest) !== 1) {
            throw new RegistryException('The registry did not name a digest for the tag.');
        }

        return $digest;
    }

    /**
     * @return list<string>
     */
    private function dockerHubTags(ImageReference $image, ?string $hint): array
    {
        $tags = [];
        $query = array_filter(['page_size' => 100, 'ordering' => 'last_updated', 'name' => $hint === null ? null : ltrim($hint, '-_+')]);

        for ($page = 1; $page <= 3; $page++) {
            $response = $this->send(fn (PendingRequest $request): Response => $request->get("https://hub.docker.com/v2/repositories/{$image->repository}/tags", [...$query, 'page' => $page]));
            $this->check($response);

            foreach ((array) $response->json('results', []) as $result) {
                if (is_string($result['name'] ?? null)) {
                    $tags[] = $result['name'];
                }
            }

            if (! is_string($response->json('next'))) {
                break;
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * @return list<string>
     */
    private function registryTags(ImageReference $image): array
    {
        $tags = [];
        $path = 'tags/list?n=1000';

        for ($page = 1; $page <= 5 && $path !== null; $page++) {
            $response = $this->ask($image, $path, 'get', ['Accept' => 'application/json']);

            foreach ((array) $response->json('tags', []) as $tag) {
                if (is_string($tag)) {
                    $tags[] = $tag;
                }
            }

            // More tags than fit in one answer: the registry names the next page, as a path on the same host.
            $path = preg_match('/<[^>]*\/tags\/list\?([^>]+)>;\s*rel="?next"?/', (string) $response->header('Link'), $match) === 1
                ? 'tags/list?'.$match[1]
                : null;
        }

        return array_values(array_unique($tags));
    }

    /**
     * One question to the registry API of the image, with the token the registry asks for when it wants one.
     *
     * @param  array<string, string>  $headers
     */
    private function ask(ImageReference $image, string $path, string $method, array $headers): Response
    {
        $url = "https://{$image->apiHost()}/v2/{$image->repository}/{$path}";
        $response = $this->send(fn (PendingRequest $request): Response => $request->withHeaders($headers)->{$method}($url));

        if ($response->status() === 401 && ($token = $this->token($image, (string) $response->header('WWW-Authenticate'))) !== null) {
            $response = $this->send(fn (PendingRequest $request): Response => $request->withHeaders($headers)->withToken($token)->{$method}($url));
        }

        $this->check($response);

        return $response;
    }

    /**
     * The token a registry hands out to anyone for reading a public repository.
     */
    private function token(ImageReference $image, string $challenge): ?string
    {
        if (preg_match('/\ABearer\s/i', $challenge) !== 1 || preg_match('/realm="([^"]+)"/', $challenge, $realm) !== 1) {
            return null;
        }

        $host = (string) parse_url($realm[1], PHP_URL_HOST);

        // The registry says where the token is to be had. It is only fetched from a public address over HTTPS.
        if (parse_url($realm[1], PHP_URL_SCHEME) !== 'https' || ! ImageReference::isPublicHost($host)) {
            return null;
        }

        $query = [
            'service' => preg_match('/service="([^"]*)"/', $challenge, $service) === 1 ? $service[1] : $image->registry,
            'scope' => "repository:{$image->repository}:pull",
        ];
        $key = $realm[1].'?'.http_build_query($query);

        if (! isset($this->tokens[$key])) {
            $response = $this->send(fn (PendingRequest $request): Response => $request->get($realm[1], $query));
            $this->check($response);
            $token = $response->json('token') ?? $response->json('access_token');

            if (! is_string($token) || $token === '') {
                return null;
            }

            $this->tokens[$key] = $token;
        }

        return $this->tokens[$key];
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        try {
            return $call(Http::timeout(max(2, (int) config('docker-overview.registry_timeout', 10)))
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->withUserAgent('vito-docker-overview'));
        } catch (ConnectionException) {
            throw new RegistryException('The registry could not be reached from Vito.');
        } catch (Throwable $exception) {
            throw new RegistryException('The registry could not be asked: '.mb_substr($exception->getMessage(), 0, 200));
        }
    }

    private function check(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        throw new RegistryException(match ($response->status()) {
            401, 403 => 'The registry wants a sign-in for this image, and Vito asks without one.',
            404 => 'The registry does not know this image or tag.',
            429 => 'The registry limits requests at the moment. The next check asks again.',
            default => "The registry answered with status {$response->status()}.",
        });
    }

    private function guard(ImageReference $image): void
    {
        if (! (bool) config('docker-overview.registry_lookups', true)) {
            throw new RegistryException('Asking registries from Vito is switched off.');
        }

        if (! $image->isPublic()) {
            throw new RegistryException("The registry {$image->registry} is not a public one, so Vito does not ask it.");
        }
    }
}
