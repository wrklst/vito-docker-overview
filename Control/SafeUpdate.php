<?php

namespace App\Vito\Plugins\Wrklst\VitoDockerOverview\Control;

/**
 * The routine an update of a compose project follows. It is the routine one writes by hand for an application
 * that holds data: nothing is stopped before the new images are there, the databases are saved and the saves
 * are checked before anything changes, the application is only called updated when it runs and is healthy, and
 * when it is not, the images AND the data go back to what they were.
 *
 *   1. pull            the new images; the project keeps running. Nothing new: nothing happens.
 *   2. stop            the containers that serve the application; its databases keep running.
 *   3. backup          every PostgreSQL, MySQL and MariaDB database of the project is dumped and the dump is
 *                      checked; directories below the project directory that containers mount (an SQLite
 *                      file, uploads) are copied. A backup that fails ends the update: the application is
 *                      started again as it was.
 *   4. migrate         .vito/migrate of the project, if it has one: what the application needs between two
 *                      versions and does not do by itself when it starts.
 *   5. up              compose brings the project up on the new images.
 *   6. verify          every container that ran before runs again, none restarts, every health check is
 *                      healthy; then .vito/check of the project, if it has one.
 *   7. roll back       if 4, 5 or 6 failed: the previous images under their names again, the databases and
 *                      the copied directories restored, the project up as it was. The action counts as failed.
 *   8. clean up        after a verified update: the images the project ran on before are removed, and of the
 *                      backups of earlier updates the newest five stay.
 *
 * A project that has a routine of its own, .vito/update, is updated by that instead: applications whose
 * update is more than new images (a version that is pinned in the compose file, patches that have to be
 * merged) bring their own.
 *
 * The three files in .vito are run as root. They are only run when they belong to root and nobody else can
 * write them or the directory they are in; otherwise the user of a site could have anything run as root.
 */
class SafeUpdate
{
    private const string DATABASES = '/(^|[\/_-])(postgres|postgresql|pgvector|postgis|timescaledb|mysql|mariadb|percona)([:@_-]|$)/i';

    private const string STORES = '/(^|[\/_-])(postgres|postgresql|pgvector|postgis|timescaledb|mysql|mariadb|percona|redis|valkey|keydb|mongo|mongodb|memcached)([:@_-]|$)/i';

    /**
     * Whether a container holds data others work with, going by the name of its image.
     */
    public static function isStore(string $image): bool
    {
        return preg_match(self::STORES, (string) preg_replace('/@sha256:.*$/', '', $image)) === 1;
    }

    /**
     * The lines of the routine, to be put between the lines that find Docker and the lines that end the script.
     *
     * @param  string  $compose  How compose is called for the project.
     * @param  list<array<string, mixed>>  $containers  The containers of the project, from the last listing.
     * @param  list<string>  $pull  Services to pull; empty means all.
     * @param  array<string, array{image: string, from: string, to: string}>  $moves  Service => the version it moves to.
     * @param  list<string>  $files  The compose and environment files of the project, where a version can be named.
     * @return list<string>
     */
    public static function lines(string $project, string $directory, string $compose, array $containers, array $pull, int $wait = 600, array $moves = [], array $files = []): array
    {
        // In a pattern of sed only the dot of a name means more than itself.
        $pattern = fn (string $value): string => str_replace('.', '\\.', $value);
        $moveLines = implode("\n            ", array_map(fn (string $service, array $move): string => 'move_version '.escapeshellarg($service).' '.escapeshellarg($move['image']).' '.escapeshellarg($move['from']).' '.escapeshellarg($move['to']).' '.escapeshellarg($pattern($move['image'])).' '.escapeshellarg($pattern($move['from'])).' || SKIPPED=1', array_keys($moves), $moves));
        $moveFiles = implode(' ', array_map('escapeshellarg', array_values(array_filter($files, fn (mixed $file): bool => Shell::validPath($file)))));
        $moving = $moves === [] ? '' : 'say "versions"';

        $marker = Shell::MARKER;
        $names = fn (array $containers): string => implode(' ', array_map(fn (array $container): string => escapeshellarg((string) $container['name']), $containers));
        $valid = array_values(array_filter($containers, fn (array $container): bool => Shell::validName($container['name'] ?? null)));
        $running = array_values(array_filter($valid, fn (array $container): bool => ($container['state'] ?? '') === 'running'));
        $image = fn (array $container): string => (string) preg_replace('/@sha256:.*$/', '', (string) ($container['image'] ?? ''));

        $serving = $names(array_filter($running, fn (array $container): bool => ! self::isStore($image($container))));
        $databases = $names(array_filter($running, fn (array $container): bool => preg_match(self::DATABASES, $image($container)) === 1));
        $before = $names($running);
        $all = $names($valid);
        $services = $pull === [] ? '' : ' '.implode(' ', array_map('escapeshellarg', $pull));
        $project = escapeshellarg($project);
        $directory = escapeshellarg($directory);

        return explode("\n", <<<BASH
        # The routine decides itself what a failure means.
        set +e
        compose() { {$compose} "\$@"; }
        root() { if [ "\$(id -u)" = "0" ]; then "\$@"; else sudo -n "\$@"; fi; }
        say() { echo "{$marker}step:\$1"; }
        PROJECT={$project}; DIR={$directory}; TS=\$(date -u +%Y%m%d-%H%M%S)
        BACKUP="\$DIR/.vito/backups/\$TS"
        SERVING="{$serving}"; DATABASES="{$databases}"; BEFORE="{$before}"; ALL="{$all}"
        eval "SERVING=(\$SERVING)"; eval "DATABASES=(\$DATABASES)"; eval "BEFORE=(\$BEFORE)"; eval "ALL=(\$ALL)"

        # A file of the project that is run as root: only when nobody but root can change it.
        trusted() {
            root test -f "\$1" && root test -x "\$1" || return 1
            [ "\$(root stat -c '%U' "\$1")" = "root" ] && [ "\$(root stat -c '%U' "\$(dirname "\$1")")" = "root" ] || { echo "\$1 is not run: it and its directory have to belong to root."; return 1; }
            for path in "\$1" "\$(dirname "\$1")"; do
                case "\$(root stat -c '%A' "\$path")" in ?????w*|????????w*) echo "\$1 is not run: others than root can write \$path."; return 1 ;; esac
            done
            return 0
        }
        # Where the backups go. The project directory may belong to the user of a site, and what is written and
        # removed here is written and removed as root: so only into a real directory of root, never through a link
        # somebody put in its place.
        rooted() {
            root test -d "\$1" && ! root test -L "\$1" && [ "\$(root stat -c '%U' "\$1")" = "root" ] || return 1
            case "\$(root stat -c '%A' "\$1")" in ?????w*|????????w*) return 1 ;; esac
        }
        backup_place() {
            local dir
            for dir in "\$DIR/.vito" "\$DIR/.vito/backups"; do
                if root test -e "\$dir" || root test -L "\$dir"; then
                    rooted "\$dir" || { echo "\$dir is not a directory that belongs to root alone, so no backup is written there."; return 1; }
                else
                    root install -d -o root -g root -m 755 "\$dir" || return 1
                fi
            done
            root chmod 700 "\$DIR/.vito/backups" && root install -d -o root -g root -m 700 "\$BACKUP" "\$BACKUP/compose"
        }
        # A version that is pinned in the compose files is moved there: the tag after the name of the image, or the
        # variable that holds it. What was changed is kept as it was, and goes back when the update does.
        FILES=({$moveFiles}); declare -A TARGET; MOVED=0; SKIPPED=0
        keep() {
            grep -qxF "\$1" "\$WORK/edited" 2>/dev/null && return 0
            local n=\$(( \$(wc -l < "\$WORK/edited") + 1 ))
            root cp -a "\$1" "\$WORK/original-\$n" && echo "\$1" >> "\$WORK/edited"
        }
        unmove() {
            local n=0 path
            while read -r path; do n=\$((n + 1)); root cp -a "\$WORK/original-\$n" "\$path"; done < "\$WORK/edited"
            [ "\$MOVED" = "1" ] && echo "The compose files name the versions of before again."
            MOVED=0; : > "\$WORK/edited"
        }
        move_version() {
            local service="\$1" image="\$2" old="\$3" new="\$4" image_p="\$5" old_p="\$6" file var env images n=0
            mkdir -p "\$WORK/try"
            for file in "\${FILES[@]}" "\$DIR/.env"; do n=\$((n + 1)); rm -f "\$WORK/try/\$n"; root test -f "\$file" && root cp -a "\$file" "\$WORK/try/\$n"; done
            for file in "\${FILES[@]}" "\$DIR/.env"; do
                root test -f "\$file" || continue
                # The tag written out after the image, also as the value a variable falls back to.
                if root grep -qE "\$image_p:\$old_p([^A-Za-z0-9._-]|\$)" "\$file"; then
                    keep "\$file" && root sed -i -E "s~\$image_p:\$old_p([^A-Za-z0-9._-]|\$)~\$image:\$new\\1~g" "\$file"
                fi
                if root grep -qE "\$image_p[^[:space:]]*:-\$old_p\\}" "\$file"; then
                    keep "\$file" && root sed -i -E "\\~\$image_p~ s~:-\$old_p\\}~:-\$new}~g" "\$file"
                fi
                # The tag in a variable: the variables the line of the image names, where a file sets one to this version.
                for var in \$(root grep -hE "image:.*\$image_p" "\$file" 2>/dev/null | grep -oE '\\\$\\{?[A-Za-z_][A-Za-z0-9_]*' | tr -d '\${' | sort -u); do
                    for env in "\${FILES[@]}" "\$DIR/.env"; do
                        root test -f "\$env" || continue
                        if root grep -qE "^[[:space:]]*(export[[:space:]]+)?\$var=[\"']?\$old_p[\"']?[[:space:]]*\$" "\$env"; then
                            keep "\$env" && root sed -i -E "s~^([[:space:]]*(export[[:space:]]+)?\$var=[\"']?)\$old_p([\"']?[[:space:]]*)\$~\\1\$new\\3~" "\$env"
                        fi
                    done
                done
            done
            # Read whole before it is searched: a search that ends early would count as a failure of compose.
            images=\$(compose config --images 2>/dev/null)
            if grep -qE "(^|/)\$image_p:\$(printf '%s' "\$new" | sed 's/\\./\\\\./g')\$" <<< "\$images"; then
                TARGET["\$service"]="\$image:\$new"; MOVED=1
                echo "\$service: \$image \$old -> \$new"
            else
                echo "\$service: the version \$old of \$image is not named in the compose files in a way that can be moved from here. It stays as it is; change it there by hand."
                n=0
                for file in "\${FILES[@]}" "\$DIR/.env"; do n=\$((n + 1)); root test -f "\$WORK/try/\$n" && root cp -a "\$WORK/try/\$n" "\$file"; done
                return 1
            fi
        }

        hook() { root env VITO_PROJECT="\$PROJECT" VITO_PROJECT_DIR="\$DIR" VITO_BACKUP_DIR="\$BACKUP" "\$DIR/.vito/\$1"; }

        # Until every container that ran before runs, none restarts and every health check is healthy.
        settled() {
            local i c state health
            for i in \$(seq 1 \$(({$wait} / 5))); do
                PENDING=""
                for c in "\${BEFORE[@]}"; do
                    state=\$(dk inspect -f '{{.State.Status}}' "\$c" 2>/dev/null || echo gone)
                    health=\$(dk inspect -f '{{json .State}}' "\$c" 2>/dev/null | grep -oE '"Health":\\{"Status":"[a-z]+"' | cut -d'"' -f6)
                    if [ "\$state" != "running" ] || [ "\$health" = "starting" ] || [ "\$health" = "unhealthy" ]; then PENDING="\$PENDING \$c(\$state\${health:+, \$health})"; fi
                done
                [ -z "\$PENDING" ] && return 0
                sleep 5
            done
            echo "Not up after {$wait} seconds:\$PENDING"
            return 1
        }

        dump_databases() {
            local c dbs db file tables
            for c in "\${DATABASES[@]}"; do
                if dk exec "\$c" sh -c 'command -v pg_dump' > /dev/null 2>&1; then
                    dbs=\$(dk exec "\$c" sh -c 'psql -U "\${POSTGRES_USER:-postgres}" -d postgres -At -c "SELECT datname FROM pg_database WHERE NOT datistemplate AND datname <> '"'"'postgres'"'"'"') || { echo "\$c: its databases cannot be listed."; return 1; }
                    for db in \$dbs; do
                        file="\$BACKUP/\$c.\$db.pgdump"
                        dk exec -e DB="\$db" "\$c" sh -c 'pg_dump -U "\${POSTGRES_USER:-postgres}" -Fc "\$DB"' | root tee "\$file" > /dev/null || { echo "\$c: the dump of \$db failed."; return 1; }
                        tables=\$(root cat "\$file" | dk exec -i "\$c" pg_restore -l 2>/dev/null | grep -c ' TABLE DATA ' || true)
                        [ "\$(root head -c 5 "\$file")" = "PGDMP" ] || { echo "\$c: the dump of \$db is not a dump."; return 1; }
                        echo "\$c: \$db saved (\$(root du -h "\$file" | cut -f1), \$tables tables)"
                    done
                elif dk exec "\$c" sh -c 'command -v mariadb-dump || command -v mysqldump' > /dev/null 2>&1; then
                    file="\$BACKUP/\$c.all-databases.sql.gz"
                    dk exec "\$c" sh -c '\$(command -v mariadb-dump || command -v mysqldump) --all-databases --single-transaction --routines --triggers -uroot -p"\${MYSQL_ROOT_PASSWORD:-\$MARIADB_ROOT_PASSWORD}"' | gzip -c | root tee "\$file" > /dev/null || { echo "\$c: the dump failed."; return 1; }
                    [ "\$(root sh -c "gunzip -c '\$file' | tail -c 400 | grep -c 'Dump completed'")" -gt 0 ] || { echo "\$c: the dump did not finish."; return 1; }
                    echo "\$c: all databases saved (\$(root du -h "\$file" | cut -f1))"
                fi
            done
        }

        # Directories below the project directory that containers mount: an SQLite file, uploads, settings.
        binds() {
            local c
            for c in "\${ALL[@]}"; do dk inspect -f '{{range .Mounts}}{{if eq .Type "bind"}}{{println .Source}}{{end}}{{end}}' "\$c" 2>/dev/null; done | sort -u | while read -r source; do
                case "\$source" in "\$DIR"/*) root test -d "\$source" && echo "\${source#\$DIR/}" ;; esac
            done
        }
        copy_binds() {
            local rel size
            for rel in \$(binds); do
                size=\$(root du -sm "\$DIR/\$rel" | cut -f1)
                if [ "\$size" -gt 5120 ]; then echo "\$rel is not copied: \$size MB."; continue; fi
                root mkdir -p "\$BACKUP/binds/\$rel" && root cp -a "\$DIR/\$rel/." "\$BACKUP/binds/\$rel/" || { echo "\$rel could not be copied."; return 1; }
                echo "\$rel copied (\$size MB)"
            done
        }

        restore() {
            local c file db rel
            for c in "\${DATABASES[@]}"; do
                for file in \$(root sh -c "ls '\$BACKUP'/\$c.*.pgdump 2>/dev/null"); do
                    db=\$(basename "\$file" .pgdump); db=\${db#\$c.}
                    for i in \$(seq 1 24); do dk exec "\$c" sh -c 'pg_isready -q -U "\${POSTGRES_USER:-postgres}"' 2>/dev/null && break; sleep 5; done
                    dk exec -e DB="\$db" "\$c" sh -c 'dropdb -U "\${POSTGRES_USER:-postgres}" --force "\$DB" && createdb -U "\${POSTGRES_USER:-postgres}" "\$DB"' \\
                        && root cat "\$file" | dk exec -i -e DB="\$db" "\$c" sh -c 'pg_restore -U "\${POSTGRES_USER:-postgres}" -d "\$DB"' \\
                        && echo "\$c: \$db restored" || { echo "\$c: \$db COULD NOT BE RESTORED. Its dump is \$file."; RESTORED=0; }
                done
                file="\$BACKUP/\$c.all-databases.sql.gz"
                if root test -f "\$file"; then
                    root sh -c "gunzip -c '\$file'" | dk exec -i "\$c" sh -c '\$(command -v mariadb || command -v mysql) -uroot -p"\${MYSQL_ROOT_PASSWORD:-\$MARIADB_ROOT_PASSWORD}"' \\
                        && echo "\$c: all databases restored" || { echo "\$c: ITS DATABASES COULD NOT BE RESTORED. The dump is \$file."; RESTORED=0; }
                fi
            done
            for rel in \$(root sh -c "cd '\$BACKUP/binds' 2>/dev/null && find . -mindepth 1 -maxdepth 6 -type d" | sed 's#^\\./##'); do
                # Only the directories that were copied themselves, not what lies inside them.
                root test -d "\$DIR/\$rel" && grep -qxF "\$rel" <<< "\$(binds)" || continue
                # Not through a link somebody put in the place of the directory since it was copied.
                if root test -L "\$DIR/\$rel"; then echo "\$rel is a link now and is not written to. Its copy is in \$BACKUP/binds/\$rel."; RESTORED=0; continue; fi
                root rsync -a --delete "\$BACKUP/binds/\$rel/" "\$DIR/\$rel/" 2>/dev/null || { root sh -c "rm -rf '\$DIR/\$rel' && cp -a '\$BACKUP/binds/\$rel' '\$DIR/\$rel'"; }
                echo "\$rel restored"
            done
        }

        roll_back() {
            say "roll back"
            RESTORED=1
            compose stop > /dev/null 2>&1 || true
            # The previous images under the names the compose files use, so that "up" starts those again.
            while read -r tag reference; do
                [ -n "\$tag" ] && dk tag "\$tag" "\$reference" 2>/dev/null && echo "\$reference is the previous image again"
            done < "\$WORK/previous"
            for file in \$(root sh -c "ls '\$BACKUP/compose' 2>/dev/null"); do root cp -a "\$BACKUP/compose/\$file" "\$DIR/\$file"; done
            unmove
            if [ \${#DATABASES[@]} -gt 0 ]; then dk start "\${DATABASES[@]}" > /dev/null 2>&1 || compose up -d > /dev/null 2>&1; fi
            if [ "\$CHANGED_DATA" = "1" ]; then restore; fi
            compose up -d 2>&1 | tail -n 20
            # The previous images have their names again; the names they were kept under are not needed any more.
            while read -r tag reference; do [ -n "\$tag" ] && dk rmi "\$tag" > /dev/null 2>&1; done < "\$WORK/previous"
            if settled && [ "\$RESTORED" = "1" ]; then echo "The project runs as it did before the update."; else echo "THE PROJECT DOES NOT RUN AS BEFORE. Its backup is in \$BACKUP."; fi
            FAILED=1
        }

        update() {
            WORK=\$(mktemp -d); CHANGED_DATA=0; : > "\$WORK/previous"; : > "\$WORK/edited"

            # 0. A routine of its own.
            if root test -e "\$DIR/.vito/update"; then
                say "the project's own routine (.vito/update)"
                trusted "\$DIR/.vito/update" || { FAILED=1; return; }
                hook update 2>&1 | tail -n 200 || FAILED=1
                [ "\${PIPESTATUS[0]}" = "0" ] || FAILED=1
                if [ "\$FAILED" = "0" ]; then say "verify"; settled || FAILED=1; fi
                return
            fi

            # The versions the compose files name, before anything is pulled.
            {$moving}
            {$moveLines}

            # 1. The new images, while everything keeps running.
            say "pull"
            BUILDABLE=""
            if grep -q -- --ignore-buildable <<< "\$(dk compose pull --help 2>/dev/null)"; then BUILDABLE="--ignore-buildable"; fi
            compose pull \$BUILDABLE{$services} 2>&1 || { unmove; FAILED=1; echo; echo "{$marker}step-failed:pull"; return; }

            local c reference current new changed=0
            for c in "\${ALL[@]}"; do
                reference=\$(dk inspect -f '{{.Config.Image}}' "\$c" 2>/dev/null) || continue
                current=\$(dk inspect -f '{{.Image}}' "\$c")
                service=\$(dk inspect -f '{{index .Config.Labels "com.docker.compose.service"}}' "\$c" 2>/dev/null || echo "\$c")
                # A service that moves to another version gets the image of that version.
                wanted=\${TARGET["\$service"]:-\$reference}
                new=\$(dk image inspect -f '{{.Id}}' "\$wanted" 2>/dev/null || echo "\$current")
                if [ "\$new" != "\$current" ]; then
                    changed=1
                    tag="vito-rollback/\$PROJECT-\$service:\$TS"
                    dk tag "\$current" "\$tag" && echo "\$tag \${reference%%@sha256:*}" >> "\$WORK/previous"
                    echo "\$c: a newer image is here: \$wanted"
                fi
            done
            if [ "\$changed" = "0" ]; then
                echo "Every container runs the image the registry has. Nothing was changed."
                # A version was asked for and none could be moved: that is not "updated".
                if [ "\$SKIPPED" = "1" ]; then unmove; FAILED=1; echo; echo "{$marker}step-failed:versions"; return; fi
                # Containers that were created and never started, or files that changed since: compose decides.
                compose up -d 2>&1 | tail -n 20 || FAILED=1
                return
            fi

            # 2. and 3. Stop what serves the application, then save what it holds.
            say "stop"
            if [ \${#SERVING[@]} -gt 0 ]; then dk stop -t 60 "\${SERVING[@]}" > /dev/null 2>&1 || true; echo "stopped: \${SERVING[*]}"; fi

            say "backup"
            PLACED=1; backup_place || PLACED=0
            for file in \$(compose config --no-interpolate > /dev/null 2>&1; dk inspect -f '{{index .Config.Labels "com.docker.compose.project.config_files"}}' "\${ALL[0]}" 2>/dev/null | tr ',' ' '); do
                case "\$file" in "\$DIR"/*) [ "\$PLACED" = "1" ] && root cp -a "\$file" "\$BACKUP/compose/\$(basename "\$file")" ;; esac
            done
            # The backup holds the files as they were before a version was moved in them.
            n=0; while read -r path; do n=\$((n + 1)); [ "\$PLACED" = "1" ] && root test -f "\$BACKUP/compose/\$(basename "\$path")" && root cp -a "\$WORK/original-\$n" "\$BACKUP/compose/\$(basename "\$path")"; done < "\$WORK/edited"
            if [ "\$PLACED" = "0" ] || ! dump_databases || ! copy_binds; then
                unmove
                echo "The backup failed, so nothing was changed. The application is started again as it was."
                if [ \${#SERVING[@]} -gt 0 ]; then dk start "\${SERVING[@]}" > /dev/null 2>&1; fi
                while read -r tag reference; do [ -n "\$tag" ] && dk tag "\$tag" "\$reference" 2>/dev/null; done < "\$WORK/previous"
                FAILED=1; echo; echo "{$marker}step-failed:backup"
                return
            fi

            # From here on the data may change: a failure restores it.
            CHANGED_DATA=1

            # 4. What the application needs between two versions.
            if root test -e "\$DIR/.vito/migrate"; then
                say "migrate (.vito/migrate)"
                if ! trusted "\$DIR/.vito/migrate" || ! hook migrate 2>&1 | tail -n 100 || [ "\${PIPESTATUS[0]}" != "0" ]; then echo; echo "{$marker}step-failed:migrate"; roll_back; return; fi
            fi

            # 5. and 6.
            say "up"
            compose up -d 2>&1 | tail -n 40
            [ "\${PIPESTATUS[0]}" = "0" ] || { echo; echo "{$marker}step-failed:up"; roll_back; return; }

            say "verify"
            if ! settled; then
                for c in "\${BEFORE[@]}"; do dk logs --tail 15 "\$c" 2>&1 | sed "s/^/  \$c: /" | tail -n 15; done
                echo; echo "{$marker}step-failed:verify"; roll_back; return
            fi
            if root test -e "\$DIR/.vito/check"; then
                if ! trusted "\$DIR/.vito/check" || ! hook check 2>&1 | tail -n 50 || [ "\${PIPESTATUS[0]}" != "0" ]; then echo; echo "{$marker}step-failed:check (.vito/check)"; roll_back; return; fi
            fi
            compose ps -a 2>&1 | tail -n 30

            # 8. The images of before, and the backups of updates long past.
            say "clean up"
            while read -r tag reference; do [ -n "\$tag" ] && dk rmi "\$tag" > /dev/null 2>&1 && echo "the previous image of \$reference is removed"; done < "\$WORK/previous"
            # The version a service moved away from still has its own name. Docker keeps it where another container uses it.
            if [ "\$MOVED" = "1" ]; then while read -r tag reference; do [ -n "\$tag" ] && dk rmi "\$reference" > /dev/null 2>&1; done < "\$WORK/previous"; fi
            if rooted "\$DIR/.vito" && rooted "\$DIR/.vito/backups"; then root sh -c "ls -1dt '\$DIR'/.vito/backups/*/ 2>/dev/null | tail -n +6 | xargs -r rm -rf"; fi
            echo "The backup of before this update is kept in \$BACKUP."
        }

        FAILED=0
        update
        rm -rf "\$WORK"
        BASH);
    }
}
