# ns8-porthos

Host Distfeed and Rocky Linux repository mirrors on Porthos

This module provides a simple web stack to serve DNF repositories and NS8
application Distfeed, based on Nginx + PHP-FPM.

## Install

Instantiate the module with:

    add-module ghcr.io/nethserver/porthos:latest 1

The output of the command will return the instance name.
Output example:

    {"module_id": "porthos1", "image_name": "porthos", "image_url": "ghcr.io/nethserver/porthos:latest"}

For optimal performance, mount a filesystem with data deduplication or a
LVM-VDO device. For example:

    dnf install lvm2 vdo vdo-support
    vgcreate porthos /dev/disk/by-id/scsi-porthos-volume
    lvcreate --type vdo --name webroot --extents '100%FREE' porthos
    mkfs.xfs -K /dev/porthos/webroot
    mkdir -vp /srv/porthos/webroot
    mount /dev/porthos/webroot /srv/porthos/webroot
    chown -c porthos1:porthos1 /srv/porthos/webroot

Create the `webroot` volume bounded to the device mount point:

    runagent -m porthos1 podman volume create --opt=device=/srv/porthos/webroot/ --opt=type=bind webroot

Then proceed with the first module configuration: see how to run
`configure-module` in the next section.

## Configure

See the current module setup:

    api-cli run module/porthos2/get-configuration

Output

```json
{
    "source": "rsync://ftp.fau.de/rockylinux/",
    "check_sources": [
        "rsync://ftp.halifax.rwth-aachen.de/rockylinux/",
        "rsync://mirror.netzwerge.de/rocky-linux/"
    ],
    "retention": 45,
    "server_name": "rl1.dp.nethserver.net"
}
```

Change one or more attributes with a command like this:

    api-cli run module/porthos2/configure-module --data '{"retention":30}'

To publish the repository, a HTTP host name route must be configured from
the cluster-admin Settings page.

When the `configure-module` action is executed for the first time, service
and timer units are enabled and started.

Timers are:

- `take-snapshot.timer` is a weekly job that update Rocky Linux repository
  mirror contents and makes a copy of repodata.json and other metadata
  from NS8 repositories.

- `sync-head.timer` is a frequent job that 4 times per hour, from Monday to
  Friday and during working hours, makes a copy of repodata.json and other
  metadata from NS8 repositories.

Services are:

- `fpm.service`
- `nginx.service`

## Environment variables

- `PORTHOS_RETENTION`, number of snapshots preserved under `/srv/porthos/webroot`
- `PORTHOS_SOURCE`, base `rsync://` URL of the Rocky Linux tree on an
  official mirror, the directory holding `9/`, for example
  `rsync://ftp.fau.de/rockylinux/`. Snapshots copy it
- `PORTHOS_CHECK_SOURCES`, comma-separated base `rsync://` URLs of the
  Rocky Linux tree on other official mirrors, used to check the copy
  (see `take-snapshot`). If empty (default), the check is disabled
- `PORTHOS_RETRY_MAX_ATTEMPTS` (default `3`) and `PORTHOS_RETRY_DELAY`
  (seconds, default `1800`), attempts of the mirror sync of `take-snapshot`
- `PORTHOS_REPORT_SNAPSHOTS` (default `5`), maximum number of snapshot
  columns of the version report
- `PORTHOS_SERVER_NAME`, name of virtual HTTP server; by default the node FQDN is set

## Containers

### fpm (PHP-FPM)

PHP scripts are installed under the `script/` directory. It is mounted in the
`fpm` container for execution. Changes to the contents of the `script/`
directory are immediately applied.

The scripts only read files and reply to Nginx through a Unix socket, so
the container has no network access, and mounts the `script/` directory
and the `webroot` volume read-only. PHP can access only files under
`/srv/porthos/`, and cannot run commands.

Local configuration overrides are read from two directories under
`state/fpm/`. They are created empty when the `fpm` service starts, and
are mounted in the container:

- `state/fpm/fpm.d/*.conf` → `/etc/php/8.4/fpm/fpm.d/`, PHP-FPM settings.
  Files are included at the end of the image `fpm.conf`, so they override
  its values. Use it to tune the `porthos` pool size or enable the slow
  request log. For example, `state/fpm/fpm.d/pool.conf`:

      [porthos]
      slowlog = /dev/stderr
      pm.max_children = 50
      pm.start_servers = 5
      pm.min_spare_servers = 5
      pm.max_spare_servers = 35

- `state/fpm/local.d/*.ini` → `/etc/php/8.4/fpm/local.d/`, PHP settings
  (`php.ini` syntax). Files are read after the image ones, including
  the module security settings in `99-porthos.ini`. For example,
  `state/fpm/local.d/local.ini`:

      expose_php = Off

Restart the service to apply changes:

    runagent -m porthos1 systemctl --user restart fpm

If `fpm.d/` is empty, PHP-FPM logs a harmless "Nothing matches the include
pattern" warning at startup.

As a last resort, the whole FPM configuration file can be replaced. Create
a `state/fpm.conf` file, then append to the `state/environment` file a
line like this:

    PORTHOS_FPM_PODMAN_ARGS=--volume=./fpm.conf:/srv/porthos/etc/fpm.conf:z

A replaced `fpm.conf` hides future changes of the image file, and the
`fpm.d/` directory is ignored unless the file includes it. Prefer the
override directories.

### nginx

The Nginx configuration is expanded from the template
`templates/nginx.conf` at `nginx` container startup. A limited set of
environment variables is substituted. Refer to Systemd `nginx.service`
unit definition for the template implementation.

## Tuning

Increase kernel network throughput. Sysctl settings:

```
net.ipv4.tcp_mem = 42456 169824 679296
net.core.wmem_max = 16482304
net.core.rmem_max = 16482304
net.ipv4.tcp_rmem = 4096 16384 16482304
```

## Content views

Content views are designed for two different purposes. On one hand, a
subscribed cluster wants to see the latest app updates from the Software
Center page, which needs the Distfeed content. On the other hand the
nightly cluster update procedure wants to install managed updates
automatically for both the base Rocky Linux OS and NS8 applications.

Web clients can send an optional `view` querystring parameter, with value
`latest` or `managed`. Any other value is considered like `latest`, but
this behavior may change in the future.

Header codes:

- `A` Authenticated
- `U` Anonymous
- `M` Managed repo view
- `L` Latest repo view
- `X` querystring `view` parameter not present

Request types:

- `df` request for Distfeed (like `repodata.json`)
- `rl` request for rockylinux mirror content

Response types:

- `L` content from the latest snapshot
- `S` content from a managed (past) snapshot
- `H` content from Distfeed head (updated multiple times per day from
  Distfeed upstream)

The following table summarizes the response for every headers/request
combination.

| headers/request | df | rl |
|-----------------|----|----|
| AX              | S  | S  |
| AM              | S  | S  |
| AL              | H  | L  |
| UM              | H  | L  |
| UL              | H  | L  |
| UX              | L  | L  |

## Content schedule

NS8 clients run automatic updates from Tuesday to Friday, at some random
time between 00:00 and 06:00 (client local time). Clients are assigned to
a content tier. Tiers have different, increasing size. The smaller one
receive updates before the larger one:

- Tier 1, 10%. Age 3 days
- Tier 2, 20%. Age 4 days
- Tier 3, 70%. Age 5 days

The tier Age defines how old a snapshot must be before being served by the
`managed` view.

The tier of a client depends on the user name it authenticates with, and
changes every week, on Mondays at 00:00 UTC: that is outside the client
update window in any time zone. A hash of the user name selects a slot in
a ring of 100 slots: slots 0-9 are tier 1, 10-29 tier 2, 30-99 tier 3.
Every week the slot moves forward by 10. Tier sizes do not change, and
every client goes through the tiers in a cycle of 10 weeks: 1 week in
tier 1, then 2 weeks in tier 2, then 7 weeks in tier 3. So clients take
turns in receiving updates first.

Responses served from a snapshot carry the client tier number in the
`X-Porthos-Tier` HTTP header. For example:

    curl -s -u <system_id>:<secret> -o /dev/null -D - \
        'https://<server_name>/distfeed/repodata.json?view=managed' | grep -i x-porthos-tier

The following table helps to understand the day of the week a snapshot is
served (values), starting from the day of the week a snapshot was created
(first column) and the client tier (first row). The table assumes a
snapshot is not created during the night (from 12 to 6 AM).

| -   | tier 1 | tier 2 | tier 3 |
|:---:|--------|--------|--------|
| FRI | Tue*   | Wed*   | Thu*   |
| SAT | Wed*   | Thu*   | Fri*   |
| SUN | Thu    | Fri    | Tue*   |
| MON | Fri    | Tue*   | Tue*   |
| TUE | Tue*   | Tue*   | Tue*   |
| WED | Tue*   | Tue*   | Tue*   |
| THU | Tue*   | Tue*   | Wed*   |

The asterisk in a value indicates a day of the next week. The
`snapshot.timer` runs on Fridays at 21:00 UTC.

The table shows that taking a snapshot on Tuesdays and Wednesdays
flattenize the day of update for every tier, which may be undesired.

### Static tier assignment

A client can be assigned to a fixed tier, regardless of the weekly
rotation, for example a test system that must always receive updates
first. Write its user name and tier number (1 to 3) on a line of the
`tiers/static.conf` file, in the module state directory:

    runagent -m porthos1 sh -c 'mkdir -p tiers && cat >>tiers/static.conf' <<'EOF'
    # Test systems receive updates first
    test-system-01 1
    test-system-02 1
    EOF

The file is read at every request: changes apply immediately, without
restarting any service. Empty lines and lines starting with `#` are
ignored. Invalid lines are silently ignored too: after a change, check
the file with

    runagent -m porthos1 awk '!/^[[:space:]]*(#|$)/ && !(NF == 2 && $2 ~ /^[123]$/) { print FILENAME ":" FNR ": invalid line: " $0 }' tiers/static.conf

The file must be readable by everyone (mode `644`).


## Commands

The Distfeed head is synchoronized by the `sync-head` command. It fetches
Distfeed from its upstream on GitHub. A new snapshot of Rocky Linux and
Distfeed is created with `take-snapshot`. The two commands are described in
the next sections.

The two commands are executed periodically by two Systemd timer units:
`snapshot.timer` and `sync-head.timer`. They can be run manually at any
time too, but refer to the Content policy and Content schedule sections to
understand the implications.

### `take-snapshot`

To create a snapshot manually, start the Systemd service. The command
returns immediately: follow the progress in the service log.

    runagent -m porthos1 systemctl --user start snapshot
    journalctl -f -t snapshot

Each snapshot contains a copy of NS8 Distfeed data fetched from GitHub and
an exact copy of Rocky Linux BaseOS and AppStream DNF repositories. To
save disk space and performance, it is recommended to store the snapshots
on a filesystem or block device that provides data deduplication.

The Rocky Linux repositories are fetched from `PORTHOS_SOURCE`, then
compared with the mirrors in `PORTHOS_CHECK_SOURCES`, with an rsync dry
run that ignores directory times. The copy is accepted if one of them has
the same files, sizes and modification times. It ensures the snapshot is
not taken from a mirror that is outdated, or caught in the middle of its
own sync. A check mirror that cannot be read does not match. The
`.~tmp~` staging directories of mirrors are always excluded.

If no check mirror matches, or the fetch fails, the fetch and the check
are retried up to `PORTHOS_RETRY_MAX_ATTEMPTS` times, waiting
`PORTHOS_RETRY_DELAY` seconds in between: mirrors are in sync again
after a while. If all attempts fail, no snapshot is created and the
`snapshot.service` unit is failed.

### `sync-head`

To synchronize the copy of NS8 repodata with its GitHub upstream manually
run:

    runagent -m porthos1 sync-head

As alternative start the equivalent Systemd service:

    runagent -m porthos1 systemctl --user start sync-head

### `edit-repodata`

To withdraw a module release from the latest snapshot, for example
NethVoice 1.7.10, run:

    runagent -m porthos1 edit-repodata remove nethvoice 1.7.10

Multiple versions can be listed after the module name. To print the
versions of a module available in the snapshot run:

    runagent -m porthos1 edit-repodata list nethvoice

Versions found only in the Distfeed head (see `sync-head`) are listed at
the end, like `# 1.8.0 in head only`. To copy one of them into the
snapshot, for example to publish an urgent fix before the next snapshot
is taken, run:

    runagent -m porthos1 edit-repodata pick nethvoice 1.8.0

The picked version gets the same position it has in the head. The module
must already be in the snapshot.

If the latest snapshot is already served to some client tiers by the
`managed` view, the command fails without changes: those tiers would
get the picked version at their next automatic update, skipping the
gradual rollout described in the Content schedule section. To pick into
it anyway, select the snapshot explicitly with `-s`.

After a pick, the command prints the client tiers that already receive
the snapshot, and when the remaining tiers start receiving it. A
snapshot older than 5 days, or the only snapshot available, reaches
every tier at once.

Use `-s SNAPSHOT` with `list`, `remove` and `pick` to work on a snapshot
other than the latest one. With `remove` and `pick` the option can be
repeated to change more snapshots at once: if any of them cannot be
changed, none is. To print the snapshot names, oldest first, run:

    runagent -m porthos1 edit-repodata list-snapshots

Snapshots already modified are marked as `edited`. Run `edit-repodata
help` for a summary of the command usage.

The first time a snapshot's `repodata.json` is modified, the original file
is kept as `repodata.json.orig` in the same directory. To review the
changes, print the differences between the two files, pretty-printed
with `jq`:

    runagent -m porthos1 edit-repodata diff

To undo all the changes and bring back the original file run:

    runagent -m porthos1 edit-repodata restore

The next `take-snapshot` run fetches a new copy of Distfeed, so a
removed release appears again unless it is withdrawn upstream too.

### Inspect the services status

Print the status of relevant Systemd units:

    runagent -m porthos1 systemctl --user status fpm.service nginx.service snapshot.timer sync-head.timer

## Version report

The `https://<server_name>/versions.html` page shows the estimated
delivery dates of each app version, in a table. The columns are:

- **Latest stable**, the highest stable version available from the
  Software Center for new installations and manual updates: the one of
  the Distfeed head, or of the newest snapshot that has the app. A
  `new` badge marks a version that is in the Distfeed head only, not
  yet in any shown snapshot. The highest testing version of the head,
  if higher than the stable one, follows it with a `testing` badge:
  testing versions are hidden until the "Show testing versions" switch
  is turned on.
- **Automatic updates**, one column for each snapshot that the
  automated update procedure delivers to some client tiers, newest
  first, with its delivery period, applied overnight. The oldest column
  shows only the last delivery day, like "Until 8 Dec". At most 5
  snapshots are shown: set `PORTHOS_REPORT_SNAPSHOTS` to change it.

Each version is linked to its GitHub release page. In the automatic
updates columns, a stable version is shown only where it first
appears, from the oldest column to the newest; otherwise the column
shows `-`.

The page is styled like the NS8 UI, with the colors of the Carbon
Design System, in light and dark mode. The table header stays visible
while scrolling. The NS8 logo and favicon, `templates/report-logo.png`
and `templates/report-favicon.ico`, are embedded in the page: it loads
no other resource.

The delivery period of a snapshot is estimated with the rules of the
Content schedule section, assuming no new snapshot is taken: it goes
from the first update day (Tuesday to Friday) when a tier takes the
snapshot, to the first day the last tier takes it. A tier skips a
snapshot if a newer one is old enough for it on that day: a snapshot
skipped by all tiers is not shown. Clients far from the UTC time zone
may receive a snapshot one day before or after the estimated day.

Snapshot names are not shown.

The page is written by the `write-report` command, that `sync-head`
runs after refreshing the Distfeed head, and `take-snapshot` runs after
creating a snapshot. To write it again, run:

    runagent -m porthos1 bash -c 'cd "$(podman volume inspect webroot | jq -r ".[] | if .Options.type == \"bind\" and (.Options.device? != null) then .Options.device else .Mountpoint end")" && write-report'

Changes made by `edit-repodata` appear at the next `sync-head` run.

## Metrics and alerts

The module publishes its metrics and alert rules for the `metrics`
module, which evaluates them and sends the alerts.

The `export-metrics` command prints the module metrics. The node runs
it every 5 minutes:

- `porthos_snapshot_failed`, 1 if the last run of `snapshot.service`
  failed, otherwise 0.
- `porthos_snapshot_last_timestamp_seconds`, creation time of the
  latest snapshot, read from its name. Missing if there is no snapshot,
  or if the `fpm` container is not running.

The alert rules are stored in the Redis key
`module/porthos1/metrics_alert_rules` by `configure-module`, and again
when a configured module is updated:

- `PorthosSnapshotFailed` (critical), `snapshot.service` is failed:
  no new snapshot was created. It fires after 1 hour, and it is
  resolved when the service runs again successfully, or its failed
  state is reset with:

      runagent -m porthos1 systemctl --user reset-failed snapshot.service

- `PorthosSnapshotTooOld`, the latest snapshot is old, so clients do not
  receive new updates. Its severity grows with the snapshot age: `info`
  after 1 week, `warning` after 2 weeks, `critical` after 3 weeks. It
  fires after 3 hours, to leave time to the weekly snapshot run and its
  retries. The
  metrics module logs a warning for the `info` severity, as it
  recommends only `warning` and `critical`: the rule works anyway.


## Testing

The tests run in a QEMU virtual machine on the GitHub runner, through the
shared [test-module-qemu.yml](https://github.com/NethServer/ns8-github-actions/blob/v1/docs/test-module-qemu.md)
workflow. To run them against your own node, use the shared
`test-module.sh` script:

    curl -fsSLO https://raw.githubusercontent.com/NethServer/ns8-github-actions/v1/scripts/test-module.sh
    chmod +x test-module.sh
    ./test-module.sh <NODE_ADDR> ghcr.io/nethserver/porthos:bug-7537

Additional arguments are forwarded to the `robot` command (see [Robot
Framework](https://robotframework.org/)).

For instance, to speed up testing on a local machine:

1. Skip the instance removal

       ./test-module.sh 10.5.4.1 ghcr.io/nethserver/porthos:bug-7537 --exclude remove

2. Continue to use the Porthos instance, skipping the installation steps.
   The `--variable` option is required to find the existing Porthos
   instance.

       ./test-module.sh 10.5.4.1 ghcr.io/nethserver/porthos:bug-7537 --exclude createORremove --variable MID:porthos1
