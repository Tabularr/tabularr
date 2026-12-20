---
title: Notifications
description: Tabularr tells Discord, ntfy, Apprise, a webhook, or a script when a task fails, a scan adds a title, a health issue appears, or a new release is out.
order: 6
where:
  - Settings → Notifications
  - Settings → General
covers:
  - page:Settings.Notifications
  - page:Settings.General
  - page:Settings.Status
  - setting:server.app_address
  - src/Web/Views/pages/settings/notifications.php
  - src/Web/Views/partials/settings/notifications
  - src/Web/Controllers/NotificationController.php
  - src/Web/Services/Notifications
  - web/assets/js/app/notification-target-dialog.js
  - src/Notifications/NotificationEventType.php
  - src/Notifications/NotificationConditions.php
  - src/Notifications/NotificationRetryPolicy.php
  - src/Notifications/NotificationTargetFailingHealthCheck.php
  - src/Notifications/ChatNotification.php
  - src/Notifications/Discord
  - src/Notifications/Ntfy
  - src/Notifications/Apprise
  - src/Notifications/Script
help:
  - dialog:notification-target#add-a-target
  - dialog:notification-deliveries#see-what-was-sent
---

## What Tabularr sends

A target is a place Tabularr sends its events, such as a Discord channel or your phone. Each target receives only the events you check for it, and each event can be narrowed further, such as a failed task from one library only.

| Event | Sent when |
|---|---|
| *Task Finished* | A task run ends with every file done |
| *Task Failed* | A task run fails, or ends with some files failed |
| *File Changed by Task* | A task renames, rewrites, moves, or trashes one file |
| *Title Added* | A scan finds a new movie, series, or artist, up to 100 a scan, from a library's second scan on |
| *Scan Finished* | A library scan completes |
| *Health Alert* | {page:Settings.Status} lists a problem, once for each, within about a minute. Each connection that becomes unavailable counts as one of its own, and nothing is sent when it is back. A reminder, such as no password set, is never sent |
| *Media Server Shows the Wrong Episode* | A media server has shown files as another episode or with no match for an hour, at the end of a scan or a sync, once for each file. With no media server connected, it says “Needs a media server” and cannot be checked |
| *Update Available* | *Check for Updates* finds a newer release |

Each event carries one sentence, such as "'Convert to MP4' finished with 1 file failed; 4 of 5 files converted." Discord, ntfy, and Apprise show it under a title that names the event and what it is about, such as "Task Failed: Convert to MP4", followed by the event's facts:

- For a task's run, who started the run, how long it took, its files, and its target.
- For a title, its kind, its runtime, and its ratings.

A webhook and a script receive the whole event as JSON, which [the API reference](/api/notifications/events) describes.

A new library's first scan announces no titles, and a scan announces at most 100. A canceled task sends nothing.

Discord, ntfy, and Apprise receive a run's file changes as one message when the run ends, such as "'Replace Special Characters in Filenames' changed 2,000 files: A.mkv, B.mkv, C.mkv, and 1,997 more." When every file belongs to one title, the message carries its poster. A run that changed one file sends that file's own message, which names the file as it is after the run, such as "'Replace Special Characters in Filenames' renamed A [x].mkv to A.mkv." A webhook and a script still receive one event per file.

## Choose what a message says

A Discord, ntfy, or Apprise target chooses, under each checked event, what its message carries. Open the event's settings with its arrow, then *Message*, which opens by itself once you have changed it. Uncheck a fact under *Message Facts* to leave it out. *Message Template* writes the sentence, with each value in braces, such as `{subject} finished in {duration}`. The buttons under it insert each value the event carries, and `{message}`, the default, is the event's own sentence. *File Changed by Task*'s template also writes the message a run of several files sends, so `{file_count}` and `{file_names}` count and name the run's files. A name the event does not carry is refused when you save, and a template that leaves nothing but blanks sends the event's own sentence. The template's words reach the message as plain text, so a template formats nothing and pings nobody.

## Add a target

Open {page:Settings.Notifications} and choose *Add Target*. Pick the kind, then the service.

| Kind | Sends to |
|---|---|
| Webhook | Any address that takes a JSON POST, signed so the receiver can check it |
| Chat and Push | Discord, ntfy, or Apprise |
| Script | A script you put in the data folder's `scripts` folder |

Give the target a *Name*, fill in its address, and check its *Events*. The arrow at the end of an event opens what narrows it, such as *Tasks*, *Libraries*, or *Lowest Severity*. Settings you have changed are open when the dialog opens again. *Save* stores the target and closes the dialog, and *Send Test* saves and stays. *Task Finished* starts with only the runs that changed something, and *Scan Finished* with only the scans that did.

Choose *Send Test* to send a test right away. The dialog shows the answer as soon as the target replies, and a test never waits behind events.

Set {setting:server.app_address} on {page:Settings.General} to the address you open Tabularr at in your browser, such as `http://192.168.1.20:7676`. Discord, ntfy, and Apprise then add a link to each message that opens the task run, {page:Settings.Status} or the title. A link to a title still opens it after the title moves to another folder. The link opens on your phone or computer, so `localhost` works only on the computer that runs Tabularr.

## Discord

1. In Discord, open Server Settings → Integrations and choose Webhooks. Create a webhook, with your channel as the channel it posts to, and copy its URL.
2. In Tabularr, add a target of the kind Chat and Push and choose Discord.
3. Paste the URL into *Address*, check the events, and choose *Send Test*.

Discord shows each message under the webhook's name, which Discord picks for a new webhook, such as Captain Hook. *Post As* shows another name, such as `Tabularr`, and blank keeps the webhook's own. Discord refuses a name with "discord" or "clyde" in it.

Each message is a card in the event's color: the title links to Tabularr, the sentence follows, and each fact is a field. Discord refuses a link to an address of one name, such as `http://tabularr:7676`, so such a card shows the link under *Links* instead. A title adds IMDb and TMDB links, and an update its release notes. A title added and a changed file show the title's poster beside the card. The poster travels with the message as a file, so Discord never needs to reach your server. A file name that holds `@everyone` or Markdown shows as typed and pings nobody.

![A Title Added card in Discord, with the title's poster](shot:discord-title-added "Title Added: the sentence, the facts as fields, and the poster beside them."){.narrow}

![A Task Failed card in Discord](shot:discord-task-failed "Task Failed in the failure color, with who started the run, how long it took, and its target.")

## ntfy

ntfy sends each event to the ntfy app on your phone. Pick a topic name nobody would guess, because anyone who knows a topic on a public server can read it.

1. Subscribe to the topic in the ntfy app.
2. In Tabularr, add a target of the kind Chat and Push and choose ntfy.
3. Put the topic's full address in *Address*, such as `https://ntfy.sh/tabularr-7f3k2`, and choose *Send Test*.

On your own ntfy server with sign-in turned on, create a token with `ntfy token add <user>`, with your ntfy user name in place of `<user>`, and paste it into *Access Token*. A user name and password in the address work as well, as `https://user:password@ntfy.example.com/tabularr`.

A saved token stays with the server it was saved for. Changing the address to another topic on the same server keeps it, and changing it to a different server leaves *Access Token* empty until you enter one for that server.

A failed task arrives at high priority, and tapping a notification opens the link. A title added and a changed file attach the title's poster, which the ntfy app shows as the notification's picture. Your own ntfy server takes files only once `attachment-cache-dir` is set in its `server.yml`, and until then each message arrives without the poster.

![A Title Added message in the ntfy web app, with the title's poster](shot:ntfy-title-added "Title Added: the sentence, the facts as a list, the poster, and a button that opens Tabularr.")

![A Task Failed message in the ntfy web app](shot:ntfy-task-failed "Task Failed arrives at high priority, marked beside its time.")

## Apprise

The Apprise API sends to any of the services Apprise knows, from one saved configuration. Run it beside Tabularr, save a configuration under a key, and point the target at that key. This compose file runs it in Docker and publishes its port 8000 on the computer.

```yaml title="compose.yaml"
services:
  apprise:
    image: caronc/apprise:latest
    ports:
      - "8000:8000"
    environment:
      APPRISE_STATEFUL_MODE: simple
    volumes:
      - ./apprise:/config
```

Save a configuration under the key `tabularr`, from a terminal on the computer that runs Apprise. Each line is a tag, an equals sign, and an Apprise URL, and this one sends to Telegram, with your bot's token and chat ID in place of `BOT_TOKEN` and `CHAT_ID`:

```console title="Save the configuration"
$ curl -X POST http://localhost:8000/add/tabularr \
    -d format=text \
    --data-urlencode "config=media=tgram://[[BOT_TOKEN]]/[[CHAT_ID]]"
```

1. In Tabularr, add a target of the kind Chat and Push and choose Apprise.
2. Put the address Tabularr reaches Apprise at in *Address*, followed by `/notify/tabularr`. That is `http://localhost:8000/notify/tabularr` when Tabularr runs on the same computer outside a container. [Choose the address](../connections/sonarr-radarr-and-lidarr.md#choose-the-address) covers an app in a container, which reaches Apprise the way it reaches Sonarr.
3. Put `media` in *Tag*, and choose *Send Test*.

> [!NOTE]
> **A configuration whose services all carry tags needs the tag.** Without it, the Apprise API sends to no service and answers 424, and the delivery fails at once. Leave *Tag* blank only for a configuration with untagged services.

A title added and a changed file attach the title's poster, and Apprise passes it to each service that takes files. With `APPRISE_ATTACH_SIZE` set to `0`, Apprise passes each message on without it.

## A webhook

A Webhook target posts each event as JSON to any address. Its *Headers* add your own, such as an `Authorization` header, and *Path Rules* rewrite each file path into the one the receiver sees, as an API token's do.

Saved headers stay with the server they were saved for. An address on the same server keeps them, and an address on a different server leaves *Headers* empty until you enter them again.

Each request is signed the Standard Webhooks way, with the target's *Signing Secret*. The receiver checks the `webhook-signature` header against the secret, and skips a `webhook-id` it has seen, because a retry sends the same ID. [The API reference](/api/notifications/events) gives the payloads and the check.

## A script

A *Script* target runs a file from the data folder's `scripts` folder for each event. Put the file there yourself. Tabularr lists the folder and never writes to it.

| Install | The scripts folder |
|---|---|
| Linux package | `/var/lib/tabularr/scripts` |
| Windows | `C:\ProgramData\Tabularr\scripts` |
| Docker or Docker Desktop | `/data/scripts` in the container, which `docker cp notify.sh tabularr:/data/scripts/` copies a file into |
| Rootless Podman | `/data/scripts` in the container, which `podman cp notify.sh tabularr:/data/scripts/` copies a file into |

The script receives the whole event as JSON on standard input, and its key fields as environment variables, such as `TABULARR_EVENT_TYPE`, `TABULARR_EVENT_MESSAGE`, `TABULARR_JOB_ID`, and `TABULARR_FILE_PATH`. A path is left out when its name holds characters that aren't valid text, as [a file from an older computer](/manual/media-table/views#names-that-show-a-question-mark) can. Use `TABULARR_FILE_ID` there.

```sh title="scripts/notify.sh"
#!/bin/sh
# Appends each event's sentence to a file.
echo "$(date) $TABULARR_EVENT_TYPE: $TABULARR_EVENT_MESSAGE" >> [[/srv/notes/tabularr.log]]
```

Change `/srv/notes` to a folder Tabularr's account can write. A container has no such folder, so name one inside it there, such as `/data/notify.log`, or the script fails with exit code 2.

On Linux and in Docker, the file needs `chmod +x` and a first line naming its interpreter, such as `#!/bin/sh`. `docker cp` from Windows makes the file executable. The Docker image has `sh`, `bash`, and `php`, and no Python. On Windows, a script ends in `.cmd`, `.bat`, `.ps1`, or `.exe`.

A script for a container needs Linux line endings, and Notepad can save a new file with Windows ones. Such a script fails and is tried again. This command in PowerShell converts it before you copy it in:

```powershell title="PowerShell"
(Get-Content notify.sh -Raw) -replace "`r`n","`n" | Set-Content -NoNewline notify.sh
```

Exit code 0 counts as delivered. A script that runs past its *Time Limit* is ended. A script that changes on disk switches its target off, and {page:Settings.Status} says so, until you switch it on again.

> [!CAUTION]
> **A script runs as Tabularr's own account.** It can read, change, or delete anything Tabularr can. Put only scripts you trust in the scripts folder.

## When a target does not answer

A delivery that fails is tried again after 1 minute, 5 minutes, 30 minutes, 2 hours, and 6 hours. An answer that says to wait, such as Discord's rate limit, is waited out. A delivery still unsent after 24 hours is dropped, and so is one the receiver refuses outright, such as a `404`.

Each target receives its events in order, so later events wait while one is being retried. When the target answers again, everything waiting goes out at once.

{page:Settings.Status} warns once a target has been failing for over an hour. A *Health Alert* target then tells you, as long as it is a different one.

## See what was sent

Each target's row menu opens *Deliveries*, its latest 50 events with their answer, how long the receiver took, and any error. A target holds at most 1,000 waiting events. Past that, new ones are dropped and the *Events* page says how many.

An uptime monitor still has a job. When Tabularr itself stops, it sends nothing, so watch it as [Uptime monitors](uptime-monitors.md) says.
