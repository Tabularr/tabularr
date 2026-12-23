---
title: Your first API call
description: Create a token, ask Tabularr who you are, then start a task, and follow its run, from a terminal on Linux or macOS or from PowerShell on Windows.
order: 1
steps: true
where: ['Settings → Security']
covers:
  - page:Settings.Security
  - src/Web/Views/partials/settings/security/section-api-tokens.php
  - src/Web/Views/partials/settings/security/modals.php
  - src/Auth/ApiTokenService.php
  - setting:security_network_access
  - route:/system/status
  - route:/tasks
  - route:/jobs
  - route:/jobs/{id}
---

The API lets a script do over the network what you do in the browser: read what Tabularr knows, start a task, and follow its run. This page makes one call that reads and one that starts a task, with nothing but a terminal. Each step shows the commands for Linux and macOS, which use `curl`, and for Windows, which uses PowerShell. Choose your system once, and every step follows it.

<!-- fold What is an API? -->

An API is a set of addresses made for programs rather than people. A program sends a request to one of them and gets an answer back as text. Tabularr's own pages use the same API, so a script can do what the pages do, within what you allow it.

<!-- /fold -->

## Create a token

A token is the password a script sends with each request. Open {page:Settings.Security}, scroll to *API Tokens*, and choose *New Token*.

- Give it a *Name* you will recognize later, such as `My first script`.
- Leave *Expires* at *Never*, or choose *30 Days* for a token that stops working by itself.
- Under *Permissions*, every box starts checked. Uncheck all of them but *Read* under *System*, and *Read* and *Run* under *Tasks*. That is all this page needs.

Choose *Create Token*. The token joins the list with its first characters showing, and the buttons beside it show the whole token and copy it. A token starts with `tbr_`.

> [!CAUTION]
> **A token works for anyone who holds it.** Keep it out of screenshots, forum posts, and files you share. If one leaks, choose *Revoke* on its card and create another.

## Keep the token in a variable

Put the token in a variable, so that every command below sends it without your typing it again.

<!-- tabs -->
<!-- tab Linux and macOS -->

Open a terminal and run this, with your token in place of `your-token`. Ctrl+Shift+V pastes in a terminal on Linux, and Cmd+V on macOS.

```console title="Terminal"
$ export TABULARR_TOKEN=[[your-token]]
```

The commands below use `curl`, which sends a request, and `jq`, which lays out the answer so it reads well. macOS has `curl` already. Install what you lack with your system's own command. `sudo` asks for your password and shows nothing as you type it.

| System | Command |
|---|---|
| Debian and Ubuntu | `sudo apt install curl jq` |
| Fedora, Rocky, and RHEL | `sudo dnf install jq` |
| Arch Linux | `sudo pacman -S jq` |
| macOS | `brew install jq` |

<!-- tab Windows -->

Open PowerShell from the Start menu and run these two lines, with your token between the quotes in place of `your-token`. Ctrl+V pastes in PowerShell.

```powershell title="PowerShell"
$env:TABULARR_TOKEN = '[[your-token]]'
$headers = @{ Authorization = "Bearer $env:TABULARR_TOKEN" }
```

The second line builds the header every request below sends. PowerShell's own `Invoke-RestMethod` sends the requests, so there is nothing to install.

<!-- /tabs -->

The variable lasts until you close the window, so a new window needs these lines again.

<!-- fold What is a variable? -->

A variable is a name that holds a value for later. These lines store the token under the name `TABULARR_TOKEN`, and a command reads it back as `$TABULARR_TOKEN` in a Linux terminal or `$env:TABULARR_TOKEN` in PowerShell. The token then stays out of the commands themselves, which you might copy somewhere others can read.

<!-- /fold -->

## Ask Tabularr who you are

Every address below starts with `http://tabularr:7676`. Replace `tabularr` with the address of the computer that runs Tabularr, or with `localhost` when you type the commands on that computer itself. [The computer's address](../monitoring/uptime-monitors.md#the-computers-address) shows how to find it. When Tabularr serves on another port than 7676, use that port.

<!-- tabs -->
<!-- tab Linux and macOS -->

`| jq` hands the answer to `jq`, which lays it out on several lines.

```console title="Terminal"
$ curl -s http://[[tabularr]]:7676/api/v1/system/status -H "Authorization: Bearer $TABULARR_TOKEN" | jq
{
  "data": {
    "version": "0.1.0-beta",
    "build": "dev",
    "commit": "dev",
    "api": {
      "version": "v1",
      "stability": "preview"
    },
    "time": "2026-11-09T23:31:55Z",
    "caller": {
      "type": "token",
      "name": "My first script",
      "scopes": [
        "system:read",
        "tasks:read",
        "tasks:run"
      ]
    }
  }
}
```

<!-- tab Windows -->

`$status` keeps the answer, and the second line shows its `caller` part.

```powershell title="PowerShell"
$status = Invoke-RestMethod http://[[tabularr]]:7676/api/v1/system/status -Headers $headers
$status.data.caller
```

```text title="The answer"
type  name            scopes
----  ----            ------
token My first script {system:read, tasks:read, tasks:run}
```

<!-- /tabs -->

`caller` is your token as Tabularr sees it: its name, and a scope for each box you left checked. `system:read` is *Read* under *System*, and `tasks:read` and `tasks:run` are *Read* and *Run* under *Tasks*. The rest of the answer names the running version and the server's clock. [Build and caller](/api/system/get-system-status) describes each field.

<!-- fold What is JSON? -->

JSON is the text format the answer comes in, which people and programs both read. Braces hold an object, a set of names each with its value, and square brackets hold a list. A value can itself be an object or a list, as `caller` is here.

<!-- /fold -->

## Find the task's key

A script names a task by its key, eight letters and digits that never change, rather than by its name, which an update may change. A built-in task has the same key on every install. [List tasks](/api/tasks/list-tasks) answers every task a script can start with its key and its name, and a filter keeps the names that hold a word you choose. The upkeep Tabularr runs itself, such as installing an update, is not among them.

This page starts {task:05b7ea32}, which reads the release group, source, and resolution from each file's name where the library lacks them, and changes no file.

<!-- tabs -->
<!-- tab Linux and macOS -->

```console title="Terminal"
$ curl -s "http://[[tabularr]]:7676/api/v1/tasks?limit=500" -H "Authorization: Bearer $TABULARR_TOKEN" | jq -r '.data[] | .key + "  " + .name' | grep -i release
05b7ea32  Re-read Release Facts
5184af5c  Add Release Group Tags
7d7227cb  Find Mixed Release Groups
```

`jq` prints each task's key and name on a line of its own, and `grep -i release` keeps the lines that hold `release`, in capitals or not. Leave out `| grep -i release` to list every task.

<!-- tab Windows -->

```powershell title="PowerShell"
$tasks = Invoke-RestMethod "http://[[tabularr]]:7676/api/v1/tasks?limit=500" -Headers $headers
$tasks.data | Where-Object name -like '*release*' | Select-Object key, name
```

```text title="The answer"
key      name
---      ----
05b7ea32 Re-read Release Facts
5184af5c Add Release Group Tags
7d7227cb Find Mixed Release Groups
```

`-like '*release*'` keeps the names that hold `release`, in capitals or not. `$tasks.data | Select-Object key, name` lists every task.

<!-- /tabs -->

Three tasks hold `release` in their names, and the key this page needs is `05b7ea32`, the one beside {task:05b7ea32}.

`limit=500` asks for up to 500 tasks at once, so one request lists them all. [Paging](../../api/start-here/paging.md) reads a list longer than one page, such as every title in a library.

## Start the task

[Launch a job](/api/jobs/launch-job) starts a task by its `taskKey`. Tabularr answers at once with the new job, and the run goes on without the script waiting for it.

<!-- tabs -->
<!-- tab Linux and macOS -->

```console title="Terminal"
$ curl -s -X POST http://[[tabularr]]:7676/api/v1/jobs -H "Authorization: Bearer $TABULARR_TOKEN" -H "Content-Type: application/json" -d '{"taskKey":"05b7ea32"}' | jq '.data | {id, taskName, status, queuedAt}'
{
  "id": 47856,
  "taskName": "Re-read Release Facts",
  "status": "starting",
  "queuedAt": "2026-11-09T23:31:57Z"
}
```

`-d` sends the request's body, and `jq` picks four fields of the answer. Your `id` is a different number, so note yours for the next step.

<!-- tab Windows -->

```powershell title="PowerShell"
$job = Invoke-RestMethod http://[[tabularr]]:7676/api/v1/jobs -Method Post -Headers $headers -ContentType 'application/json' -Body '{"taskKey":"05b7ea32"}'
$job.data | Select-Object id, taskName, status, queuedAt
```

```text title="The answer"
   id taskName                  status   queuedAt
   -- --------                  ------   --------
47858 Re-read Release Facts starting 2026-11-09T23:32:44Z
```

`$job` keeps the answer, so the next step reads the job's ID from it.

<!-- /tabs -->

`status` reads `queued` or `starting` until the run begins. The job's `origin` is `external`, which sets a run a script started apart from one started in the browser, whatever label the call sends as `triggerSource`.

{task:05b7ea32} finds its own work, so this launch names no files. A task that works on files needs to be told where: `targetPaths` names the files and folders the run works on, and `"runAll": true` runs it over every library. A launch that sends neither is refused with a `400` that names both. [Launch a job](/api/jobs/launch-job) shows each field, and how `options` sets the task's options for this run. A field or an option the call does not know is refused before anything starts, and so is an option value of the wrong type, such as `"dry_run": "yes"` for `true`. A mistyped `dry_run` never runs the task for real.

> [!CAUTION]
> **A task that writes files changes them for real when a script starts it.** Try a new script's launch as a dry run first, which [Dry runs](../tasks/dry-runs.md) explains.

## Follow the job

[Get a job](/api/jobs/get-job) answers how far a job has got.

<!-- tabs -->
<!-- tab Linux and macOS -->

Put your job's ID in place of `47856`.

```console title="Terminal"
$ curl -s http://[[tabularr]]:7676/api/v1/jobs/47856 -H "Authorization: Bearer $TABULARR_TOKEN" | jq '.data | {id, taskName, status, percent, latestLogLine, finishedAt}'
{
  "id": 47856,
  "taskName": "Re-read Release Facts",
  "status": "running",
  "percent": 25,
  "latestLogLine": "Read release facts for 3,400 of 13,600 files.",
  "finishedAt": null
}
```

<!-- tab Windows -->

```powershell title="PowerShell"
(Invoke-RestMethod "http://[[tabularr]]:7676/api/v1/jobs/$($job.data.id)" -Headers $headers).data | Select-Object id, taskName, status, percent, latestLogLine, finishedAt
```

```text title="The answer"
id            : 47858
taskName      : Re-read Release Facts
status        : running
percent       : 25
latestLogLine : Read release facts for 3,400 of 13,600 files.
finishedAt    :
```

<!-- /tabs -->

Ask again until `status` reads `completed`. `percent` is then 100 and `finishedAt` holds the time the run ended. A run that ends as `completed_with_errors`, `failed`, or `canceled` says why in `errorMessage`. A script that waits for a job asks every few seconds. The run shows on the {page:Tasks} too, as any other run does.

---

## When Tabularr updates

`stability` reads `preview` until Tabularr reaches 1.0. Until then an update that raises the middle number of its version, as from 0.1 to 0.2, can change a call your script makes, and its notes say so under Before You Update. Trigger addresses and `/api/health` do not change. [What an update keeps](../../manual/reference/updates-and-versions.md#what-an-update-keeps) has the rest.

## When a call is refused

A refused call answers with a `code` that says why.

```json title="A token without the scope"
{
  "type": "about:blank",
  "title": "Forbidden",
  "status": 403,
  "code": "forbidden",
  "detail": "The API token does not hold the library:read scope.",
  "requestId": "e685a7e943dc934f"
}
```

The PowerShell that comes with Windows shows only the status line, here `The remote server returned an error: (403) Forbidden.` The table says what each status means for a first script.

| Status | `code` | What to do |
|---|---|---|
| `401` | `unauthenticated` | The token is mistyped, revoked, or expired. Copy it again from its card, or create another. |
| `403` | `forbidden` | The token lacks the scope the call needs. A token's permissions never change, so create one with that box checked. |
| `403` | `remote_access_refused` | The script runs outside your local network while {setting:security_network_access} is *Local Network Only*. [Reach it from outside your network](../getting-started/sign-in-and-secure-it.md#reach-it-from-outside-your-network) covers the choice. |
| `429` | `throttled` | The same token was refused ten times within fifteen minutes, or fifty tokens from one address were. Wait the seconds `Retry-After` names, then fix the token. |
| `503` | `unavailable` | Tabularr is compacting its database, so it can change nothing for the moment. Wait the seconds `Retry-After` names, then send the call again. |

When the request never reaches Tabularr at all, the address or the port is wrong, or Tabularr is not running. [Errors](../../api/start-here/errors.md) lists every code.

## Where to go next

- [The API reference](/api) lists every call with the scope it needs, the fields it takes, and an example answer.
- [Tokens and scopes](../../api/start-here/tokens-and-scopes.md) says what each permission allows, and how a token maps paths for a script on another computer.
- [Triggers from other apps](../connections/triggers-from-sonarr-and-radarr.md) starts a task each time Sonarr or Radarr imports a file, with no script to write.
- [Task presets](../tasks/task-presets.md) saves a set of options once, and a launch names it by `presetUids`.
- [Write a script task](writing-a-script-task.md) adds a task of your own, which the API starts like any other.
