<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Control;

use App\Facades\Notifier;
use App\Models\Server;
use App\Notifications\GenericNotification;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Inspector\ServerInspector;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerAction;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Models\DockerServer;
use App\Vito\Plugins\Wrklst\VitoDockerOverview\Updates\UpdateChecker;
use InvalidArgumentException;
use Throwable;

/**
 * Does things to containers: restart, stop and start one; restart a compose project, or pull its images and
 * bring it up again.
 *
 * It never removes anything. There is no command in here that deletes a container, an image or a volume, and
 * "up" runs without --remove-orphans.
 *
 * Only names the last listing of the server returned are ever put into a command, and only if they are names
 * Docker itself would accept.
 */
class Operator
{
    public function __construct(private readonly ServerInspector $inspector, private readonly UpdateChecker $checker) {}

    /**
     * The script for an action, or null when the action cannot be run on that target: an unknown name, or a
     * project whose compose files are not known.
     */
    public function script(DockerServer $record, string $scope, string $target, string $action): ?string
    {
        if (! Shell::validName($target)) {
            return null;
        }

        $steps = match (true) {
            $scope === DockerAction::CONTAINER && in_array($action, DockerAction::CONTAINER_ACTIONS, true) && $record->container($target) !== null => ["step {$action} dk {$action} ".escapeshellarg($target)],
            $scope === DockerAction::PROJECT && $action === 'restart' && $record->project($target) !== null => $this->restartProject($record, $target),
            $scope === DockerAction::PROJECT && $action === 'update' && $record->canUpdate($target) => $this->updateProject($record, $target),
            default => null,
        };

        if ($steps === null) {
            return null;
        }

        $marker = Shell::MARKER;
        $locate = Shell::locateDocker();
        $steps = implode("\n", $steps);

        // The update of a project is a routine of its own, with its own steps and its own way back.
        if ($action === 'update') {
            return <<<BASH
            {$locate}
            {$steps}

            echo
            if [ "\$FAILED" = "1" ]; then echo "{$marker}failed"; fi
            echo "{$marker}end"
            BASH;
        }

        return <<<BASH
        {$locate}
        FAILED=0
        step() {
            STEP="\$1"; shift
            echo "{$marker}step:\$STEP"
            "\$@" 2>&1 || { FAILED=1; echo; echo "{$marker}step-failed:\$STEP"; }
        }

        {$steps}

        echo
        if [ "\$FAILED" = "1" ]; then echo "{$marker}failed"; fi
        echo "{$marker}end"
        BASH;
    }

    /**
     * How compose is called for a project: with the directory and the files it was started from, as its labels
     * record them. Without them compose would not know what the project consists of.
     */
    public function compose(DockerServer $record, string $project): ?string
    {
        $group = $record->project($project);

        if ($group === null || ! Shell::validName($project)) {
            return null;
        }

        $command = 'dk compose -p '.escapeshellarg($project);

        if ($group['config_files'] === [] || ! Shell::validPath($group['working_dir'])) {
            return $command;
        }

        $command .= ' --project-directory '.escapeshellarg((string) $group['working_dir']);

        foreach ($group['config_files'] as $file) {
            if (! Shell::validPath($file)) {
                return null;
            }

            $command .= ' -f '.escapeshellarg($file);
        }

        foreach ($group['env_files'] as $file) {
            if (Shell::validPath($file)) {
                $command .= ' --env-file '.escapeshellarg($file);
            }
        }

        return $command;
    }

    /**
     * @return list<string>
     */
    private function restartProject(DockerServer $record, string $project): array
    {
        // Without compose on the server, or for a project whose files are gone, its containers are restarted one by one.
        if ($record->compose_version === null || ($compose = $this->compose($record, $project)) === null) {
            return array_map(
                fn (array $container): string => 'step '.escapeshellarg('restart '.$container['name']).' dk restart '.escapeshellarg($container['name']),
                array_values(array_filter($record->project($project)['containers'] ?? [], fn (array $container): bool => Shell::validName($container['name'] ?? null))),
            );
        }

        return ["compose() { {$compose} \"\$@\"; }", 'step restart compose restart'];
    }

    /**
     * Pull the images the compose files name and bring the project up on them, the careful way: see SafeUpdate.
     * The tags in the files decide what is pulled; they are not touched.
     *
     * @return list<string>|null
     */
    private function updateProject(DockerServer $record, string $project): ?array
    {
        $compose = $this->compose($record, $project);

        if ($compose === null) {
            return null;
        }

        $group = $record->project($project);

        if ($group === null || ! Shell::validPath($group['working_dir'] ?? null)) {
            return null;
        }

        // All services, unless some have an image no registry knows: then only the others are pulled.
        return SafeUpdate::lines(
            $project,
            (string) $group['working_dir'],
            $compose,
            $group['containers'],
            $record->localServices($project) === [] ? [] : $record->pullableServices($project),
            max(60, (int) config('docker-overview.update_wait_seconds', 600)),
            $record->versionMoves($project),
            [...$group['config_files'], ...$group['env_files']],
        );
    }

    /**
     * Run an action that was recorded as started, keep what the server said, and read the server again.
     */
    public function run(Server $server, DockerAction $action): DockerAction
    {
        $record = DockerServer::query()->where('server_id', $server->id)->first();
        $script = $record === null ? null : $this->script($record, $action->scope, $action->target, $action->action);
        $runningBefore = $record === null ? [] : $this->running($record, $action);

        try {
            if ($script === null) {
                throw new InvalidArgumentException('The server no longer has a '.$action->scope.' of that name. Check the server and try again.');
            }

            // Unlike the checks, an action is written to the logs of the server: it changes what runs there.
            $output = $server->ssh()->exec($script, 'docker-'.$action->action, timeout: $action->action === 'update' ? 3300 : 840);
            [$ok, $log] = $this->parse($output);
        } catch (Throwable $exception) {
            [$ok, $log] = [false, 'The action could not be run: '.mb_substr($exception->getMessage(), 0, 500)];
        }

        // What runs now is read again, so the overview shows the result and not the intention.
        $record = rescue(fn () => $this->inspector->inspect($server), report: false);

        if ($record instanceof DockerServer && $action->action !== 'stop') {
            $gone = array_values(array_diff($runningBefore, $this->running($record, $action)));

            if ($ok && $gone !== []) {
                $ok = false;
                $log .= "\n".'Ran before and does not run now: '.implode(', ', $gone).'. Look at the log of the container.';
            }

            // "docker start" is content when the container was started, also when it ended at once.
            $target = $action->scope === DockerAction::CONTAINER ? $record->container($action->target) : null;

            if ($ok && $target !== null && DockerServer::hasFinished($target)) {
                // Such as a service that only holds what others in the compose file share.
                $log .= "\n".'It ran to its end without an error and is not meant to keep running.';
            } elseif ($ok && $target !== null && ($target['state'] ?? '') !== 'running') {
                $ok = false;
                $log .= "\n".'It does not run after this: its state is "'.($target['state'] ?? 'unknown').'", exit code '.($target['exit_code'] ?? '?').'. Look at the log of the container.';
            }

            if ($action->action === 'update') {
                rescue(fn () => $this->checker->check($server, $record), report: false);
            }
        }

        $action->fill(['status' => $ok ? DockerAction::DONE : DockerAction::FAILED, 'log' => mb_substr($log, -6000), 'finished_at' => now()])->save();

        if (! $ok) {
            rescue(fn () => Notifier::send($server, new GenericNotification("Docker: {$action->describe()} failed on {$server->name}: ".mb_substr($action->tail(4), 0, 300))), report: false);
        }

        return $action;
    }

    /**
     * Whether the action went through, and what to show about it.
     *
     * @return array{0: bool, 1: string}
     */
    public function parse(string $output): array
    {
        $lines = [];
        $failed = false;
        $ended = false;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if ($ended) {
                break;
            }

            // Progress bars rewrite their line; what counts is its last state.
            $line = rtrim((string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', (string) last(explode("\r", rtrim($line, "\r")))));

            if (! str_starts_with($line, Shell::MARKER)) {
                // Compose narrates every layer of a pull; what counts are its results and errors.
                if ($line !== '' && preg_match('/^\s*\S+ (Pulling fs layer|Waiting|Downloading|Verifying Checksum|Download complete|Extracting|Pull complete|Already exists)\b/', $line) !== 1) {
                    $lines[] = $line;
                }

                continue;
            }

            $flag = substr($line, strlen(Shell::MARKER));

            $failed = $failed || in_array($flag, ['failed', 'no_docker', 'no_access'], true);

            match (true) {
                $flag === 'end' => $ended = true,
                $flag === 'no_docker' => $lines[] = 'Docker is not installed on the server.',
                $flag === 'no_access' => $lines[] = 'Docker answers neither the SSH user nor sudo without a password.',
                str_starts_with($flag, 'step-failed:') => $lines[] = '✗ '.substr($flag, 12).' failed.',
                str_starts_with($flag, 'step:') => $lines[] = '— '.substr($flag, 5),
                default => null,
            };
        }

        if (! $ended) {
            $failed = true;
            $lines[] = 'The action did not run to its end.';
        }

        return [! $failed, implode("\n", $lines)];
    }

    /**
     * The containers the action is about that are running, by name.
     *
     * @return list<string>
     */
    private function running(DockerServer $record, DockerAction $action): array
    {
        $containers = $action->scope === DockerAction::PROJECT
            ? ($record->project($action->target)['containers'] ?? [])
            : array_filter([$record->container($action->target)]);

        return array_values(array_map(
            fn (array $container): string => (string) ($action->scope === DockerAction::PROJECT ? ($container['service'] ?? $container['name']) : $container['name']),
            array_filter($containers, fn (array $container): bool => ($container['state'] ?? '') === 'running'),
        ));
    }

    /**
     * The last lines of what a container wrote. Read on the spot; nothing of it is kept.
     *
     * @return array{ok: bool, text: string}
     */
    public function logs(Server $server, DockerServer $record, string $container, int $lines): array
    {
        if (! Shell::validName($container) || $record->container($container) === null) {
            return ['ok' => false, 'text' => 'The server has no container of that name. Check the server and try again.'];
        }

        $lines = max(1, min($lines, max(1, (int) config('docker-overview.log_lines_max', 2000))));
        $marker = Shell::MARKER;
        $locate = Shell::locateDocker();
        $name = escapeshellarg($container);

        try {
            $output = $server->ssh()->exec(<<<BASH
            {$locate}
            echo "{$marker}logs"
            dkt 20 logs --timestamps --tail {$lines} {$name} 2>&1 | tail -c 400000 || true
            echo
            echo "{$marker}end"
            BASH, timeout: 40);
        } catch (Throwable $exception) {
            return ['ok' => false, 'text' => 'The server could not be asked: '.mb_substr($exception->getMessage(), 0, 300)];
        }

        foreach (['no_docker' => 'Docker is not installed on the server.', 'no_access' => 'Docker answers neither the SSH user nor sudo without a password.'] as $flag => $message) {
            if (str_starts_with(ltrim($output), $marker.$flag)) {
                return ['ok' => false, 'text' => $message];
            }
        }

        // The log is whatever the container wrote, so it is cut out by position and not read as markers.
        if (preg_match('/'.preg_quote($marker, '/').'logs\R/', $output, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return ['ok' => false, 'text' => 'The server gave no log.'];
        }

        $start = $match[0][1] + strlen($match[0][0]);
        $end = strrpos($output, $marker.'end');
        $text = $end === false || $end < $start ? substr($output, $start) : substr($output, $start, $end - $start);

        return ['ok' => true, 'text' => rtrim((string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', mb_scrub($text)))];
    }
}
