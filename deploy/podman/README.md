# Tabularr under rootless Podman

Running the container as your own user, with no root and no daemon anywhere, managed by
systemd through a [quadlet](tabularr.container).

The image is the same one the Docker instructions use. It defaults to uid 1000, bundles tini
as PID 1, and listens on a port above 1024, so rootless operation needs nothing changed in
it. Everything specific to rootless is host-side, and it is all here.

`PUID` and `PGID` belong to the Docker shape and do nothing here. `UserNS=keep-id` already
runs the container as the invoking user, so there is no privilege to remap with and nothing
to remap. What that user owns on the host is owned by the same uid inside. Setting them is
harmless, and one that does not match the uid the container was given is logged as ignored.
The answer under rootless podman is the namespace rather than the variables.

[docs/PACKAGING.md](../../docs/PACKAGING.md) describes every install shape. Podman 4.4 or
newer is required, and current Fedora and EL9 both qualify. EL8 does not, although it ships
Podman 4.9.4, and takes the `.rpm` instead:

- No repository packages passt for EL8, including BaseOS, AppStream, and EPEL.
- EL8 boots with cgroup v1, where the quadlet's `--cgroups=split` fails with
  `mkdir /sys/fs/cgroup/memory/…/runtime: permission denied`.
- With cgroup v2 turned on at boot, runc still fails on `pids.max: no such file or directory`,
  because EL8's systemd delegates no cgroup controllers to a user.

Measured on 2026-11-13 on Rocky Linux 8.10.

## Install

Follow [the Podman guide](https://tabularr.com/guides/getting-started/install-with-rootless-podman)
on tabularr.com. This file records why the quadlet is set as it is.

A build of your own goes into the quadlet's `Image=` line as `tabularr:dev`, after
`podman load -i tabularr-<version>-<arch>-image.tar`.

## The six things that go wrong

### 1. The first start takes about a minute, and the default timeout is shorter

The first `podman run` of a freshly loaded image pays a one-time cost while podman
materializes it into the overlay store, and this image is 1.22 GB. Two separate first runs
on a Fedora guest measured 58 s and 71 s, against 0.5 s for every run after. Fedora's
`DefaultTimeoutStartSec` is 45 s.

The quadlet therefore sets `TimeoutStartSec=300` explicitly. Without it the last step of the
install prints this:

```
Job for tabularr.service failed because a timeout was exceeded.
```

Ten seconds later the service is running perfectly well, because `Restart=on-failure`
retried after the materialization had finished. A red error over a working service is the
confusing case. The broken one is a slow disk, where repeated retries trip systemd's start
rate limit and the unit stops for good.

This is not the app being slow to boot. After a reboot the same unit goes active about 6
seconds after boot, because the materialization persists on disk.

### 2. Without linger, it stops when you log out and never starts at boot

A user's systemd manager is started at login and torn down at logout unless linger is
enabled. With linger on, the manager, and therefore this service, runs from boot whether or
not anyone is logged in.

This is the most common way a rootless service looks correctly installed and is not running.
`systemctl --user is-enabled` says `enabled`, and nothing anywhere mentions the session.
Turning it on takes `sudo` over SSH, because polkit grants self-linger to an active seat session
and an SSH session is not one. Check it directly:

```sh
loginctl show-user "$USER" --property=Linger      # must be Linger=yes
```

`deploy/linux/verify-install.sh --shape podman` asserts this as its own row.

### 3. Without `UserNS=keep-id`, your media appears root-owned inside the container

This is the rootless trap, and the symptom points nowhere near the cause.

In a rootless container the default mapping puts the host uid at container uid 0, and every
other container uid is drawn from the subuid range. The image runs the app as uid 1000,
which therefore maps to a host uid such as 100999. Files on the media disk owned by the
invoking user are then owned by a stranger as far as the app is concerned. It can read them
where the mode permits, it cannot write them, and the failure surfaces inside a rename, a
subtitle write, or a conversion rather than as anything mentioning namespaces.

The quadlet pins the mapping:

```ini
UserNS=keep-id:uid=1000,gid=1000
```

`keep-id` maps the host user to a container uid, and the explicit `uid=1000,gid=1000` makes
it land on the account the image uses. Plain `keep-id` maps the host user to the same uid
inside the container, which is correct only on a host where that uid is 1000.

Running by hand, the health options go on the command line too, because the published image is an
OCI image, whose health check Podman does not read, so a container started without them never
shows as `healthy` in `podman ps`. They are the quadlet's `HealthCmd=` and the four lines after it:

```sh
podman run --userns=keep-id:uid=1000,gid=1000 \
  --health-cmd '/usr/local/bin/frankenphp php-cli /app/deploy/docker/healthcheck.php' \
  --health-interval 30s --health-timeout 90s --health-start-period 1s --health-retries 1 …
```

### 4. On SELinux hosts, `:Z` on a media mount is the wrong reflex

The usual advice for a permission-denied bind mount under SELinux is to append `:z` or `:Z`.
A library is not where to start with it:

| Option | What it does | Cost |
|---|---|---|
| `:Z` | Relabels every file with a **private** label | Other services — Plex, Jellyfin, Samba — lose access to your library |
| `:z` | Relabels every file with a **shared** label | Fine for a dedicated tree; still rewrites every file's label, which on multiple terabytes is slow enough to look like a hang |
| `SecurityLabelDisable=true` | Exempts **this container** from SELinux confinement | Touches no file at all; the rest of the system stays enforcing |

The quadlet ships the third, which is the right default for a large tree shared with other
software. A media directory used only by this app takes `:z` instead, which is the stricter
choice and costs one slow first mount.

Either way, leave SELinux itself enforcing. Nothing here needs it turned off system-wide,
and this configuration is verified on a Fedora guest with enforcing mode on.

### 5. The quadlet pins pasta, and Podman 4 needs a different pasta line

The network line depends on the Podman version, and on Podman 4 the shipped one stops the
unit from starting:

| Podman | Network line | A program on the host, such as Sonarr |
|---|---|---|
| 5 | `Network=pasta:--host-lo-to-ns-lo,-4`, as shipped | `host.containers.internal` |
| 4 | `Network=pasta:--map-gw,-4` | The default gateway, from `ip route` |

Ubuntu 24.04's passt, `0.0~git20240220`, refuses `--host-lo-to-ns-lo`. The unit then restarts
every 10 s, and `journalctl --user -u tabularr` reads
`pasta: unrecognized option '--host-lo-to-ns-lo'`. Debian 13's passt, `0.0~git20250503`,
accepts the option although its `--help` does not list it.

Pasta hands the app each client's own address. Podman 5 uses it by default. Podman 4 defaults
to slirp4netns, whose `rootlessport` reaches the container from `10.0.2.100` for every
client. The app counts that address as local, so without a pasta line Network access would
refuse nobody. It knows the address as Podman's relay, so `Disabled for Local Addresses`
still asks it for the password, and Settings → Status warns while no password is set.

Pasta comes from the `passt` package, which Ubuntu 24.04 installs with podman. A host
without it fails to start the unit, and `journalctl --user -u tabularr` says pasta was
not found. Install `passt` rather than removing the line.

`--host-lo-to-ns-lo` matters only on a host whose only address is public. Without it, Podman
5's pasta forwards a connection that reached the host's own loopback with a copy of the
host's public address as its source, as `man pasta` documents, and the app does not count
that as local. On a LAN host the forwarded address is already private, so this changes
nothing there. Docker already counts a visitor on the host as local, through the bridge
gateway's private address, so this is parity with Docker rather than a wider default, and a
reverse proxy on the host is covered by `security_trusted_proxies` either way. Podman 4.9's
passt hands the app `127.0.0.1` for that visit with no option, so its line needs none.

`--map-gw` on Podman 4 makes the default gateway reach the host. Without it,
`host.containers.internal` names the container's own address and a connection to the host
is refused. On Podman 5 `host.containers.internal` is `169.254.1.2`, which pasta maps to the
host, and it reaches a program listening on every address. A program listening only on
`127.0.0.1` answers neither there nor at the gateway, unless the line is
`Network=pasta:--host-lo-to-ns-lo,--map-gw,-4`, and then it answers at the gateway.

Measured on 2026-11-13 on lab guests, each with the shipped quadlet and only its network
line changed, with a public visitor arriving from `203.0.113.50` through a route on the LAN:

| Host and line | Host loopback seen as | Public visitor | Host program at `host.containers.internal` | At the gateway |
|---|---|---|---|---|
| Ubuntu 24.04, Podman 4.9.3, `pasta:--host-lo-to-ns-lo` | The unit does not start | | | |
| Ubuntu 24.04, `pasta` | `127.0.0.1` | Its own address, refused | Refused | Refused |
| Ubuntu 24.04, `pasta:--map-gw` | `127.0.0.1` | Its own address, refused | Refused | Both listeners |
| Debian 13 5.4.2, Fedora 44 5.8.1, Rocky 9.8 5.8.2, `pasta` | The host's LAN address | Its own address, refused | Every-address listener | Refused |
| The same three, `pasta:--host-lo-to-ns-lo` | `127.0.0.1` | Its own address, refused | Every-address listener | Refused |
| The same three, `pasta:--host-lo-to-ns-lo,--map-gw` | `127.0.0.1` | Its own address, refused | Every-address listener | Both listeners |

A LAN visitor kept its own address in every row. On a guest whose default route was moved to
an interface holding only `203.0.113.10`, Debian 13 with plain `pasta` showed the app the host
loopback as `203.0.113.10` and answered 403, and `pasta:--host-lo-to-ns-lo` showed `127.0.0.1`
and answered 200. Ubuntu 24.04 showed `127.0.0.1` with either of its lines. The same 403 and
200 were measured first on a Scaleway arm64 server with no LAN address, Debian 13, Podman
5.4.2. Pasta on Podman 4.9 forwards no IPv6, measured on 2026-10-25.

Both network lines end in `-4`, which keeps the container on IPv4, so pasta listens on
`0.0.0.0` alone and a visitor over IPv6 gets no answer. Podman 5.8.1 with passt
`0^20260120.g386b5f5` handed the app `127.0.0.1` for a global IPv6 visitor on 2026-11-19, so
Local Network Only served that visitor as this computer. Podman drops the address from
`PublishPort=0.0.0.0:7676:7676` and hands pasta `-t 7676-7676:7676-7676` either way, so that
line kept the IPv6 listener on Podman 5.8.1 and 4.9.3, measured on 2026-11-20. With `-4`
both answered the LAN and the host and left a visitor over IPv6 unanswered. A visitor over
IPv6 reaches the app through a reverse proxy on the host. A quadlet installed from an older
copy of this folder has no `-4` and needs it added, then `systemctl --user daemon-reload` and
a restart.
[docs/SECURITY.md](../../docs/SECURITY.md#the-address-a-container-sees) has the full table.

### 6. Without `dbus-user-session`, `podman exec` fails

Podman hands each container to systemd through the user's D-Bus session, which Debian's
`dbus-user-session` package provides. Podman recommends it, so `apt install podman` brings it,
and a host that skips recommended packages goes without. Podman then warns that it is falling
back to `--cgroup-manager=cgroupfs`. The unit still starts and the app answers, but
`podman exec` fails with `OCI permission denied`, and every check that runs inside the
container fails with it. Install the package and restart the user manager, or the machine:

```sh
sudo apt install dbus-user-session
sudo systemctl restart "user@$(id -u)"
```

Measured on 2026-11-13 on Debian 13 arm64 with Podman 5.4.2, installed with
`--no-install-recommends`. `verify-install.sh --shape podman` failed eight rows without the
package and none with it.

## Why quadlet rather than podman-compose

systemd is already this app's service manager in every other Linux shape, and the app's own
Restart and Shut Down are defined by what a service manager does with an exiting supervisor.
Quadlet is the supported path on Podman 4.4 or newer. podman-compose would add a second, less
capable supervisor between systemd and the container.

## How stopping works, and why `Restart=on-failure` matters

The app cannot stop itself, because PHP is embedded in the server process. The in-app
Restart and Shut down buttons write an intent file that `run-app.sh` acts on. On shutdown
the supervisor exits 0, which ends PID 1 and therefore the container.

The quadlet therefore says `Restart=on-failure` rather than `always`. `always` would restart
the container immediately after a chosen shutdown, turning that button into a no-op with
extra steps. A crash exits non-zero and still restarts.

A start the app refuses stays down. The entrypoint exits 78 when it refuses a data root or a
`config.json`, and the supervisor exits 69 when the server failed to start six times in a
row. The quadlet names both in `RestartPreventExitStatus=`, so `systemctl --user status
tabularr` shows `failed` with the status, and `journalctl --user -u tabularr`
ends with the reason. Fix it and run `systemctl --user start tabularr`.

`TimeoutStopSec=45` is the same number as the systemd unit's and the compose file's, for the
same reason. The supervisor waits up to 30 s for in-flight requests to drain, and a shorter
budget SIGKILLs the container mid-drain. That looks like a clean stop until a half-finished
job turns up later.

## Health checks

Podman runs these from transient systemd timers rather than from a daemon, so a timer nobody
installed appears in `systemctl --user list-timers`. That is expected.

```sh
podman healthcheck run tabularr
podman inspect -f '{{.State.Health.Status}}' tabularr
```

## Verifying an install

```sh
deploy/linux/verify-install.sh --shape podman
```

Rows it cannot decide alone print `MANUAL` with what to do. One of them is the reboot, which
is the only thing that proves linger is doing its job.
