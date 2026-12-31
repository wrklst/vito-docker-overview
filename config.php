<?php

return [
    // How often the containers of all servers are listed. At least every 5 minutes; from 60 on, whole hours are used.
    'check_interval_minutes' => 60,

    // How old the answer of the registries may get before the scheduled check asks them again. "Check now" always asks.
    'update_check_interval_hours' => 24,

    // Whether an update also moves a project to a newer version its compose files pin: "nginx:1.27.0" becomes
    // "nginx:1.27.5" there. Databases only move within their major version. Set to false to only pull newer images of
    // the versions as they are written.
    'move_versions' => true,

    // How many seconds a project gets after an update to be up, with every health check healthy, before the
    // update is rolled back: its previous images, databases and mounted directories return.
    'update_wait_seconds' => 600,

    // A listing that is older than this many hours is shown as out of date in the overview.
    'stale_after_hours' => 6,

    // Whether a message goes to the notification channels of the project when a check finds a newer image for a
    // tag that was current before. The first check of a server never notifies.
    'notify_on_new_updates' => true,

    // Whether the overview gets entries in Vito's navigation and opens inside Vito's layout. From Vito 4.4 on the
    // entries are Vito's own; a small script added to its pages shows the number and the frame (up to 4.3 it adds
    // the entries, too). Set to false for neither; the overview stays reachable at /docker-overview and from the
    // Features of every server.
    'vito_navigation' => true,

    // Whether Vito itself asks public registries: for the list of tags, and for the digest of a tag where the
    // server cannot tell it. Registries on localhost, on an IP address or on a name without a dot are never asked.
    'registry_lookups' => true,

    // Seconds a registry gets for one answer.
    'registry_timeout' => 10,

    // How many lines of a container's log are shown by default, and at most.
    'log_lines' => 200,
    'log_lines_max' => 2000,

    // Whether uninstalling the plugin also drops its tables.
    'drop_tables_on_uninstall' => false,
];
