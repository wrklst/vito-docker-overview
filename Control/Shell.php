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
     * (with what Docker and sudo said) and ends the script; that is an answer, not an error.
     *
     * Afterwards `dk` runs Docker, `dkt <seconds>` runs it with a time limit, and `ask <name> <command…>` prints
     * the section of that name with what the command wrote. What a failing command wrote to stderr is never
     * thrown away: it follows as the section "error:<name>".
     */
    public static function locateDocker(): string
    {
        $marker = self::MARKER;

        return <<<BASH
        export LC_ALL=C
        if ! command -v docker >/dev/null 2>&1; then echo "{$marker}no_docker"; echo "{$marker}end"; exit 0; fi
        SUDO=0
        WHY=\$(docker version --format '{{.Server.Version}}' 2>&1 >/dev/null) || {
            SUDO=1
            WHY2=\$(sudo -n docker version --format '{{.Server.Version}}' 2>&1 >/dev/null) || {
                echo "{$marker}no_access"
                printf '%s\\n%s\\n' "\$WHY" "\$WHY2" | tail -c 1500
                echo "{$marker}end"
                exit 0
            }
        }
        dk() { if [ "\$SUDO" = "1" ]; then sudo -n docker "\$@"; else docker "\$@"; fi; }
        dkt() {
            LIMIT="\$1"; shift
            if ! command -v timeout >/dev/null 2>&1; then dk "\$@"
            elif [ "\$SUDO" = "1" ]; then timeout "\$LIMIT" sudo -n docker "\$@"
            else timeout "\$LIMIT" docker "\$@"; fi
        }
        exec 3>&1
        ask() {
            SECTION="\$1"; shift
            echo "{$marker}\$SECTION"
            CODE=0
            SAID=\$("\$@" 2>&1 1>&3) || CODE=\$?
            echo
            if [ "\$CODE" != "0" ]; then
                echo "{$marker}error:\$SECTION"
                if [ "\$CODE" = "124" ]; then echo "no answer within the time limit"; fi
                printf '%s\\n' "\$SAID" | tail -c 1500
            fi
        }
        BASH;
    }

    /**
     * What a script printed, cut into the sections its markers name. A marker is a line of its own; the text of
     * a section is cut out in one piece, so an answer of many megabytes costs no more than its size.
     *
     * @return array<string, string>
     */
    public static function sections(string $output): array
    {
        $sections = [];

        if (preg_match_all('/^'.preg_quote(self::MARKER, '/').'([A-Za-z0-9_:.-]+)\r?$/m', $output, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return $sections;
        }

        foreach ($matches[0] as $index => [$line, $offset]) {
            $start = min(strlen($output), $offset + strlen($line) + 1);
            $end = $matches[0][$index + 1][1] ?? strlen($output);

            $sections[$matches[1][$index][0]] = substr($output, $start, max(0, $end - $start));
        }

        return $sections;
    }

    /**
     * A section that is one JSON document, as `docker inspect` prints it: an array of objects over many lines.
     * Null when it is not complete JSON, which is what a cut-off answer looks like.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function jsonArray(string $section): ?array
    {
        $section = trim($section);

        if ($section === '') {
            return [];
        }

        $decoded = json_decode($section, true, 64, JSON_INVALID_UTF8_SUBSTITUTE);

        return is_array($decoded) && array_is_list($decoded) ? array_values(array_filter($decoded, 'is_array')) : null;
    }

    /**
     * What a failing command said, short enough to be shown.
     */
    public static function reason(string $said): string
    {
        $said = trim((string) preg_replace('/\s+/', ' ', mb_scrub($said)));

        return $said === '' ? 'the command failed without saying why' : mb_substr($said, 0, 300);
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
