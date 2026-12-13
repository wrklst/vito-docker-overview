# Changelog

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
