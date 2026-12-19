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

Any number from 1 to 32 can be saved. Keep 2 on Linux unless pages wait behind slow ones, as the next section says. On Windows, 4 loaded pages a little quicker than 2 in the measurements below.

## What it costs

Each worker keeps its own database connection and its own memory. A new worker uses about 17 MB to 25 MB once it has started, and more once it has answered pages of a large library: about 40 MB for each worker while six tabs loaded pages, and up to about 100 MB with a scan, a video check, and searches beside the tabs. When Tabularr sits idle for the time set in *Idle Timeout* under *Memory* on the same page, each worker restarts and gives most of that back to the system: on Linux with 167,267 files, 2 workers gave back 39 MB of the 73 MB the pages added, 4 workers 82 MB of 131 MB, and 8 workers 135 MB of 173 MB. A tab you leave open does not count as use while it refreshes itself, but a video or audio that plays in it does, and so does typing in it, and each release writes a line that begins with "Idle release" to the log, which {page:Settings.Logs} shows, with the web server's memory before the release and after it. A page that loads during the restart is answered. The processor is the other limit: workers that run at once share its cores with the scan and the tasks.

The tables give the web server's memory after it started and while six tabs loaded pages, and the median time until the *Media Table*'s page is whole while each tab loaded the *Media Table*, a title's details, and *Settings* one after the other, with nothing between the loads. Both libraries are the same copy of 167,267 files. On Linux each process is given its share of the pages it holds in common with others, so a shared page counts once in all, and on Windows the memory is the working set.

On Debian 13:

| Web workers | 2 cores: memory | 2 cores: *Media Table* | 8 cores: memory | 8 cores: *Media Table* |
|---|---|---|---|---|
| 2 | 227 MB, 308 MB with six tabs | 136 ms | 235 MB, 311 MB with six tabs | 135 ms |
| 4 | 264 MB, 401 MB with six tabs | 146 ms | 288 MB, 423 MB with six tabs | 141 ms |
| 8 | 331 MB, 530 MB with six tabs | 146 ms | 383 MB, 570 MB with six tabs | 150 ms |

On Windows 11:

| Web workers | 2 cores: memory | 2 cores: *Media Table* | 8 cores: memory | 8 cores: *Media Table* |
|---|---|---|---|---|
| 2 | 140 MB, 221 MB with six tabs | 537 ms | 142 MB, 226 MB with six tabs | 362 ms |
| 4 | 180 MB, 324 MB with six tabs | 493 ms | 188 MB, 339 MB with six tabs | 307 ms |
| 8 | 244 MB, 459 MB with six tabs | 511 ms | 279 MB, 474 MB with six tabs | 317 ms |

On Linux more workers made no page quicker, at 2 cores or at 8, and with a library scan beside the six tabs, 8 workers made the slowest loads of the *Media Table* slower: one load in twenty took 1,112 ms or more on 2 cores and 580 ms or more on 8, against 374 ms and 149 ms with 2 workers. On Windows 4 workers were a little quicker than 2, and 8 added nothing more. More workers help most where some pages are slow on their own, such as the subfolder check of a folder on a slow network share, because the other pages then do not wait behind them: on a server with 48 cores where that check took about 4.7 seconds, the details of a title waited up to 4.6 seconds with 2 workers and not at all with 8 once they had started.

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
