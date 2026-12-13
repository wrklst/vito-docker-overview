# Docker Overview for VitoDeploy

A [VitoDeploy](https://vitodeploy.com) plugin that shows, on one page, the Docker containers of all your servers:
what runs, in which version, whether newer images are waiting, and buttons to restart and update.

It is made for servers where applications live in Docker, usually as compose projects behind a site that Vito
manages, and where one wants to see them without logging in to each server.

## What it does

- Lists the containers of every server you have access to, by server and compose project. Containers that were not
  started by compose are a group of their own. Servers with newer images waiting come first.
- Shows for each container its image and tag, the version the image states about itself
  (`org.opencontainers.image.version`), state and health, how long it has been up, CPU and memory, published ports;
  opened, also the restart policy, how often Docker restarted it, when the image was built and what it says about
  itself.
- Shows for each server the versions of Docker and Compose and what images, containers, volumes and the build cache
  take of the disk.
- Adds an entry **Docker** to Vito's main navigation, with the number of projects that have a newer image waiting,
  and an entry **Docker** to the menu of every server, after "Services". The first opens all servers, the second
  that server, both inside Vito's layout.
- Filters: everything, projects with newer images, containers that need a look (unhealthy, restarting, ended with
  an error), servers that could not be checked.
- Lists every server every hour, and on demand with "Check all now" or per server.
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
architectures the digest of the index is compared, which is the one Docker records. The state is "Newer image",
"Current" or "Unknown" with the reason. **Pull and up** of the project installs a newer image.

**A newer version.** Where a tag is a version (`v4.20.3`, `2.7.1`, `18`, `8-alpine`, `v6.2.0-arm`), the tags of the
registry are searched for newer ones of the same kind: the same prefix, the same suffix and as many numbers. They
are shown as information, "v4.21.0 available". The plugin never edits a compose file: to move to another version,
change the tag in the compose file on the server, then use "Pull and up".

- For `18`, newer versions are `19` and above; `18.1` is not listed, because `18` moves there by itself and the
  comparison of digests finds that.
- Tags such as `latest`, `stable` or `main` are no versions; for them only the digest is compared.
- An image that was built on the server, or loaded from a file, is a **local image**: no registry knows it. Its
  labels and the date it was built are shown instead. Whether Docker recorded a digest for an image does not tell:
  with the containerd image store an image built on the server has one, too. So an image counts as local when
  Docker recorded none, or when the registry and the server's own question both say nobody has it. A private image
  on a server that is not signed in to its registry looks the same and is shown as local as well.
- A container that names its image by digest is **pinned**.

What the registries said is stored with its time. The hourly listing asks them again when their answer is older
than a day; "Check" and "Check all now" always ask. A registry that fails leaves the state "Unknown" and says why;
it never breaks the page. A registry that limits requests (HTTP 429) is left alone until the time it names, or for
an hour, also by later checks, and what was known about its images before stays, marked with its time.

## Control

- **Restart**, **Stop**, **Start** for a container.
- **Restart all** for a compose project (`docker compose restart`).
- **Pull and up** for a compose project: `docker compose pull`, then `docker compose up -d`, with the directory and
  the files the project was started from, as compose records them in the labels of its containers. Containers whose
  image or settings changed are recreated. If the pull fails, nothing is brought up.
- **Update all projects** runs "Pull and up" for every project that has a newer image waiting. Each project has a
  switch, "Included" or "Manual only"; a project that is manual only is left alone by it.
- **Logs** shows the last lines a container wrote (200 by default, 2000 at most), read from the server at that
  moment, with a refresh. Nothing of it is stored in Vito.

Restart, stop and both project actions ask before they run. Actions run in Vito's queue; the page refreshes until
they are done and shows the end of what the server said. They are written to the server's logs in Vito. After an
action the server is listed again; a container that ran before and does not run afterwards makes it a failed action.

The plugin never removes anything. It has no command that deletes a container, an image, a volume or a network, and
runs no `down`, no `prune` and no `up --remove-orphans`.

## Requirements

- VitoDeploy 4.x
- Docker on the server. The SSH user of the server is tried first; where that user may not talk to Docker,
  `sudo -n docker` is used, which needs sudo without a password, as Vito's own user has it.
- For "Pull and up": the compose plugin (`docker compose`), and compose files that still are where the project was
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

The question for updates, once a day and on "Check", only for images whose registry refused Vito or is not public:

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
docker compose -p <project> --project-directory <dir> -f <file> … up -d
docker compose -p <project> --project-directory <dir> -f <file> … ps -a
docker logs --timestamps --tail <lines> <container>
```

Only the names of containers and projects that the last listing of that server returned are ever put into a
command, and only if they are names Docker itself allows (letters, digits, `_`, `.`, `-`). Paths come from the
labels compose wrote and are quoted.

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
| `POST` | `/projects/{name}/{restart\|update}` | Restart the project, or pull and bring it up. Answers `202` |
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

Vito's interface is a compiled application and offers plugins no place in its navigation. The plugin therefore adds
a small script ([`resources/assets/navigation.js`](resources/assets/navigation.js)) to the pages Vito sends. The
script puts one entry after "Sites" in the main navigation and one after "Services" in the menu of a server, and
shows the overview in a frame in place of the page's content.

This depends on Vito's markup, which is not a public interface. If a Vito update changes it, the entries are missing
until the plugin follows; Vito itself is not affected, and the overview stays reachable at `/docker-overview` and
from the Features of every server. Set `vito_navigation` to `false` to leave Vito's pages untouched.

## Who can see what

The overview shows the servers of all projects the signed-in user is a member of, with any role: listing containers
and reading their logs only reads, as Vito's own server logs do. Servers of other projects are neither shown nor can
they be checked. Restart, stop, start, "Pull and up" and the switch for bulk updates take the role owner or admin in
the project of the server.

## Limitations

- "Pull and up" runs compose with the files as they are on the server. If someone changed them since the project was
  started, those changes are applied too. Nothing is rolled back when the new image does not start.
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
bin/ci                  # against Vito 4.3.0
VITO_REF=4.x bin/ci     # against the moving release branch
```

The tests need no Docker: the scripts of the plugin are run against stand-ins for `docker` and `sudo`, and the
listing they read was captured from a real host.

Version 0.1.0 was also run by hand against a real server (Docker 29.10, Compose 5.8, Ubuntu 26.04, arm64), as a
user with sudo and as a user in the `docker` group, and against Docker Hub and ghcr.io: the listing, every state
of the update check, restart, stop and start, restart of a project, "Pull and up" and the logs. Not run against a
real server yet: the actions through Vito's own queue worker and from the browser, and older Docker versions.

## License

[GNU Affero General Public License v3.0](LICENSE), the license of VitoDeploy itself.
