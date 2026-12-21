---
title: Homarr
description: Paste one block into Homarr's Custom widgets, and a tile on your board shows the titles in your libraries, their size, the tasks running, and Tabularr's health.
order: 4
where: ['Settings → Security']
covers:
  - src/Web/Services/SystemSummaryReader.php
  - route:/system/summary
  - page:Settings.Security
---

## Choose the address

The block below reaches Tabularr at `http://tabularr:7676`. Replace `tabularr` with the address Homarr reaches Tabularr at. Homarr asks Tabularr from its own server, not from your browser, and it usually runs in a container, where `localhost` is the container itself.

| Homarr runs | Address |
|---|---|
| In Docker, on the computer that runs Tabularr | The computer's address, such as `http://192.168.1.20:7676` |
| In rootless Podman, on the computer that runs Tabularr | `http://host.containers.internal:7676` |
| On another computer | The address of the computer that runs Tabularr, such as `http://192.168.1.20:7676` |
| In the same Compose file as Tabularr's container | `http://tabularr:7676`, Tabularr's service name |

[Choose the address](uptime-monitors.md#choose-the-address) lists every other case, and [The computer's address](uptime-monitors.md#the-computers-address) says how to find it.

## Create a token

Open {page:Settings.Security} and choose *New Token* under *API Tokens*. Name it Homarr. Every permission starts checked, so uncheck all of them but *Read* under *System*. That one permission covers every value the tile shows. Keep the token at hand for the next step.

## Create the widget

In Homarr, open the account menu at the top right and choose Management, then Custom widgets, and choose Create.

1. Open Advanced raw manifest, select everything in it with Ctrl+A, or Cmd+A on a Mac, and paste the block below in its place, with the address from [Choose the address](#choose-the-address) in `baseUrl`.
2. Under API sources and credentials, paste your token into API key or token. The block says to send it as a bearer token, and Homarr keeps it apart from the block.
3. Choose Test and preview. The preview shows the tile with your own numbers.
4. Choose Create.

```json title="Custom widget"
{
  "$schema": "homarr-custom-widget-v2",
  "name": "Tabularr",
  "sources": {
    "default": {
      "name": "Tabularr",
      "baseUrl": "http://[[tabularr]]:7676",
      "auth": "bearer"
    }
  },
  "requests": {
    "summary": {
      "path": "/api/v1/system/summary",
      "cacheSeconds": 30
    }
  },
  "options": {},
  "template": "<Stack gap=\"sm\" p=\"md\">\n  <Group justify=\"space-between\" wrap=\"nowrap\"><Text fw={700}>Tabularr</Text><RefreshButton label=\"Refresh\" /></Group>\n  {status.summary?.loading ? <Skeleton height={56} radius=\"md\" /> : status.summary?.ok === false ? <Alert color=\"red\" title=\"No answer from Tabularr\">{status.summary?.status ? \"Tabularr answered \" + status.summary.status + \".\" : \"Tabularr did not answer.\"}</Alert> : <SimpleGrid cols={4} spacing=\"sm\">\n    <Stack gap={2}><Text size=\"xs\" c=\"dimmed\">Titles</Text><Text fw={700}>{(data.summary?.data?.library?.titles ?? 0).toLocaleString(\"en-US\")}</Text></Stack>\n    <Stack gap={2}><Text size=\"xs\" c=\"dimmed\">Size</Text><Text fw={700}>{(data.summary?.data?.library?.bytes ?? 0) >= 1e12 ? ((data.summary?.data?.library?.bytes ?? 0) / 1e12).toFixed(1) + \" TB\" : ((data.summary?.data?.library?.bytes ?? 0) / 1e9).toFixed(0) + \" GB\"}</Text></Stack>\n    <Stack gap={2}><Text size=\"xs\" c=\"dimmed\">Running</Text><Text fw={700}>{data.summary?.data?.tasks?.running ?? 0}</Text></Stack>\n    <Stack gap={2}><Text size=\"xs\" c=\"dimmed\">Health</Text><Badge variant=\"light\" color={data.summary?.data?.health?.status === \"ok\" ? \"green\" : data.summary?.data?.health?.status === \"not_checked\" ? \"gray\" : data.summary?.data?.health?.status === \"warning\" ? \"yellow\" : \"red\"}>{data.summary?.data?.health?.status === \"ok\" ? \"OK\" : data.summary?.data?.health?.status === \"not_checked\" ? \"Not checked\" : data.summary?.data?.health?.status === \"warning\" ? \"Warning\" : \"Error\"}</Badge></Stack>\n  </SimpleGrid>}\n</Stack>"
}
```

<!-- fold What is in the block? -->
The block is Homarr's own format for a custom widget. `sources` says where Tabularr is and how to send the token, `requests` names the one address the tile asks, and `template` says how the tile looks. Homarr fills the form below the block from it, so every field there shows what the block set.
<!-- /fold -->

## Put it on a board

Open your board and choose the pencil at the top right to edit it. Choose the plus, then Add widget, search for Tabularr, and choose it, then choose Save changes. Drag the tile's bottom right corner until the four values sit on one line, and choose the crossed pencil to save the board.

![A Homarr tile titled Tabularr, with Titles 25, Size 609 GB, Running 0, and Health OK](shot:homarr-tile "The tile from the block above, on an install with 25 titles.")

The tile asks Tabularr every 30 seconds through Homarr's server, and Refresh interval under the widget's settings changes that. The refresh button in the tile's corner asks at once.

## Every value

The tile shows four values from one call that answers them all. A value in the template reads `data.summary?.data?.` followed by a field below, so `data.summary?.data?.tasks?.queued` gives the tasks waiting for their turn. To show it in place of Running, open the widget under Custom widgets, choose Edit, and change `tasks?.running` to `tasks?.queued` and the label beside it in the JSX template.

| Field | Shows |
|---|---|
| `library.titles` | The titles in every library |
| `library.titlesByKind.movie` | The movies. `series` and `album` in place of `movie` give the shows and the albums |
| `library.files` | The files Tabularr indexes |
| `library.bytes` | The size of those files, in bytes |
| `library.libraries` | The libraries |
| `tasks.running` | The tasks running now |
| `tasks.queued` | The tasks waiting for their turn to run, not counting a task set to start at a later time until that time comes |
| `tasks.failedUnreviewed` | The runs that failed or ended with errors and that you have not marked reviewed on the {page:Tasks} |
| `tasks.lastFinished.taskName` | The task that finished last |
| `tasks.lastFinished.status` | How it ended: `completed`, `completed_with_errors`, `failed`, or `canceled` |
| `scan.running` | `true` while a library scan works |
| `scan.percent` | How far that scan has come. It has no value while no scan works |
| `staged.files` | The outputs waiting in {page:Staged} for you to accept or reject |
| `events.errors` | The errors on {page:Settings.Events} in the last 24 hours |
| `events.warnings` | The warnings on {page:Settings.Events} in the last 24 hours |
| `health.status` | `ok`, `not_checked`, `warning`, or `error`, where `not_checked` means a check could not run and no problem was found |
| `health.issues` | The problems {page:Settings.Status} lists, which the badge in the top bar counts |
| `health.reminders` | The reminders {page:Settings.Status} lists, such as no password set, which are no problem |
| `health.notChecked` | The things {page:Settings.Status} lists as not checked, because a check could not run |
| `update.available` | `true` when a newer release is out |
| `update.latestVersion` | The newest release the last update check found |

The block counts sizes in thousands, as Homepage does, so 609 GB is the size a file manager that counts in 1,024s shows as 567 GB. The update values read what Tabularr's last update check found, and reading them never starts a check.

## What the tile shows

Health reads `OK` in green, `Not checked` in gray when a check of {page:Settings.Status} could not run and no problem was found, `Warning` in yellow, and `Error` in red. When Tabularr is down, the tile reads "No answer from Tabularr" in red until it answers again. While Tabularr waits for you, such as after a failed update, the same red box adds "Tabularr answered 503." A new install with no password shows `OK`, because no password set is a reminder rather than a problem, as [Uptime monitors](uptime-monitors.md) explains.
