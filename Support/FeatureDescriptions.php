<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Support;

use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Plugin;
use Illuminate\Routing\Route;
use Throwable;

/**
 * Puts the current status into the description of the feature, the line Vito shows on the Features page of a
 * server, so it can be read there without opening anything.
 *
 * Vito keeps feature descriptions in its configuration, the same for every server. They are therefore replaced
 * per request, once it is known which server the request is about. This runs on every such request, so it is
 * one query, and any failure leaves the standard description in place.
 */
class FeatureDescriptions
{
    public static function apply(Route $route): void
    {
        try {
            $serverId = self::id($route->parameter('server'));

            if ($serverId === null) {
                return;
            }

            config(['server.features.'.Plugin::FEATURE.'.description' => self::forServer(DockerServer::query()->where('server_id', $serverId)->first())]);
        } catch (Throwable) {
            // The standard description stays.
        }
    }

    public static function forServer(?DockerServer $record): string
    {
        if ($record === null || $record->status === DockerServer::PENDING) {
            return 'Not checked yet. Servers are checked every hour; open the overview to check right away.';
        }

        if ($record->status === DockerServer::NO_DOCKER) {
            return 'Docker is not installed on this server.';
        }

        if ($record->status === DockerServer::FAILED) {
            return 'Docker could not be asked: '.$record->error;
        }

        if (! $record->hasDocker()) {
            return 'Being checked…';
        }

        return "Docker {$record->docker_version}: ".StatusForm::summary($record).'. Checked '.($record->checked_at?->diffForHumans() ?? 'never').'.';
    }

    private static function id(mixed $parameter): ?int
    {
        $id = is_object($parameter) ? ($parameter->id ?? null) : $parameter;

        return is_numeric($id) ? (int) $id : null;
    }
}
