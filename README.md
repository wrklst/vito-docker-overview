# Docker Overview for VitoDeploy

A [VitoDeploy](https://vitodeploy.com) plugin that shows, on one page, the Docker containers of all your servers:
what runs, in which version, whether newer images are waiting, and buttons to restart and update.

![Docker Overview inside Vito: one card per compose project with its services, an update waiting and an unhealthy container](docs/screenshot.png)

It is made for servers where applications live in Docker, usually as compose projects behind a site that Vito
manages, and where one wants to see them without logging in to each server.

## What it does

- Shows one card per compose project, by server, with a line per service: its name, its version, whether it runs, and
  buttons for its log, restart and stop or start. Containers that were not started by compose share a card.
- Says what can be updated where it can be updated: "v4.20.3 → v4.21.0" on the service and **Update** on the card.
  Where nothing has to be done, nothing is shown. What else is known (digests, ports, use of CPU and memory, newer major
  versions of a database) is in the [API](#api).
- Leaves out what is no service: a container that ended without an error right after it started, such as a migration
  or an entry of the compose file that only holds what others share.
- Adds an entry **Docker** to Vito's main navigation, with the number of projects that can be updated (without those
  left out of "Update all"), and an entry **Docker** to the menu of every server, after "Services". The first opens
  all servers, the second that server, both inside Vito's layout.
- Lists every server every hour, and on demand with "Check for updates".
- Shows the status inside Vito: the **Features** page of a server has a line on its containers, and the action
  **Status** lists its projects.
- Sends a message to the notification channels of the project when a check finds a newer image that was not
  waiting before, and when an action fails.
- A server without Docker says so on its own page and is left out of the list of all servers. A server whose
  Docker cannot be reached is listed with the reason.

Checks only read. Nothing on a server changes until someone uses one of the buttons.

## Updates

Two different things are told apart.

**A newer image for the same tag.** `postgres:18` today is not the image it was a month ago. Docker records the
digest an image was pulled with; the plugin compares it with the digest the registry has for the tag now. Vito asks
the registry itself, with one HEAD request and without signing in, which works for every public image. Where the
registry refuses Vito (a private image) or Vito may not ask it (a registry on the server's own network), the server
asks with the sign-in it has (`docker buildx imagetools inspect --raw`). Nothing is pulled. For images of several
architectures the digest of the index is compared, which is the one Docker records. The [API](#api) gives the state
as `outdated`, `current` or `unknown` with the reason; the page only tells the first, and only for projects it can
update. **Update** pulls the project and brings it up again.

**A newer version.** Where a tag is a version (`v4.20.3`, `2.7.1`, `18`, `8-alpine`, `v6.2.0-arm`), the tags of the
registry are searched for newer ones of the same kind: the same prefix, the same suffix and as many numbers. They
are shown as "v4.20.3 → v4.21.0", and **Update** moves the project there: it writes the new version into the compose file (or
into the variable of the `.env` that holds it) and brings the project up with it. If the project does not come up, the
old version goes back into the file together with the images and the data.

- A **database** (PostgreSQL, MySQL, MariaDB, Redis, MongoDB and their kin) only moves within its major version, 16.3 to
  16.6. The next major version does not read the files of the one before, so the page does not offer it.
- A version that is not written in the files the project is started from (it comes from an `extends` in another file,
  for example) stays as it is, and the log of the update says so. The other services are updated all the same.
- An image that is pinned by its digest stays.
- With `docker-overview.move_versions` set to `false` in Vito's configuration, compose files are never changed, and
  only newer images of the versions as they are written are pulled.

- For `18`, newer versions are `19` and above; `18.1` is not listed, because `18` moves there by itself and the
  comparison of digests finds that.
- Tags such as `latest`, `stable` or `main` are no versions; for them only the digest is compared.
- An image that was built on the server, or loaded from a file, is a **local image**: no registry knows it. The page
  does not mark it; the [API](#api) does, with its labels and the date it was built. Whether Docker recorded a digest
  for an image does not tell: with the containerd image store an image built on the server has one, too. So an image
  counts as local when Docker recorded none, or when the registry and the server's own question both say nobody has
  it. A private image on a server that is not signed in to its registry looks the same and counts as local as well.
- A container that names its image by digest is **pinned**.

What the registries said is stored with its time. The hourly listing asks them again when their answer is older
than a day; "Check for updates" always asks. A registry that fails leaves the state "Unknown" and says why;
it never breaks the page. A registry that limits requests (HTTP 429) is left alone until the time it names, or for
an hour, also by later checks, and what was known about its images before stays, marked with its time.

## Control

- **Restart**, **Stop**, **Start** for a container.
- **Restart** for a compose project (`docker compose restart`).
- **Update** for a compose project updates it the careful way, see "How a project is updated" below: the new
  images first, a checked backup of its databases, then the change, and a way back for images and data when the
  project does not come up healthy. Compose is called with the directory and the files the project was started
  from, as it records them in the labels of its containers.
- **Update all** does this for every project that has anything newer waiting, an image or a version, after a question
  that lists the new versions. Projects of one server run one after the other. A project that does not come up again
  goes back to what it was and is shown as failed; the others go on. "Leave out of Update all" in the menu of a
  project (⋯) takes it out.
- **Apply compose file**, in the same menu while nothing newer is waiting, is for a compose file that was changed on
  the server: the images are pulled, then `docker compose up -d` applies the change. A version raised by hand does not
  count as a newer image here and sets off neither the backup nor the way back. Where the pull brings a newer image
  for the same tag, the whole routine below runs. In a project with a file `.vito/update` only that file is run.
- **Logs** (for those who may manage the server) shows the last lines a container wrote (200 by default, 2000 at most), read from the server at that
  moment, with a refresh. Nothing of it is stored in Vito.

Restart, stop and both project actions ask before they run. Actions of one server run one after the other, in the
order they were asked for; one that waits says so. Different servers do not wait for each other, as long as Vito's
queue has a free worker. The page refreshes until the actions are done and shows the end of what the server said where
one failed; the [API](#api) gives it for every action. Actions are written to the server's logs in Vito. After an
action the server is listed again; a container that ran before and does not run afterwards makes it a failed action.

The plugin never removes a container, a volume or a network, and runs no `down`, no `prune` and no
`up --remove-orphans`. The one thing it removes is what an update of its own replaced: after an update that was
verified, the images the project ran on before, and the backups of updates before the last five.

## How a project is updated

"Update" follows the routine one writes by hand for an application that holds data:

1. **Pull.** The new images are fetched while everything keeps running. If the pull fails, nothing is stopped and
   nothing changes. If there is nothing newer for the images the containers were started with, the steps below are
   left out: at most `docker compose up -d` starts what does not run and replaces containers whose entry in the
   compose files was changed.
2. **Stop.** The containers that serve the application are stopped. Its data stores (PostgreSQL, MySQL, MariaDB,
   Redis, MongoDB and their kin, told by the name of the image) keep running.
3. **Backup.** The databases in the project's PostgreSQL containers are dumped with `pg_dump -Fc`, all but the one
   named `postgres`, MySQL and MariaDB with all databases in one dump, and each dump is checked, one of PostgreSQL
   only at its beginning: if it breaks off later, the update goes on. Redis and MongoDB are not dumped. Directories
   below the project directory that containers mount (with an SQLite file, uploads or settings in them; up to 5 GB
   each) are copied, as are the compose files; a file that is mounted by itself is not. All of it goes to
   `.vito/backups/<time>` in the project directory, readable by root only. If a backup fails, the update ends there
   and the application is started again as it was.
4. **Migrate.** If the project has a file `.vito/migrate`, it is run now: what the application needs between two
   versions and does not do by itself when it starts.
5. **Up.** `docker compose up -d` brings the project up on the new images.
6. **Verify.** Every container that ran before has to run again, none may be restarting, and every health check has
   to report healthy, within ten minutes (`update_wait_seconds`). Then `.vito/check` is run, if the project has
   one, and has to end with 0: a place for "the login page answers with 200" or "the API reports the version".
7. **Roll back**, if step 4, 5 or 6 failed: the previous images get their names back, the databases are restored from
   the dumps (those of PostgreSQL are dropped first; in MySQL and MariaDB a table the update added stays), the copied
   directories and compose files are put back, and the project is brought up as it was. Databases of PostgreSQL 12 and
   older are not restored (their dumps have to be read in by hand), and a version that was raised in the compose file
   by hand stays raised. The action is shown as failed, with what the containers logged.
8. **Clean up**, after a verified update: the images the project ran on before are removed, and of the backups in
   `.vito/backups` the newest five stay.

**A routine of your own.** A project with a file `.vito/update` is updated by that file instead, and the plugin
only verifies afterwards that everything that ran before runs again. That is for applications whose update is more
than new images and versions: a version the plugin cannot move, a patch that has to be merged onto a new release, an
image that is built on the server. A project of local images only cannot be updated from Vito, though, not even with
such a file.

The three files get `VITO_PROJECT`, `VITO_PROJECT_DIR` and `VITO_BACKUP_DIR` in their environment and are run as
root. So they are only run when they and the directory `.vito` belong to root and nobody else can write them;
otherwise the user who owns the project's files could have anything run as root. Set them up like this:

```sh
sudo install -d -o root -g root -m 755 /path/to/project/.vito
sudo install -o root -g root -m 755 my-check.sh /path/to/project/.vito/check
```

What the routine cannot know: data an application keeps in a named volume as plain files is not copied (dump it
in `.vito/migrate` if it matters), and a major upgrade of a database engine needs a dump and a restore by hand. Where
an update moved a database to a newer version, the older one may refuse its files after a roll back (Redis 8.0 those
of 8.12, MySQL 8.0 those of 8.4). The database is down then; in the newer version it starts again.

**Not for a project whose database keeps its files in a directory below the project directory**, such as `./pgdata`:
a roll back writes the copy of that directory, taken while the database ran, over the running database, which then
may not start again. All that is left is what step 3 saved. Take such a project out with "Leave out of Update all"
and update it on the server.

## Requirements

- VitoDeploy 4.x
- Docker on the server. The SSH user of the server is tried first; where that user may not talk to Docker,
  `sudo -n docker` is used, which needs sudo without a password, as Vito's own user has it.
- For updates: the compose plugin (`docker compose`), and compose files that still are where the project was
  started from.
- For private images and registries on the server's own network: `docker buildx` on the server, which Docker's own
  packages install. Public images need nothing on the server; Vito asks their registries itself.

## Installation

1. In Vito, open **Admin → Plugins** and install the plugin from the repository URL
   `https://github.com/wrklst/vito-docker-overview`.
2. Enable the plugin under **Installed**.
3. Open **Docker** in Vito's navigation, or `/docker-overview` on your Vito instance. Servers that were never
   checked are checked when the page is opened.

## What runs on a server

Every script starts by finding out how Docker answers:

```sh
docker version --format '{{.Server.Version}}'            # as the SSH user
sudo -n docker version --format '{{.Server.Version}}'    # only if that failed
```

The listing, once per check, in one SSH session:

```sh
docker version --format '{{.Server.Version}}'
docker compose version --short
docker ps -a --no-trunc --format '{{json .}}'
docker ps -aq --no-trunc
docker inspect <ids>
docker inspect --format '{{.Image}}' <ids>
docker image inspect <image ids>
docker stats --no-stream --no-trunc --format '{{json .}}'
docker system df --format '{{json .}}'
```

`docker inspect` answers with everything it knows, and Vito picks the fields it shows: name, image, labels, state,
health, restart policy, ports. (Asking Docker for chosen fields only turned out not to be reliable: on current
Docker a container without a health check or an image without labels made the whole answer fail.) The answer
includes the environment of the containers, where passwords live. It travels to Vito over the SSH connection, is
dropped when the answer is read, and is neither stored nor written to Vito's logs. What a command printed as an
error is shown as the reason why a server could not be read.

The question for updates, once a day and on "Check for updates", only for images whose registry refused Vito or is not public:

```sh
docker buildx version
docker buildx imagetools inspect --raw <image>    # its checksum is the digest
```

The actions:

```sh
docker restart <container>
docker stop <container>
docker start <container>
docker compose -p <project> --project-directory <dir> -f <file> [-f <file>] [--env-file <file>] restart
docker compose -p <project> --project-directory <dir> -f <file> … pull [--ignore-buildable]
docker tag <running image> vito-rollback/<project>-<service>:<time>     # so the way back needs no download
docker stop <containers that serve the application>
docker exec <database container> pg_dump | mysqldump …                  # into .vito/backups/<time>
<project dir>/.vito/migrate                                             # if present, as root
docker compose -p <project> --project-directory <dir> -f <file> … up -d
docker inspect <containers>                                             # until running and healthy
<project dir>/.vito/check                                               # if present, as root
docker rmi vito-rollback/…                                              # after a verified update
docker compose -p <project> --project-directory <dir> -f <file> … ps -a
docker logs --timestamps --tail <lines> <container>
```

Only names the last listing of that server returned (of containers, projects, services and images) and version tags
the registry named are ever put into a command, and only if they are names Docker itself allows (letters, digits, `_`,
`.`, `-`; for images also `/` and `:`). Paths come from the labels compose wrote and are quoted.

## What Vito asks registries

With `registry_lookups` on, Vito's own machine sends requests without signing in to:

- `https://hub.docker.com/v2/repositories/<namespace>/<repository>/tags` for the tags of images on Docker Hub,
- `https://<registry>/v2/<repository>/tags/list` for the tags of images elsewhere, such as `ghcr.io`,
- `https://<registry>/v2/<repository>/manifests/<tag>` (HEAD) for the digest of a tag; Docker Hub does not count
  these against its limit on pulls,
- the address a registry names for an anonymous token, if it is a public HTTPS address.

Registries on `localhost`, on an IP address or on a name without a dot are never asked from Vito.

## API

Below `/api/projects/{project}/servers/{server}/docker`, with an API key of Vito:

| Method | Path | Does |
| --- | --- | --- |
| `GET` | `/` | Docker on the server, its containers by compose project and the state of their images, as last checked |
| `POST` | `/check` | List the containers again and ask the registries. Answers at once with `202` |
| `POST` | `/containers/{name}/{restart\|stop\|start}` | Start the action. Answers `202` with the action |
| `POST` | `/projects/{name}/{restart\|update}` | Restart the project, or update it as **Update** on the page does, newer versions included. Answers `202` |
| `GET` | `/actions/{id}` | The action with its status (`running`, `done`, `failed`) and its output |
| `GET` | `/containers/{name}/logs?lines=200` | The last lines of the container's log |

`GET` and `POST /check` take a key that may read, the actions one that may write. An unknown name is `404`, a project
without known compose files `422` for `update`, a container or project that is being worked on `409`.

## Configuration

Defaults live in [`config.php`](config.php). Override them in Vito's configuration under the key `docker-overview`:

| Key | Default | Meaning |
| --- | --- | --- |
| `check_interval_minutes` | `60` | How often the containers of all servers are listed |
| `update_check_interval_hours` | `24` | How old the registries' answer may get before the scheduled check asks again |
| `update_wait_seconds` | `600` | How long a project gets to be up and healthy after an update before it is rolled back |
| `stale_after_hours` | `6` | Listings older than this are marked as old |
| `notify_on_new_updates` | `true` | Whether newly found newer images are sent to the notification channels |
| `vito_navigation` | `true` | Whether Vito's navigation gets the entries "Docker" (see below) |
| `registry_lookups` | `true` | Whether Vito itself asks public registries |
| `registry_timeout` | `10` | Seconds a registry gets for one answer |
| `log_lines`, `log_lines_max` | `200`, `2000` | Lines of a container's log shown by default, and at most |
| `drop_tables_on_uninstall` | `false` | Whether uninstalling also drops the tables |

The hourly check is the command `php artisan docker-overview:check`; `--server=ID` checks one server, `--updates`
asks the registries whatever the age of their answer.

## The entries in Vito's navigation

From Vito 4.4 on, the entries are Vito's own: the plugin registers one after "Sites" in the main navigation and one
after "Services" in the menu of a server, leading to `/docker-overview` and `/docker-overview?server=<id>`. A small
script ([`resources/assets/navigation.js`](resources/assets/navigation.js)), added to the pages Vito sends, gives them
the plugin's icon and the number and shows the overview in a frame in place of the page's content. If the script does
not run, the entries still open the overview on its own page.

Up to Vito 4.3 there is no place for plugins in the navigation, and the script adds the entries itself. That depends
on Vito's markup, which is not a public interface: if a Vito update changes it, the entries are missing until the
plugin follows; Vito itself is not affected, and the overview stays reachable at `/docker-overview`. Set
`vito_navigation` to `false` for neither.

## Who can see what

The overview shows the servers of all projects the signed-in user is a member of, with any role: listing containers
only reads. Servers of other projects are neither shown nor can they be checked. Restart, stop, start, update,
the switch for bulk updates and the log of a container take the role owner or admin in the project of the
server.

## Security

What the plugin does on your behalf, and where its limits are.

- **Who may do what.** Reading the overview takes membership of the project the server belongs to. Restart, stop,
  start, update and the log of a container take what Vito asks for managing the server (owner or admin). The
  API uses Vito's own tokens: `read` for the listing and the checks, `write` for actions, and the log additionally
  needs a user who may manage the server. Forms carry Vito's CSRF token.
- **What goes into a command.** Only names the last listing of that server returned (of containers, projects,
  services and images) and, where an update moves a version, the tag the registry named; and only if they consist of
  letters, digits, `_`, `.` and `-`, names of images also of `/` and `:`. Paths come from the labels compose wrote,
  must not hold quotes, `$`, backticks, backslashes or control characters, and are quoted. Image names are checked
  the same way before a registry or the server is asked about them.
- **What runs as root.** Docker itself, where the SSH user has to use sudo, and the routine of an update: dumps,
  copies, writing a new version into the compose files or the `.env`, and the files `.vito/update`, `.vito/migrate`
  and `.vito/check` of a project. The last three are refused unless they and `.vito` belong to root and nobody else
  can write them. Backups are only written into, and old ones only removed from, a `.vito/backups` that is a real
  directory of root; a link in its place ends the update, and the application is started again as it was. A mounted
  directory that has become a link is not written to when data is restored.
- **What that does not change.** Whoever can write the compose file of a project can have any container started
  the next time someone updates it or applies the file, and a container can be given the whole machine. That is how
  Docker works and no plugin can take it away: let the compose files of a project belong to people you would
  give root on that server, or to root.
- **Secrets.** `docker inspect` answers with the environment of the containers. It is dropped when the answer is
  read and is neither stored nor logged; a test holds that. The log of a container is read on request and not
  stored. When an update fails, the last lines its containers wrote are kept with the action, so that one can see
  why; they are visible to everyone who can see the overview of that server.
- **Registries.** Vito asks public registries without signing in and follows no redirects. It never asks
  `localhost`, an IP address, a name without a dot, or a name that resolves to a private, loopback, link-local or
  reserved address; a token is only fetched from a public HTTPS address. That keeps the name of an image from
  pointing Vito at a service on its own network. (The check and the request are two lookups; a name that changes
  its address between them is not caught.)
- **The script in Vito's pages.** The navigation entry is a static file from this repository, added to Vito's HTML.
  It reads four numbers from the plugin, shows one of them and writes no data into the page as HTML. Set
  `vito_navigation` to `false` to leave Vito's pages untouched.

## Limitations

- "Update" and "Apply compose file" run compose with the files as they are on the server. If someone changed them since the project was
  started, those changes are applied too.
- While a project is updated its application is down: from the stop until the new containers are healthy.
- Compose files that need more than compose records in its labels (profiles, variables from the shell that started
  the project) cannot be reproduced; update such a project on the server.
- Newer versions are only found among tags of exactly the same kind: for `1.27-alpine3.22` not `1.28-alpine3.23`.
  Docker Hub is asked for the 300 most recently pushed tags, other registries for up to 5000.
- CPU and memory are a snapshot of the last listing, not a graph.
- Swarm services and Kubernetes are not shown as such; their containers appear as containers outside compose.
- Logs are the last lines on request; there is no live stream.

## Development

The plugin only resolves inside a VitoDeploy checkout. `bin/ci` takes care of that: it keeps a checkout in `.vito/`,
installs the plugin into it and runs what the GitHub workflow runs: code style, static analysis, the tests, and a
check with cached routes and configuration, as Vito runs in production.

```sh
bin/ci                  # against Vito 4.4.0
VITO_REF=4.x bin/ci     # against the moving release branch
```

The tests need no Docker: the scripts of the plugin are run against stand-ins for `docker` and `sudo`, and the
listing they read was captured from a real host.

Version 0.1.0 was also run by hand against a real server (Docker 29.10, Compose 5.8, Ubuntu 26.04, arm64), as a
user with sudo and as a user in the `docker` group, and against Docker Hub and ghcr.io: the listing, every state
of the update check, restart, stop and start, restart of a project, "Pull and up" and the logs. The update routine
of 0.2.0 was run there as well: an update that goes through, one whose check fails after a migration changed the
data (database, mounted directory and image came back), one with nothing new, a routine of the project's own, and
files in `.vito` that are refused because they do not belong to root or others can write them. Not run against a
real server yet: the actions through Vito's own queue worker and from the browser, and older Docker versions.

<!-- wrklst-plugins:start -->
## Feedback and contributing

Found a bug, something that reads wrong, or a case the plugin does not know? Please
[open an issue](https://github.com/wrklst/vito-docker-overview/issues/new). Say which version of the plugin and of Vito you run, and
what you expected. Ideas and pull requests are just as welcome; for anything larger, an issue first saves both sides
work. Before a pull request, run `bin/ci`.

Security issues please not in a public issue: write to [tobias@wrklst.art](mailto:tobias@wrklst.art). The same
address is there for anything else, too.

## More plugins for Vito

Made and used by [WrkLst](https://github.com/wrklst) for their own servers, all open source and installable from
**Admin → Plugins** in Vito:

| Plugin | What it does |
| --- | --- |
| [Dashboard](https://github.com/wrklst/vito-dashboard) | Everything that needs attention on one page: updates, restarts, new versions of Vito and its plugins; with the plugins below also sites and containers that are down, and failed backups. |
| [Site Monitor](https://github.com/wrklst/vito-site-monitor) | Checks every site every few minutes, says when one is down and when it is back, and warns before certificates expire. |
| [Backup Policies](https://github.com/wrklst/vito-backup-policies) | Nightly site backups: files and MySQL or MariaDB databases in one archive, kept as long as you set, with restore. |
| [WordPress Overview](https://github.com/wrklst/vito-wordpress-overview) | All WordPress sites with waiting core, plugin and theme updates, and the updates installed from one place. |
| **Docker Overview** (this one) | The Docker containers of all servers by compose project: what runs, what can be updated, restart and update with a safe routine. |
| [SSH Access](https://github.com/wrklst/vito-ssh-access) | Who may log in where: keys of people given access to Linux users of servers, and taken away again, one by one. |

### Moving to Vito?

Moving Hetzner Cloud servers from SpinupWP or Laravel Forge? Use the [Vito Migrator](https://github.com/wrklst/migrate-server-to-vito)
together with your AI assistant (we recommend [Herd Studio](https://herd.laravel.com)) to migrate your servers and sites
cleanly: it records what every site is set up with, says what a move would lose, and walks through the move step by step.
<!-- wrklst-plugins:end -->

## License

[GNU Affero General Public License v3.0](LICENSE), the license of VitoDeploy itself.
