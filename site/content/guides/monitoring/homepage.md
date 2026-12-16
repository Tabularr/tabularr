---
title: Homepage
description: Paste one block into Homepage's services.yaml, and its tile shows whether Tabularr is up, with the values you pick from Tabularr's summary, such as titles, size, running tasks, and health.
order: 2
where: ['Settings → Security']
covers:
  - src/Web/Services/SystemSummaryReader.php
  - route:/system/summary
  - page:Settings.Security
---

## Choose the address

Every address in the block below starts with `http://tabularr:7676`. Replace `tabularr` with the address Homepage reaches Tabularr at. Homepage usually runs in a container, and inside a container `localhost` is the container itself, so `http://localhost:7676` gets a refused connection from there.

| Homepage runs | Address |
|---|---|
| In Docker, on the computer that runs Tabularr | The computer's address, such as `http://192.168.1.20:7676` |
| In rootless Podman, on the computer that runs Tabularr | `http://host.containers.internal:7676` |
| On another computer | The address of the computer that runs Tabularr, such as `http://192.168.1.20:7676` |
| In the same Compose file as Tabularr's container | `http://tabularr:7676`, Tabularr's service name |

Under a name in the last row or the Podman row the widget works as it is, because it sends a token, and Tabularr answers a valid token under any name. `siteMonitor` asks `/api/health`, which takes no token, so it reads `403` until you add the name under {setting:security_allowed_host_names} on {page:Settings.Security}, where the name waits with *Add*.

[Choose the address](uptime-monitors.md#choose-the-address) lists every other case, and [The computer's address](uptime-monitors.md#the-computers-address) says how to find it.

Two lines are opened by your browser rather than by Homepage: `href`, which the tile links to, and `icon`. Set both to the address you open Tabularr at, such as `http://192.168.1.20:7676`.

## Create a token

Open {page:Settings.Security} and choose *New Token* under *API Tokens*. Name it Homepage. Every permission starts checked, so uncheck all of them but *Read* under *System*. That one permission covers every value on the tile.

## Give Homepage the token

Homepage replaces `{{HOMEPAGE_VAR_TABULARR_TOKEN}}` in its configuration with the environment variable of that name, so the token stays out of services.yaml. Add the variable to Homepage's container, with your token in place of `your-token`, and restart the container.

```yaml title="docker-compose.yml"
services:
  homepage:
    environment:
      HOMEPAGE_VAR_TABULARR_TOKEN: [[your-token]]
```

<!-- fold What does restarting the container do? -->
A container reads its environment variables once, when it starts. `docker compose up -d`, run in the folder that holds the compose file, starts the container again with the new variable. Homepage's own settings and services.yaml stay as they were.
<!-- /fold -->

## Add the tile

Paste the block into services.yaml, with the addresses from [Choose the address](#choose-the-address). Homepage reloads the file by itself.

```yaml title="services.yaml"
- Media:
    - Tabularr:
        icon: http://[[tabularr]]:7676/assets/img/brand/tabularr-favicon.svg
        href: http://[[tabularr]]:7676
        description: Library manager
        siteMonitor: http://[[tabularr]]:7676/api/health
        widget:
          type: customapi
          url: http://[[tabularr]]:7676/api/v1/system/summary
          refreshInterval: 60000
          headers:
            Authorization: Bearer {{HOMEPAGE_VAR_TABULARR_TOKEN}}
          mappings:
            - field: data.library.titles
              label: Titles
              format: number
            - field: data.library.bytes
              label: Size
              format: bytes
            - field: data.tasks.running
              label: Running
              format: number
            - field: data.health.status
              label: Health
              remap:
                - value: ok
                  to: OK
                - value: not_checked
                  to: Not checked
                - value: warning
                  to: Warning
                - value: error
                  to: Error
```

<!-- fold Why does the indentation matter? -->
YAML reads the spaces at the start of each line as structure, so a line indented under another belongs to it. Paste the block as it is, and indent with spaces rather than tabs, because a line one space off belongs somewhere else.
<!-- /fold -->

![A Homepage tile for Tabularr, with its icon, Titles 25, Size 609 GB, Running 0, and Health OK](shot:homepage-tile "The tile from the block above, on an install with 25 titles. The corner shows Tabularr's response time.")

The widget asks Tabularr once a minute, with one call that answers every value. Each `mapping` is one box on the tile, so to show other values, swap a mapping for a row of [Every value](#every-value).

## Every value

Each row is a `field` the widget can show, with the `format` that suits it. A count reads well with `number`, and a value with no `format` shows as Tabularr sends it.

| Field | Shows | Format |
|---|---|---|
| `data.library.titles` | The titles in every library | `number` |
| `data.library.titlesByKind.movie` | The movies. `series` and `album` in place of `movie` give the shows and the albums | `number` |
| `data.library.files` | The files Tabularr indexes | `number` |
| `data.library.bytes` | The size of those files | `bytes` |
| `data.library.libraries` | The libraries | `number` |
| `data.tasks.running` | The tasks running now | `number` |
| `data.tasks.queued` | The tasks waiting for their turn to run, not counting a task set to start at a later time until that time comes | `number` |
| `data.tasks.failedUnreviewed` | The runs that failed or ended with errors and that you have not marked reviewed on the {page:Tasks} | `number` |
| `data.tasks.lastFinished.taskName` | The task that finished last | none |
| `data.tasks.lastFinished.status` | How it ended: `completed`, `completed_with_errors`, `failed`, or `canceled` | none, or a `remap` |
| `data.tasks.lastFinished.finishedAt` | When it finished | `relativeDate` |
| `data.scan.running` | `true` while a library scan works | none, or a `remap` |
| `data.scan.percent` | How far that scan has come. It has no value while no scan works | `percent` |
| `data.staged.files` | The outputs waiting in {page:Staged} for you to accept or reject | `number` |
| `data.staged.bytes` | The size of those outputs | `bytes` |
| `data.events.errors` | The errors on {page:Settings.Events} in the last 24 hours | `number` |
| `data.events.warnings` | The warnings on {page:Settings.Events} in the last 24 hours | `number` |
| `data.health.status` | `ok`, `not_checked`, `warning`, or `error`, where `not_checked` means a check could not run and no problem was found | none, or a `remap` |
| `data.health.issues` | The problems {page:Settings.Status} lists, which the badge in the top bar counts | `number` |
| `data.health.reminders` | The reminders {page:Settings.Status} lists, such as no password set, which are no problem | `number` |
| `data.health.notChecked` | The things {page:Settings.Status} lists as not checked, because a check could not run | `number` |
| `data.update.available` | `true` when a newer release is out | none, or a `remap` |
| `data.update.latestVersion` | The newest release the last update check found | none |

Homepage counts sizes in thousands, so `bytes` shows 609 GB where a file manager that counts in 1,024s shows 567 GB. The update values read what Tabularr's last update check found, and reading them never starts a check.

## What the tile shows

`siteMonitor` puts the response time in the tile's corner, in green. When Tabularr waits for you, the corner reads `503` in red and a red API Error Information bar takes the place of the boxes, so a failed update is visible at a glance. A new install with no password shows `OK`, because no password set is a reminder rather than a problem, as [Uptime monitors](uptime-monitors.md) explains.
