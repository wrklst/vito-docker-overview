<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Control;

/**
 * The parts every script of the plugin shares: how Docker is reached on a server, and what may be put into a
 * command line at all.
 */
class Shell
{
    public const string MARKER = '###dko:';

    /**
     * Names of containers and compose projects as Docker itself allows them. Anything else never reaches a shell.
     */
    public const string NAME = '[A-Za-z0-9][A-Za-z0-9_.-]{0,127}';

    public static function validName(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A'.self::NAME.'\z/', $name) === 1;
    }

    /**
     * An image as it may be asked for at a registry: a repository with an optional registry, tag and digest.
     */
    public static function validImage(mixed $image): bool
    {
        return is_string($image) && strlen($image) <= 255
            && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._\/:-]*(@sha256:[a-f0-9]{64})?\z/', $image) === 1;
    }

    /**
     * A path as the labels of compose give it: absolute, and without anything a shell or a terminal could trip
     * over. It is quoted on top of this wherever it is used.
     */
    public static function validPath(mixed $path): bool
    {
        return is_string($path) && strlen($path) <= 1024 && preg_match('/\A\/[^\x00-\x1F\x7F\'"`$\\\\]*\z/', $path) === 1;
    }

    /**
     * The start of every script: find out how Docker answers. As the SSH user where that user may talk to the
     * daemon, with sudo where it may not. A server without Docker, or one whose daemon cannot be reached, says so
     * and ends the script; that is an answer, not an error.
     *
     * Afterwards `dk` runs Docker, and `dkt <seconds>` runs it with a time limit.
     */
    public static function locateDocker(): string
    {
        $marker = self::MARKER;

        return <<<BASH
        export LC_ALL=C
        if ! command -v docker >/dev/null 2>&1; then echo "{$marker}no_docker"; echo "{$marker}end"; exit 0; fi
        if docker version --format '{{.Server.Version}}' >/dev/null 2>&1; then SUDO=0
        elif sudo -n docker version --format '{{.Server.Version}}' >/dev/null 2>&1; then SUDO=1
        else echo "{$marker}no_access"; echo "{$marker}end"; exit 0; fi
        dk() { if [ "\$SUDO" = "1" ]; then sudo -n docker "\$@"; else docker "\$@"; fi; }
        dkt() {
            LIMIT="\$1"; shift
            if ! command -v timeout >/dev/null 2>&1; then dk "\$@"
            elif [ "\$SUDO" = "1" ]; then timeout "\$LIMIT" sudo -n docker "\$@"
            else timeout "\$LIMIT" docker "\$@"; fi
        }
        BASH;
    }

    /**
     * What a script printed, cut into the sections its markers name.
     *
     * @return array<string, string>
     */
    public static function sections(string $output): array
    {
        $sections = [];
        $current = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (str_starts_with($line, self::MARKER)) {
                $current = substr($line, strlen(self::MARKER));
                $sections[$current] = '';
            } elseif ($current !== null) {
                $sections[$current] .= $line."\n";
            }
        }

        return $sections;
    }

    /**
     * The lines of a section that are JSON objects, decoded. Docker prints one object per line.
     *
     * @return list<array<string, mixed>>
     */
    public static function jsonLines(string $section): array
    {
        $objects = [];

        foreach (preg_split('/\R/', $section) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || $line[0] !== '{') {
                continue;
            }

            $decoded = json_decode($line, true);

            if (is_array($decoded)) {
                $objects[] = $decoded;
            }
        }

        return $objects;
    }
}
