<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Http\Middleware;

use App\Vito\Plugins\Wrklst\VitoDockerOverview\Plugin;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * Adds the navigation script to every full page Vito sends, so the Docker overview gets an entry in Vito's own
 * main navigation and in the menu of every server, and opens inside Vito's layout.
 *
 * Vito's interface is a compiled React application without a hook for plugins to add navigation. The script is
 * therefore placed from here. Inertia's in-app navigations are JSON and keep the loaded script, which is why the
 * tag also goes on the sign-in page: signing in is such a navigation.
 *
 * The entry is a convenience. Nothing in here may ever cost Vito its own page: any doubt about the response and
 * any error leave it untouched.
 */
final class InjectNavigation
{
    public const string MARKER = 'data-docker-overview';

    public function handle(Request $request, Closure $next): mixed
    {
        $response = $next($request);

        try {
            if (! config('docker-overview.vito_navigation', true)
                || ! $request->isMethod('GET')
                || $request->headers->has('X-Inertia')
                || $request->is(Urls::PREFIX, Urls::PREFIX.'/*')
                || ! $response instanceof Response
                || ! str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')) {
                return $response;
            }

            $html = $response->getContent();

            if (! is_string($html) || str_contains($html, self::MARKER) || ($position = stripos($html, '</head>')) === false) {
                return $response;
            }

            $tag = '<script src="'.e(Urls::asset('navigation.js')).'" '.self::MARKER
                .' data-overview="'.e(Urls::index(['embed' => 1])).'"'
                .' data-summary="'.e(Urls::summary()).'"'
                .' data-page="'.e('/'.Urls::PREFIX).'"'
                .(Plugin::hasNativeNavigation() ? ' data-native' : '').' defer></script>';

            // Laravel keeps what a response was made from (for Inertia: the view with the page's data) and forgets it
            // when the content is replaced. Vito's own tests and other middleware read it, so it is put back.
            $original = $response->original;
            $response->setContent(substr_replace($html, $tag, $position, 0));
            $response->original = $original;
            $response->headers->remove('Content-Length');
        } catch (Throwable $exception) {
            report($exception);
        }

        return $response;
    }
}
