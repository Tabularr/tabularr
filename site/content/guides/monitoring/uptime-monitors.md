---
title: Uptime monitors
description: Point Uptime Kuma, Gatus, or any HTTP monitor at Tabularr, and it turns red when Tabularr stops serving or waits for you.
order: 1
where: ['Settings → Security', 'Settings → Status']
covers:
  - src/Web/Services/HealthResponse.php
  - route:/system/health
  - page:Settings.Security
  - page:Settings.Status
  - setting:security_network_access
---

## Choose the address

Every example on this page reaches Tabularr at `http://tabularr:7676`. Replace `tabularr` with the address the monitor reaches Tabularr at, which depends on where each of them runs.

> [!CAUTION]
> **Inside a container, `localhost` is the container itself.** A monitor in a container gets a refused connection at `http://localhost:7676`, even while Tabularr is running. Uptime Kuma, Gatus, and Homepage usually run in a container. The exception is a container on host networking, set with `network_mode: host` in a compose file or `--network host`, which shares the computer's own addresses.

| The monitor runs | Address |
|---|---|
| On the computer that runs Tabularr, not in a container | `http://localhost:7676` |
| In a container on host networking, on the computer that runs Tabularr | `http://localhost:7676` |
| On another computer | That computer's address, such as `http://192.168.1.20:7676` |
| In Docker, on the computer that runs Tabularr | The computer's address, such as `http://192.168.1.20:7676` |
| In rootless Podman 4, on the computer that runs Tabularr | The computer's address, such as `http://192.168.1.20:7676` |
| In rootless Podman 5, on the computer that runs Tabularr | `http://host.containers.internal:7676` |
| In Docker Desktop, on the Mac or Windows computer that runs Tabularr | `http://host.docker.internal:7676` |
| In the same Compose file as Tabularr's container | `http://tabularr:7676`, Tabularr's service name |

Tabularr answers to its IP address, `localhost`, and the computer's own name out of the box, and to any name for a request that carries a valid API token. `/api/health` takes no token, so under a name in the last three rows it answers `403` until you add the name under {setting:security_allowed_host_names} on {page:Settings.Security}. A name it refused waits there with *Add*.

`podman --version` prints which Podman a computer has. Rootless Podman 4, such as on Ubuntu 24.04, starts a monitor's container on a network of its own, where the computer's address reaches the computer. Rootless Podman 5 gives a container the computer's own address, so from there that address reaches the container itself, and `host.containers.internal` is the way back to the computer. A Podman 4 container started with `--network=pasta` reaches Tabularr at none of these addresses, so leave the network out when you start the monitor. A service name works only between the containers of one Compose file, or of one network you made for them both. A monitor in a container of its own takes one of the other rows. When Tabularr serves on another port than 7676, use that port in place of 7676.

### The computer's address

The computer's address is the one other computers on your network use to reach it. Run this on the computer that runs Tabularr:

<!-- tabs -->
<!-- tab Linux -->

```console title="Linux"
$ ip -brief address
lo        UNKNOWN   127.0.0.1/8 ::1/128
eth0      UP        192.168.1.20/24
```

The address is the number before the slash on your network connection's line, `192.168.1.20` here. Skip `lo`, which is `localhost`, and any line for a container network, such as `docker0`.

<!-- tab Windows -->

```powershell title="Windows"
ipconfig
```

The address is the line that reads IPv4 Address.

<!-- /tabs -->

On a NAS, it is the address you open the NAS's own web page at.

## Two addresses to watch

`/api/health` answers anyone, with no sign-in and no token. It answers `200` while Tabularr serves, and `503` while it waits for you, such as after a database update that failed, when it cannot use its data folder, or when the disk that holds its data folder is full, which it reads from the disk each time you ask. A database update that is running answers `200`, because it finishes by itself.

Ask it by hand from a terminal on the computer that runs Tabularr:

```console title="Terminal"
$ curl -i http://localhost:7676/api/health
HTTP/1.1 200 OK
{"ok":true,"service":"tabularr","status":"idle","storage":"ok", …}
```

`/api/v1/system/health` lists the issues {page:Settings.Status} lists, such as a connection that stopped answering or a tool that is missing. Its `data.status` is `ok` when every check ran and none of the issues is a problem, `not_checked` when no problem was found but a check could not read what it looks at, and otherwise the worst of `warning` and `error`. It needs an API token once a password is set.

| Address | Needs | Red when |
|---|---|---|
| `/api/health` | Nothing | Tabularr is down or waits for you |
| `/api/v1/system/health` | A token with *Read* under *System*, once a password is set | {page:Settings.Status} lists a problem, or a check that could not run |

> [!NOTE]
> **A new install starts with one reminder.** With no password set, {page:Settings.Status} lists *No password is set* as a reminder. A reminder is no problem, so the second address reads `ok` and lists the reminder with the severity `reminder`.

## Create a token for the monitor

Open {page:Settings.Security} and choose *New Token* under *API Tokens*. Name it after the monitor. Every permission starts checked, so uncheck all of them but *Read* under *System*, which is all a monitor needs.

## Uptime Kuma

Add a monitor with these fields and leave the others as they are. Its accepted status codes start at 200-299, which already count the `503` as down.

| Field | Value |
|---|---|
| Monitor Type | HTTP(s) |
| Friendly Name | Tabularr |
| URL | `http://tabularr:7676/api/health` |
| Heartbeat Interval | 60 |

A second monitor turns red when {page:Settings.Status} lists a problem, or a check that could not run. Replace `YOUR_TOKEN` with the token from {page:Settings.Security}.

| Field | Value |
|---|---|
| Monitor Type | HTTP(s) - Json Query |
| Friendly Name | Tabularr issues |
| URL | `http://tabularr:7676/api/v1/system/health` |
| Heartbeat Interval | 300 |
| Json Query Expression | `data.status` |
| Condition | == |
| Expected Value | `ok` |
| Headers, under HTTP Options | `{"Authorization": "Bearer YOUR_TOKEN"}` |

> [!NOTE]
> **Uptime Kuma's notifications tell you when either monitor turns red.** Tabularr also sends its own, such as a failed task or a new health issue, as [Notifications](notifications.md) says. Only a monitor can tell you that Tabularr itself stopped.

## Gatus

Add both endpoints to Gatus's configuration. Gatus fills in `${TABULARR_TOKEN}` from its environment, so the token stays out of the file.

```yaml title="config.yaml"
endpoints:
  - name: Tabularr
    group: Media
    url: "http://[[tabularr]]:7676/api/health"
    interval: 1m
    conditions:
      - "[STATUS] == 200"

  - name: Tabularr issues
    group: Media
    url: "http://[[tabularr]]:7676/api/v1/system/health"
    interval: 5m
    headers:
      Authorization: "Bearer ${TABULARR_TOKEN}"
    conditions:
      - "[STATUS] == 200"
      - "[BODY].data.status == ok"
```

## Any other monitor

A monitor that checks a status code works with `/api/health` alone. One that reads JSON can also watch `data.status` of `/api/v1/system/health`, with the token in an `Authorization: Bearer` header.

A monitor outside your network, such as a hosted uptime service, gets `403` while {setting:security_network_access} is *Local Network Only*. Reach Tabularr through your reverse proxy or a VPN, or set it to *Anywhere* once a password is set.
