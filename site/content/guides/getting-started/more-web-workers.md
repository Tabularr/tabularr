---
title: More web workers
description: When pages feel slow while a scan and tasks run, more web workers answer more of them at once. What each one costs, when more of them make pages slower, and how to set the number in Tabularr or where the container or service is defined.
order: 19
where:
  - Settings → General
covers:
  - setting:server.worker_count
  - setting:server.php_threads
  - page:Settings.General
  - src/Config/Deployment/WebServerSize.php
  - src/Web/Views/partials/settings/general/section-web-server.php
  - deploy/linux/tabularr.service
  - deploy/windows/tabularr.xml
  - deploy/macos/com.tabularr.tabularr.server.plist
---

Every page and every action is answered by a web worker, and a worker answers one at a time. A new install has two. With many tabs open, or while a scan and tasks run, a third page waits until one of the two is free.

Scans and tasks run in processes of their own, so more web workers make neither of them faster. They also cannot help with a page that is slow on its own, such as one that waits for a network share.

## Set it in Tabularr

1. Open {page:Settings.General} and turn on *Show Advanced*.
2. Under *Web Server*, set {setting:server.worker_count} and press *Save*.
3. Restart Tabularr. *Restart* is in the menu under the power button at the top right.

Until the restart, a sentence under the setting says how many web workers Tabularr is running now and how many it runs after it restarts. The sentence is gone once Tabularr has restarted with the new number.

Any number from 1 to 32 can be saved. On Linux, try 4, use Tabularr as you usually do, and go back to 2 if nothing feels quicker. On Windows, keep 2, the quickest number in the table below.

## What it costs

Each worker keeps its own database connection and its own memory. A new worker uses little memory, about 12 MB, until it answers pages. Once it has answered pages of a large library it uses up to about 100 MB. When Tabularr sits idle for the time set in *Idle Timeout* under *Memory* on the same page, each worker restarts and gives most of that back to the system: on Linux, four workers that had grown by 73 MB gave back 56 MB, and 57 MB in the Docker image, on Windows four workers that had grown by 75 MB gave back 76 MB, and the memory stayed down until pages were asked for again. A page that loads during the restart is answered. So count about 100 MB for each worker you add while Tabularr is in use. The processor is the other limit: workers that run at once share its cores with the scan and the tasks.

The table gives the median time until the *Media Table*'s page is whole, with a scan and a video check running, on a computer with four cores. Each tab loads the page again a second after its last load, and two searches run one after the other beside the six tabs.

| Web workers | Memory on Linux | 1 tab | 6 tabs | Memory on Windows | 1 tab | 6 tabs |
|---|---|---|---|---|---|---|
| 2 | 315 MB | 106 ms | 202 ms | 312 MB | 335 ms | 559 ms |
| 4 | 515 MB | 103 ms | 134 ms | 528 MB | 372 ms | 1,247 ms |
| 8 | 875 MB | 104 ms | 136 ms | 955 MB | 348 ms | 1,231 ms |

The Linux library held 137,800 files and the Windows one 12,000. One tab is no quicker with more workers. Six tabs at once are quicker with four on Linux, and eight add nothing there. On Windows more workers make six tabs slower, so leave it at 2 there. A computer with more cores is not in the table.

## Set it where Tabularr is started

A container or a service can hold the number in an environment variable, so it stays with the rest of the setup. `TABULARR_WEB_WORKERS` sets the web workers, and `TABULARR_PHP_THREADS` the PHP threads. A variable wins over the setting, and {page:Settings.General} then shows the number as read only and names the variable. A value Tabularr cannot use is ignored, and the same page and the log say so.

<!-- fold What is an environment variable? -->

An environment variable is a name with a value that a program reads when it starts. It is set outside the program, by whatever starts it, so it takes effect at the next start.

<!-- /fold -->

<!-- tabs -->
<!-- tab Docker -->

Add a line under `environment:` in the compose file:

```yaml title="compose.yaml"
    environment:
      TABULARR_WEB_WORKERS: "[[4]]"
```

Then run this in the same folder. It makes the container again with the new number:

```console title="Terminal"
$ docker compose up -d
```

<!-- tab Linux -->

The package's service reads one file at each start. This adds the line on Debian, Ubuntu, and Arch Linux, where `sudo` asks for your password and shows nothing as you type it:

```console title="Terminal"
$ echo TABULARR_WEB_WORKERS=[[4]] | sudo tee -a /etc/default/tabularr
$ sudo systemctl restart tabularr
```

On Fedora, Rocky, RHEL, and openSUSE the file is `/etc/sysconfig/tabularr`, with the same line.

<!-- tab Podman -->

Open `~/.config/containers/systemd/tabularr.container` with `nano` and add this line under `[Container]`:

```ini title="tabularr.container"
Environment=TABULARR_WEB_WORKERS=[[4]]
```

Save with Ctrl+O and Enter, leave with Ctrl+X, and start it again:

```console title="Terminal"
$ systemctl --user daemon-reload
$ systemctl --user restart tabularr
```

<!-- tab Windows -->

The installer's Windows service reads a variable of the computer. Open PowerShell as administrator, which is a right-click on its Start menu entry, and run:

```powershell title="PowerShell as administrator"
[Environment]::SetEnvironmentVariable('TABULARR_WEB_WORKERS', '[[4]]', 'Machine')
Restart-Service tabularr
```

To take it back, run the first line with `$null` in place of the number, and restart the service again. An install *In My Windows Account* has no service, so set the number in Tabularr instead.

<!-- tab Mac -->

Set it in Tabularr instead. Tabularr writes its launch agent again at each install, so a variable added there is lost with the next update.

<!-- /tabs -->

## PHP threads

{setting:server.php_threads} sit beside the web workers and answer no pages, so a higher number makes nothing faster. They answer pages only when worker mode is turned off in `config.json`, which slows every page and is meant for tracking down faults.
