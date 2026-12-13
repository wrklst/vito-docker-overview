<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview;

/**
 * The addresses of the plugin's pages.
 *
 * They are built from paths, never from route names: Vito caches its routes in production, and routes a plugin
 * adds afterwards cannot be found by name there. Resolving one by name would fail on every page that lists
 * servers, because Vito asks every plugin action for its form.
 */
class Urls
{
    public const string PREFIX = 'docker-overview';

    /** The same data for programs, with an API key of Vito. */
    public const string API = 'api/projects/{project}/servers/{server}/docker';

    /**
     * @param  array<string, mixed>  $query
     */
    public static function index(array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function checkAll(array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX.'/check'), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function check(int $serverId, array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX."/servers/{$serverId}/check"), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function updateAll(array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX.'/update'), $query);
    }

    /**
     * Restart, stop or start a container.
     *
     * @param  array<string, mixed>  $query
     */
    public static function container(int $serverId, string $name, string $action, array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX."/servers/{$serverId}/containers/".rawurlencode($name).'/'.$action), $query);
    }

    /**
     * Restart or update a compose project, or switch whether "Update all projects" includes it ("bulk").
     *
     * @param  array<string, mixed>  $query
     */
    public static function project(int $serverId, string $name, string $action, array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX."/servers/{$serverId}/projects/".rawurlencode($name).'/'.$action), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function logs(int $serverId, string $name, array $query = []): string
    {
        return self::container($serverId, $name, 'logs', $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private static function withQuery(string $url, array $query): string
    {
        $query = array_filter($query, fn (mixed $value): bool => $value !== null && $value !== '');

        return $url.($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * The overview inside Vito's layout, where the navigation script is switched on; its own page otherwise.
     * With a server it shows the containers of that server only.
     */
    public static function inVito(?int $serverId = null): string
    {
        if (! config('docker-overview.vito_navigation', true)) {
            return self::index(['server' => $serverId]);
        }

        return $serverId === null ? url('/servers?docker-overview=all') : url("/servers/{$serverId}?docker-overview={$serverId}");
    }

    public static function summary(): string
    {
        return url('/'.self::PREFIX.'/summary');
    }

    /**
     * The address of a static file of the plugin. It carries a stamp of the file, so browsers fetch a new version
     * after an update and keep the current one otherwise.
     */
    public static function asset(string $file): string
    {
        $path = __DIR__.'/resources/assets/'.$file;

        return url('/'.self::PREFIX.'/assets/'.substr(md5((string) @filemtime($path).$file), 0, 10).'/'.$file);
    }

    public static function server(int $serverId): string
    {
        return url("/servers/{$serverId}");
    }

    public static function servers(): string
    {
        return url('/servers');
    }
}
