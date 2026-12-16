---
title: Dashy
description: Add Tabularr to Dashy with a status dot and a widget that shows the values you pick from Tabularr's summary, such as titles, size, running tasks, and health.
order: 3
where: ['Settings → Security']
covers:
  - src/Web/Services/SystemSummaryReader.php
  - route:/system/summary
  - page:Settings.Security
---

## Choose the address

Every address in the block below starts with `http://tabularr:7676`. Replace `tabularr` with the address Dashy reaches Tabularr at. Dashy usually runs in a container, and inside a container `localhost` is the container itself, so `http://localhost:7676` gets a refused connection from there.

| Dashy runs | Address |
|---|---|
| In Docker, on the computer that runs Tabularr | The computer's address, such as `http://192.168.1.20:7676` |
| In rootless Podman, on the computer that runs Tabularr | `http://host.containers.internal:7676` |
| On another computer | The address of the computer that runs Tabularr, such as `http://192.168.1.20:7676` |
| In the same Compose file as Tabularr's container | `http://tabularr:7676`, Tabularr's service name |

Under a name in the last row or the Podman row the widget works as it is, because it sends a token, and Tabularr answers a valid token under any name. The status dot asks `/api/health`, which takes no token, so it stays red until you add the name under {setting:security_allowed_host_names} on {page:Settings.Security}, where the name waits with *Add*.

[Choose the address](uptime-monitors.md#choose-the-address) lists every other case, and [The computer's address](uptime-monitors.md#the-computers-address) says how to find it.

Two lines are opened by your browser rather than by Dashy: `url`, which the item links to, and `icon`. Set both to the address you open Tabularr at, such as `http://192.168.1.20:7676`.

## Create a token

Open {page:Settings.Security} and choose *New Token* under *API Tokens*. Name it Dashy. Every permission starts checked, so uncheck all of them but *Read* under *System*. That one permission covers every value the widget shows.

## Give Dashy the token

Dashy replaces a word that starts with `DASHY_` with the environment variable of that name, so the token stays out of conf.yml. Add the variable to Dashy's container, with your token in place of `your-token`, and start the container again with `docker compose up -d` in the folder that holds the compose file.

```yaml title="docker-compose.yml"
services:
  dashy:
    environment:
      DASHY_TABULARR_TOKEN: [[your-token]]
```

Dashy fills in the variable only in a call that goes through its own server, which is what `useProxy: true` in the next step does. Without it your browser calls Tabularr itself, sends the word `DASHY_TABULARR_TOKEN` as the token and gets refused.

## Add the section

Paste the block under `sections:` in conf.yml, with the addresses from [Choose the address](#choose-the-address), and reload Dashy's page.

```yaml title="conf.yml"
  - name: Media
    widgets:
      - type: customapi
        useProxy: true
        updateInterval: 60
        options:
          url: http://[[tabularr]]:7676/api/v1/system/summary
          headers:
            Authorization: Bearer DASHY_TABULARR_TOKEN
          display: list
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
    items:
      - title: Tabularr
        description: Library manager
        icon: http://[[tabularr]]:7676/assets/img/brand/tabularr-favicon.svg
        url: http://[[tabularr]]:7676
        statusCheck: true
        statusCheckUrl: http://[[tabularr]]:7676/api/health
```

<!-- fold Why does the indentation matter? -->
YAML reads the spaces at the start of each line as structure, so a line indented under another belongs to it. The block starts two spaces in, because each section sits under `sections:`. Paste it as it is, and indent with spaces rather than tabs.
<!-- /fold -->

![A Dashy section named Media, with Tabularr's item and a green dot, and Titles 25, Size 567 GB, Running 0, and Health OK](shot:dashy-tile "The section from the block above, on an install with 25 titles.")

The widget asks Tabularr once a minute, with one call that answers every value. Each `mapping` is one line of the widget, so to show other values, add or swap a mapping with a row of [Every value](#every-value).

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

Dashy counts sizes in 1,024s, so `bytes` shows 567 GB where Homepage, which counts in thousands, shows 609 GB for the same files. The update values read what Tabularr's last update check found, and reading them never starts a check.

## What the section shows

The dot on the item is green while `/api/health` answers, and red when Tabularr is down or waits for you, such as after a failed update. The widget then shows an error in place of its values. A new install with no password shows `OK`, because no password set is a reminder rather than a problem, as [Uptime monitors](uptime-monitors.md) explains.
