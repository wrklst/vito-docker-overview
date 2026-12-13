<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Support;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Models\Server;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Urls;
use Throwable;

/**
 * The status shown inside Vito's own feature dialog, so the compose projects of a server can be read without
 * leaving the page.
 *
 * Vito asks for this form on every page and API call that lists servers. It must therefore never fail and never
 * be slow: one query, and any error ends in the plain link to the overview.
 */
class StatusForm
{
    public static function forServer(Server $server): DynamicForm
    {
        try {
            $record = $server->exists ? DockerServer::query()->where('server_id', $server->id)->first() : null;

            if ($record === null || ! $record->hasDocker()) {
                return DynamicForm::make([self::field('status', ...self::without($record)), self::link($server)]);
            }

            $outdated = $record->outdatedProjects();
            $fields = [];

            // One entry per project, the ones that need a look first, so everything is readable in the dialog.
            foreach (array_slice($record->groups(), 0, 40, true) as $name => $group) {
                $running = count(array_filter($group['containers'], fn (array $container): bool => ($container['state'] ?? '') === 'running'));
                $problems = array_column(array_filter($group['containers'], DockerServer::hasProblem(...)), 'name');
                $newer = $name === ''
                    ? array_values(array_unique(array_column(array_filter($group['containers'], $record->isOutdated(...)), 'image')))
                    : ($outdated[$name] ?? []);

                $fields[] = [
                    'warning' => $problems !== [] || $newer !== [],
                    'field' => self::field(
                        'project_'.md5((string) $name),
                        $name === '' ? 'Containers outside compose' : (string) $name,
                        implode(' ', array_filter([
                            "{$running} of ".count($group['containers']).' running.',
                            $problems === [] ? null : 'Needs a look: '.implode(', ', $problems).'.',
                            $newer === [] ? null : 'Newer image for: '.implode(', ', $newer).'.',
                        ])),
                        $problems !== [] || $newer !== [],
                    ),
                ];
            }

            usort($fields, fn (array $a, array $b): int => $b['warning'] <=> $a['warning']);

            return DynamicForm::make([...array_column($fields, 'field'), self::link($server)]);
        } catch (Throwable) {
            return DynamicForm::make([self::link($server)]);
        }
    }

    /**
     * One line on Docker on a server, such as "12 containers in 3 projects, 11 running, 1 project with newer images".
     */
    public static function summary(DockerServer $record): string
    {
        $containers = $record->containerList();
        $projects = count(array_filter(array_keys($record->groups()), fn (string $name): bool => $name !== ''));
        $running = count(array_filter($containers, fn (array $container): bool => ($container['state'] ?? '') === 'running'));
        $outdated = count($record->outdatedImages());
        $problems = count($record->problems());

        return implode(', ', array_filter([
            count($containers).' '.(count($containers) === 1 ? 'container' : 'containers').($projects > 0 ? " in {$projects} ".($projects === 1 ? 'project' : 'projects') : ''),
            "{$running} running",
            $problems > 0 ? "{$problems} that ".($problems === 1 ? 'needs' : 'need').' a look' : null,
            $outdated > 0 ? "{$outdated} ".($outdated === 1 ? 'image' : 'images').' with a newer one waiting' : null,
        ]));
    }

    /**
     * @return array{0: string, 1: ?string, 2: bool} Title, text and whether it is a warning.
     */
    private static function without(?DockerServer $record): array
    {
        return match (true) {
            $record === null, $record->status === DockerServer::PENDING => ['Not checked yet', 'Open the overview to have the server checked, or wait for the next hourly check.', false],
            $record->status === DockerServer::NO_DOCKER => ['Docker is not installed on this server', null, false],
            $record->status === DockerServer::FAILED => ['Docker could not be asked', $record->error, true],
            default => ['The server is being checked', null, false],
        };
    }

    private static function field(string $name, string $title, ?string $text, bool $warning): DynamicField
    {
        $field = DynamicField::make($name)->alert()->label($title)->description($text);

        return $warning ? $field->options(['type' => 'warning']) : $field;
    }

    private static function link(Server $server): DynamicField
    {
        return DynamicField::make('open_overview')
            ->alert()
            ->label('Docker containers')
            ->description('Containers, versions and newer images of this server, with restart, update and logs. ')
            ->link('Open overview', Urls::inVito($server->exists ? $server->id : null));
    }
}
