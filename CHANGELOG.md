# Changelog

## 0.4.1

- Vito 4.4: the entries "Docker" in the main navigation and in the menu of a server are Vito's own navigation
  entries; the plugin no longer builds them from Vito's markup. They keep the Docker icon and the number and still
  open the overview inside Vito's layout. Up to Vito 4.3 nothing changes.
- Tested against Vito 4.3.0, 4.4.0 and the 4.x branch.

## 0.4.0

- **The page was redone.** One card per compose project, one line per service: name, version, state, and buttons for
  log, restart, stop or start. "Update" is on the card when there is something to update, and the service says to which
  version.
- Gone from the page, because it looked like work where there is none: figures, filters, paths, ports, CPU and memory,
  digests, labels such as "Pinned", "Local image", "Unknown" or "19 by hand", and the output of actions that went
  well. The API still has the data.
- A container that only ran to its end right after it started (a migration, an entry of the compose file that others
  inherit from) is no service and is not listed any more.
- A failed action is shown as one line with the details behind it, and only as long as it matters.
- The number in Vito's navigation only counts projects that can be updated from here and were not left out.

## 0.3.1

- Fixed: restarting or starting a container that only runs to its end, such as a compose service that holds nothing but
  what others share, was shown as failed and sent a notification, although it ended without an error. It now counts as
  done and says so. A container that is meant to keep running, or that ends with an error, still counts as failed.

## 0.3.0

- **"Update all" updates everything that has something newer**, also versions that are pinned in a compose file:
  `nginx:1.27.0` becomes `nginx:1.27.5` there, or in the `.env` variable that holds the version. Nothing has to be
  edited by hand any more. The question before it lists the new versions.
- Every project is still saved first (databases, mounted directories, compose files), then migrated
  (`.vito/migrate`, where a project has one; most applications migrate themselves when they start), started and checked.
  One that does not come up again goes back to the old version with its data.
- Databases only move within their major version. The next one needs a dump and a restore and is marked "by hand".
- `move_versions` in `config.php` switches this off.
- Fixed: on a fast server the check whether compose can leave out local images, and whether a mounted directory has to
  be restored in a roll back, could come out wrong by chance.
- The API lists the versions an update moves to (`version_moves`).

## 0.2.4

- **Where to update is easier to find.** The button of a project that has a newer image waiting reads "Update"
  instead of "Pull and up", and the row of the container with the newer image has an "Update" button of its own
  next to "Restart". It updates the project the container belongs to, as before: a compose project is updated as a
  whole. A project without a newer image keeps "Pull and up".
- The badge "x.y available" says what to do about it: change the tag in the compose file, whose path it names,
  then pull and up. That stays a decision of yours.

## 0.2.3

- A container that ran to its end without an error and is not set to restart is shown as "Finished" instead of
  "Stopped": a one-off of its project, such as a migration or a service that only exists for the others to inherit
  from (the `base` service of some compose files). It looked like a part of the application that was down.

## 0.2.2

Hardening after a review of the plugin's security.

- Backups of an update are only written into, and old ones only removed from, a `.vito/backups` that is a real
  directory of root. A project directory can belong to the user of a site; a link put in the place of `.vito` would
  have had root write and delete elsewhere. Such an update now ends before anything changes. A mounted directory
  that has become a link is not written to when data is restored.
- The log of a container can only be read by those who may manage the server, in the page and in the API. Until now
  every member of the project could.
- Vito no longer asks a registry whose public name resolves to a private, loopback, link-local or reserved address.
- README: a section on security.

## 0.2.1

- Actions on one server run one after the other, in the order they were asked for, whatever the number of queue
  workers. Two updates at the same time on one server made the second fail where a project brings a routine of its
  own that expects to be alone, and would have pulled, stopped and backed up at the same moment otherwise. An
  action that waits is shown as "Waiting for its turn…". Servers do not wait for each other.
- A running update is no longer taken for lost after twenty minutes; it may take up to an hour.

## 0.2.0

- **Pull and up follows an update routine** instead of pulling and bringing up at once: the new images are pulled
  while the project runs; then the application is stopped, its PostgreSQL, MySQL and MariaDB databases are dumped
  and the dumps checked, mounted directories of the project and its compose files are copied; then the project is
  brought up and has to be running and healthy. If it is not, the previous images, the databases and the copied
  directories are put back and the project is started as it was.
- A project can bring `.vito/migrate` (run between backup and start), `.vito/check` (has to succeed after the start)
  or a whole routine of its own, `.vito/update`. They are run as root and only when they belong to root.
- After a verified update the images the project ran on before are removed, and the newest five backups stay. That
  is the only thing the plugin ever removes.
- `update_wait_seconds` sets how long a project gets to become healthy. An update may now run for up to an hour.

## 0.1.0

The first version.

- One page lists the Docker containers of all servers, by server and compose project, with image, version, state and
  health, uptime, CPU and memory, published ports, restart policy and restart count; containers outside compose are
  a group of their own. Each server shows its Docker and Compose versions and what Docker uses of the disk.
- An entry **Docker** in Vito's main navigation, with the number of projects that have a newer image waiting, and an
  entry **Docker** in the menu of every server. Both open the overview inside Vito's layout.
- Updates: whether the registry has a newer image for the tag a container names (by digest, nothing is pulled),
  and whether newer version tags of the same kind exist ("4.21.0 available"). Vito asks public registries itself;
  the server is asked for private images. Images no registry knows are shown as local images. Whatever a registry
  does not answer is "unknown", with the reason, and a registry that limits requests is left alone for a while.
- Control: restart, stop and start a container; restart a compose project, or pull its images and bring it up again;
  **Update all projects** for every project with a newer image, with projects that can be left out of it. Actions
  run in the queue, are written to the server's logs, and the page shows their progress and the end of their output.
- The last lines of a container's log, read from the server on request.
- Servers are listed every hour; the registries are asked at most once a day and whenever "Check" is used.
- An API below `/api/projects/{project}/servers/{server}/docker` for the listing, the checks, the actions and the logs.
- Nothing is ever removed: no command deletes a container, an image or a volume.
