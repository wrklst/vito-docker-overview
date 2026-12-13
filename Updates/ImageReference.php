<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates;

/**
 * An image as a container names it, taken apart the way Docker reads it: "redis:8-alpine" is the repository
 * library/redis at docker.io with the tag 8-alpine.
 */
final readonly class ImageReference
{
    public const string DOCKER_HUB = 'docker.io';

    private function __construct(
        public string $registry,
        public string $repository,
        public ?string $tag,
        public ?string $digest,
    ) {}

    public static function parse(string $image): ?self
    {
        $image = trim($image);
        $digest = null;

        if (preg_match('/\A(.+)@(sha256:[a-f0-9]{64})\z/', $image, $match) === 1) {
            [$image, $digest] = [$match[1], $match[2]];
        }

        // An image named by its ID only: there is no repository to ask about.
        if ($image === '' || preg_match('/\A(sha256:)?[a-f0-9]{64}\z/', $image) === 1 || preg_match('/\A[a-z0-9]+([._\/:-]+[A-Za-z0-9]+)*\z/', $image) !== 1) {
            return null;
        }

        $tag = null;
        $slash = strrpos($image, '/');
        $colon = strrpos($image, ':');

        if ($colon !== false && ($slash === false || $colon > $slash)) {
            $tag = substr($image, $colon + 1);
            $image = substr($image, 0, $colon);
        }

        $parts = explode('/', $image);
        $registry = self::DOCKER_HUB;

        // The first part is a registry when it looks like a host: with a dot, with a port, or localhost.
        if (count($parts) > 1 && (str_contains($parts[0], '.') || str_contains($parts[0], ':') || $parts[0] === 'localhost')) {
            $registry = strtolower((string) array_shift($parts));
        }

        if (in_array($registry, ['index.docker.io', 'registry-1.docker.io', 'registry.hub.docker.com'], true)) {
            $registry = self::DOCKER_HUB;
        }

        if ($registry === self::DOCKER_HUB && count($parts) === 1) {
            array_unshift($parts, 'library');
        }

        $repository = implode('/', $parts);

        if ($repository !== strtolower($repository) || ($tag !== null && preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\z/', $tag) !== 1)) {
            return null;
        }

        return new self($registry, $repository, $tag ?? ($digest === null ? 'latest' : null), $digest);
    }

    public function onDockerHub(): bool
    {
        return $this->registry === self::DOCKER_HUB;
    }

    /**
     * The host that answers the registry API.
     */
    public function apiHost(): string
    {
        return $this->onDockerHub() ? 'registry-1.docker.io' : $this->registry;
    }

    /**
     * Whether Vito may ask this registry itself. A registry on the server's own network is not reachable from
     * Vito, and a name like "localhost:5000" would have Vito ask its own machine.
     */
    public function isPublic(): bool
    {
        return self::isPublicHost($this->registry);
    }

    public static function isPublicHost(string $host): bool
    {
        $name = strtolower((string) preg_replace('/:\d+\z/', '', $host));

        return $name !== 'localhost'
            && str_contains($name, '.')
            && preg_match('/\A[a-z0-9]([a-z0-9.-]*[a-z0-9])?\z/', $name) === 1
            && filter_var($name, FILTER_VALIDATE_IP) === false
            && preg_match('/\A[\d.]+\z/', $name) !== 1
            && preg_match('/\.(local|localhost|internal|lan|home|test|invalid|example)\z/', $name) !== 1;
    }

    /**
     * Whether an entry of an image's RepoDigests ("redis@sha256:…") is about this repository, and its digest if so.
     */
    public function digestIn(string $repoDigest): ?string
    {
        $other = self::parse($repoDigest);

        return $other !== null && $other->digest !== null && $other->registry === $this->registry && $other->repository === $this->repository
            ? $other->digest
            : null;
    }

    /**
     * The repository the way Docker prints it: without "docker.io" and without "library/".
     */
    public function name(): string
    {
        if (! $this->onDockerHub()) {
            return $this->registry.'/'.$this->repository;
        }

        return str_starts_with($this->repository, 'library/') ? substr($this->repository, 8) : $this->repository;
    }
}
