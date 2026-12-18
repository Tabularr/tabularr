---
title: Triggers from other apps
description: A trigger runs one task on each file Sonarr, Radarr, Lidarr, or Bazarr hands over, as soon as it arrives and with nothing to start by hand.
order: 4
where:
  - Settings → Triggers
  - Settings → Task Presets
covers:
  - page:Settings.Triggers
  - page:Settings.TaskPresets
  - page:Settings.Security
  - page:Settings.General
  - route:/triggers
  - src/Web/Views/pages/settings/triggers.php
  - src/Web/Views/partials/settings/triggers/wizard-modal.php
  - src/Web/Views/partials/settings/triggers/wizard-path-mappings.php
  - src/Web/Views/partials/settings/triggers/trigger-list.php
  - src/Web/Views/partials/settings/triggers/activity.php
  - web/assets/js/app/trigger-wizard.js
  - src/Web/Controllers/TriggerController.php
  - src/Web/Controllers/TriggerHookController.php
  - src/Connections/Servarr/ServarrWebhookReader.php
  - src/Connections/Servarr/ServarrWebhookSetup.php
  - src/Web/Setup/SetupTriggers.php
  - src/Web/Setup/SetupWebhookPortMove.php
  - src/Web/Setup/SetupWebhookPortHealthCheck.php
  - src/Web/Views/partials/setup/automation.php
  - setting:server.app_address
  - src/Tasks/Triggers/TriggerOutcome.php
  - setting:tasks_outside_libraries
  - task:eb7dd9e5
  - task:82dce7a0
help:
  - dialog:trigger-wizard#add-the-trigger
  - dialog:trigger-activity#see-what-each-request-did
  - subject:triggers-from-other-apps#what-a-trigger-does
---

## What a trigger does

A trigger is a web address that starts one task with your chosen options. Sonarr, Radarr, and Lidarr call it after each import, so a new episode has its subtitles cleaned or its tracks fixed before you sit down to watch. Bazarr calls it after each subtitle it downloads.

Each trigger holds four things:

- The calling app.
- The task it starts.
- The task presets it runs with.
- The API token that may call it.

The calling app knows only the address and the token, so it cannot change the task or its options, and a token fires only its own triggers.

| Calling app | Runs the task on |
|---|---|
| Sonarr, Radarr | Each episode or movie file it imports, upgrades, or renames |
| Lidarr | Each track file it imports, upgrades, or renames |
| Bazarr | Each subtitle it downloads, or the folder it wrote to |
| A script, through a *Custom Webhook* or a *Custom Command* | The files and folders it names, or every library when it sends `runAll=true` |

A trigger's run reads its files from the disk, so it finds a file Tabularr has not scanned yet, even when it runs on a whole folder.

A trigger that runs {task:bb3ab062} while another scan runs adds its file to the scan that waits, rather than queueing one of its own. A hundred imports during a long first scan leave one waiting scan, and each request's *Activity* link opens that one. A file the waiting scan already covers, such as one in a library it scans whole, adds nothing.

A script has to ask for one or the other. A request that names no file and does not send `runAll=true` is refused, so a script whose path came out empty never runs the task over every library by mistake.

Save the options first as a task preset on {page:Settings.TaskPresets}, such as *Clean Subtitle Files* with your own cleaning rules. With no preset, the task runs with its defaults.

## Add the trigger

Open {page:Settings.Triggers} and choose *Add Trigger*. Choose what fires it on one of three cards, *Media managers*, *Subtitles*, or *Custom*, which is for a script or another app, and then choose the calling app. The wizard then takes three steps. {page:Setup} can also add a trigger for each Sonarr, Radarr, Lidarr, and Bazarr you connected, as [Let Setup add it for you](#let-setup-add-it-for-you) says.

1. On *Trigger*, choose the *Task* and its *Preset*. The *Name* follows the calling app and the task, such as Sonarr: *Clean Subtitle Files*, until you type your own. When you edit a trigger that still has the name Tabularr gave it and choose another task, the name follows the new task too. When an update of Tabularr gives the task a new name, a trigger that still has the name Tabularr gave it takes the new name too. The list leaves out the tasks that need a person to look at each file first, such as {task:e4fe9391}, and the tasks that undo something you did, because a trigger runs its task on every new file unattended. It also leaves out the tasks that always work on the same things and not on the new file, such as {task:ea85805a}, which works on every title, and {task:eaed39c0}, which works on every media server, because every call would do all of their work again.
2. On *Access*, choose the *Token* the calling app sends, or *Create Token* to make one for it. The wizard offers only tokens that may fire a trigger.
3. On *Set up*, the wizard saves the trigger and shows what to paste into the other app. For Sonarr, Radarr, or Lidarr with a connection on {page:Settings.Connections}, it also asks that app whether it reaches Tabularr, and offers to add the webhook for you, as [Let Tabularr add the webhook](#let-tabularr-add-the-webhook) says.

![The Set up step of a Sonarr trigger](shot:trigger-setup "The Set up step: the URL and the password to paste into Sonarr, each with its copy button."){.narrow}

> [!NOTE]
> **A new token's path mappings are set when you create it.** When Sonarr runs in a container and reports `/tv` where this machine sees `/media/Series`, add the pair under *Path Mappings* before you choose *Create Token*. A path that falls in no library is refused, unless {setting:tasks_outside_libraries} on {page:Settings.General} allows it.

### Check the address in the URL

The *Webhook URL* starts with *Tabularr Address* from {page:Settings.General} when it is set, and otherwise with the address your browser opened Tabularr at, such as `http://localhost:7676`. Sonarr calls that address itself, so it must be one Sonarr reaches Tabularr at. When Sonarr runs in a container or on another computer, set *Tabularr Address* to the right address, or replace the start of the URL with it before you paste it, and keep everything from `/hooks` on.

With a Sonarr connection, the *Set up* step asks Sonarr to send its test message to that address, which changes nothing in Sonarr, and says beside *Done* whether it reached Tabularr. When it got no answer, or reached a server that is not Tabularr, set *Tabularr Address* on {page:Settings.General} to an address Sonarr reaches, open the trigger again, and choose *Check Again*. With several Sonarr connections, the step names each one. Without a connection, the step says that Tabularr cannot check, and the address is yours to check.

| Sonarr runs | Start of the URL |
|---|---|
| On the computer that runs Tabularr, not in a container | `http://localhost:7676` |
| On another computer, or in Docker | The address of the computer that runs Tabularr, such as `http://192.168.1.20:7676` |
| In rootless Podman, on the computer that runs Tabularr | `http://host.containers.internal:7676` |
| In the same Compose file as Tabularr's container | `http://tabularr:7676`, Tabularr's service name |

A name in the last two rows, `host.containers.internal` or the service name, works with nothing to add, because Sonarr sends the token with every call and Tabularr answers a valid token under any name.

Inside a container, `localhost` is the container itself, so a URL that starts with `http://localhost` fails from there. [Choose the address](../monitoring/uptime-monitors.md#choose-the-address) lists every case, Docker Desktop and host networking included, and [The computer's address](../monitoring/uptime-monitors.md#the-computers-address) says how to find it.

## Set it up in Sonarr or Radarr

In Sonarr or Radarr, open *Settings → Connect*, choose the plus button, and choose Webhook.

1. Enable *On File Import* and *On File Upgrade*. For a trigger that runs {task:bb3ab062} or another library scan, enable *On Rename* too, so the scan finds a renamed file under its new name. A new Webhook starts with every event checked, and each one left on adds rows to the trigger's *Activity*, so uncheck the others.
2. Set *Method* to `POST` and paste the *Webhook URL* from the wizard, with the address [checked](#check-the-address-in-the-url).
3. Set *Username* to `token` and *Password* to the token the wizard shows.
4. Choose *Test*, then *Save*.

Sonarr's Test runs nothing. The trigger only checks that its task and presets still exist, and Sonarr reports a failure when one was deleted.

A rename moves a file that the library already holds, so a trigger that runs any other task starts nothing on a rename. When a webhook added earlier still has *On Rename* checked, the trigger's *Activity* says that the rename started nothing, and you can uncheck *On Rename* in that webhook.

### Let Tabularr add the webhook

With a Sonarr connection on {page:Settings.Connections}, the *Set up* step has *Add to Sonarr* above the steps, and you can choose it instead of following them. Tabularr adds a webhook named *Tabularr:* and the trigger's name without naming Sonarr, Radarr, or Lidarr again, such as "Tabularr: Clean Subtitle Files" for the trigger Sonarr: *Clean Subtitle Files*. The webhook has the URL, the events the steps name, and the trigger's token, and Tabularr leaves *On Episode File Delete* unchecked. When you choose *Add to Sonarr* again for a webhook that Tabularr added under an earlier name, Tabularr gives it the new name and the events the steps name, so the trigger keeps one webhook. Sonarr's own test of a webhook sends the token to its address, so Tabularr first asks Sonarr to send a test with a check code, and hands over the token only when this Tabularr answered it. The line beside *Done* says whether the webhook was added and Sonarr reached Tabularr, or why not, and when another server answers at the address, Sonarr gets no token. When Sonarr cannot reach the address, set *Tabularr Address* on {page:Settings.General}, then choose *Try Again*. With several Sonarr connections, a check box names each one, and the webhook goes to each one that is checked. The step shows a webhook that Tabularr added as added when you open the trigger again.

Each trigger gets a webhook of its own, so Tabularr never changes the webhook named *Tabularr* that *Setup* added. When Sonarr already holds a webhook of that name for another trigger, or one that Tabularr did not add, Tabularr changes nothing and says so, so rename the trigger, or rename or remove that webhook in Sonarr. Radarr and Lidarr work the same way.

An upgrade runs the task on the new file. It also starts {task:82dce7a0}, which moves to the trash what earlier tasks wrote for the file the upgrade replaced.

### Repair a moved title

Check *On Episode File Delete* in Sonarr, or *On Movie File Delete* in Radarr, as well. When either app moves a title folder and then reports its files missing while they are still on disk, the trigger starts {task:eb7dd9e5} for that title about 15 seconds later, and Tabularr finds its files again. A title whose files are still being copied waits until the copy has finished, for up to 12 hours, as {setting:tasks.default_check_file_use} says, and a report for a title that already waits joins the run that waits for it rather than start another. The trigger's answer to Sonarr or Radarr then says when that run looks again, in `startsInSeconds`, rather than the 15 seconds a new run waits, and leaves the field out while that run is already running. Neither app reads the answer, so this matters only to a script that sends the same report. A file that is truly gone starts nothing. This is separate from the trigger's task, and one trigger per app is enough.

## Set it up in Lidarr

Lidarr takes the same Webhook, under *Settings → Connect*, with the same URL, *Username*, and *Password*. Enable *On Release Import* and *On Upgrade*, and *On Rename* too for a trigger that runs {task:bb3ab062} or another library scan.

## Set it up in Bazarr

Bazarr calls the trigger through its external webhook, on every system. The webhook needs Bazarr 1.5.4 or later. An older Bazarr has none, so update it first. [Bazarr](bazarr.md) says what each release runs the task on.

In Bazarr 1.6.1 and later, open Settings → Application → General and find Incoming Webhooks. Bazarr 1.5.4 to 1.6.0 keep it under External Integrations on *Settings → General*.

1. Enable the external webhook and paste the URL from the wizard, with the address [checked](#check-the-address-in-the-url) and nothing added after it. Bazarr adds its own query.
2. Set *Username* to `token` and *Password* to the token the wizard shows.
3. Save the settings, then choose Test.

Bazarr's Test reads the saved settings, so a test before *Save* checks the old values, or nothing on a first setup.

With a [Bazarr connection](bazarr.md#add-the-connection), you can skip these steps: the wizard's last step has *Set in Bazarr*, which saves the URL, the username, and the token in Bazarr for you. It first sends a check message to the address at the start of the URL, and saves nothing when that message does not reach this Tabularr.

Bazarr keeps one webhook, so deleting a Bazarr trigger leaves that webhook in Bazarr, and the message after the deletion says so. Clear the webhook in Bazarr, in the same place you set it, or point it at another trigger.

## Set up a script or another app

An app that can send a web request of its own takes a *Custom Webhook*. The wizard shows the address, the header that carries the token, and how to name the files.

An app or a script that runs a command takes a *Custom Command*. Choose the *Command Format* of the machine it runs on, *Linux or macOS* or *Windows*, and type in *Path Variable* the name of the environment variable the calling app puts the path in. Copy the whole command the wizard shows, and change nothing in it but the address, which [Check the address in the URL](#check-the-address-in-the-url) covers.

```text title="The shape of the Linux or macOS command"
sh -c 'curl -fsS -X POST "http://[[tabularr]]:7676/hooks/triggers/5be08c21d9f84a7a8e0f3c6d2b1a9e47/custom-command-clean-subtitle-files" -H "Authorization: Bearer YOUR_TOKEN" --data-urlencode "targetPaths[]=$TABULARR_PATH"'
```

The command reads the path from the variable when it runs, so it works with every character a file name can hold.

> [!CAUTION]
> **Add no placeholder of the calling app to the command.** The variable is the only way a path reaches it. An app that cannot set a variable takes a *Custom Webhook*, or a script of your own that sets it.

<!-- fold What is an environment variable, and how does a script set one? -->

An environment variable is a named value that a program hands to the programs it starts. Many apps that run a command or a script put the file's path in one and list its name in their documentation.

A script sets one itself, with a line before the command.

<!-- /fold -->

A variable that is not set sends an empty path, and the trigger refuses the request and starts nothing.

### Run the command from a script

An app that hands the path to a script as an argument takes a short script, which puts the argument in the variable.

On Linux or macOS, save these lines and the wizard's command under them as a file. Run `chmod +x tabularr.sh` once so that the file may be run, and have the calling app run it with the path as its argument:

```sh title="tabularr.sh"
#!/bin/sh
export TABULARR_PATH="$1"
```

On Windows, save this line and the wizard's command under it as a PowerShell script, such as `C:\Scripts\tabularr.ps1`:

```powershell title="tabularr.ps1"
$env:TABULARR_PATH = $args[0]
```

Have the calling app run this, with the path as one more argument after it:

```text title="What the Windows app runs"
powershell.exe -NoProfile -ExecutionPolicy Bypass -File C:\Scripts\tabularr.ps1
```

Keep `-File`, because with it PowerShell takes the path as it is. Windows runs no script of its own accord, and `-ExecutionPolicy Bypass` lets this one run.

### Check the token by hand

*PowerShell Prompt* is a third format, for checking the token and the task by hand at a PowerShell prompt. It asks for a path and takes no variable, and a source cannot run it.

## Let Setup add it for you

{page:Setup}'s *Automation* step adds a trigger for each Sonarr, Radarr, Lidarr, and Bazarr you connected, and writes the webhook into each app for you. On a first run every app is checked, so uncheck one before you save to leave it as it is. The boxes *Setup* checks wait for *Save and Continue*, so leaving the step another way adds no webhook. It runs {task:bb3ab062} on each file the media manager hands over, so a new episode shows up as soon as Sonarr has imported it.

1. Check *Tabularr Address*, the address at which your apps call Tabularr. The step fills in the address your browser used. When an app runs in a container or on another computer, use the address of the computer that runs Tabularr, as [Check the address in the URL](#check-the-address-in-the-url) says.
2. Choose the check button beside it. Each app sends Tabularr a test message, the way its own Test button does, and the step names each app that reached Tabularr and why another did not. The check adds nothing to the media managers.
3. Open the list of what *Setup* adds under each app to read what the save writes, then save the step.

The save creates an API token and a trigger named after the connection, such as Sonarr: *Library Scan*, and adds a Webhook connection named Tabularr in the media manager. That connection posts to the trigger's URL, sends the token as its password, and has *On File Import*, *On File Upgrade*, and *On Rename* checked, or *On Release Import*, *On Upgrade*, and *On Rename* in Lidarr. Setup leaves *On Episode File Delete* and *On Movie File Delete* unchecked, so check it yourself in Sonarr or Radarr for [Repair a moved title](#repair-a-moved-title).

When Sonarr, Radarr, or Lidarr already has a trigger, because you saved the step before or made the trigger yourself under the name *Setup* gives it, the save keeps that trigger and the task it runs. The list of what *Setup* adds under that media manager then names the trigger's task, such as *Scan & Update*, and not *Library Scan*.

<!-- fold Why is the token the password, and not in the URL? -->

Sonarr sends the username and password with every call in a request header, which Tabularr reads as the token. A web address is written into logs and history along the way, so a token in it would leak with them. The URL holds only the trigger's ID and name.

<!-- /fold -->

*Use a Different Address for Each App* gives each app an address of its own, for an app that reaches Tabularr by another route, such as Radarr in a Docker network. Each app's webhook calls its own address, and *Tabularr Address* stays the one Tabularr's links use.

Tabularr asks each checked app in the background after the save. Each app sends Tabularr a test message before it saves a webhook, and Tabularr waits up to 40 seconds for each app. Meanwhile the button reads *Waiting for* and the names of the apps Tabularr is still asking, and a list at the top of the *Automation* step shows each app's result as soon as that app answers or the wait ends. Once every app has saved its webhook, the next step opens by itself. When an app could not save it, the step stays open, a message names that app and the reason, and the button works again, so you can fix it and press the button once more, or choose *Skip*. *Skip* also leaves while Tabularr is still asking, and leaving the step or the page does not stop it, so the list shows the results when you open the step again. While Tabularr still asks an app, saving the step again changes nothing and says so.

Saving the step again changes nothing in an app whose webhook already calls its trigger at the same address. When the address changed, the save writes the webhook again with a new token and revokes the old one. Every event you checked in the media manager yourself, such as *On Episode File Delete*, stays checked. Setup remembers which connection each trigger is for, so renaming the connection or the trigger changes nothing here. When the media manager cannot reach Tabularr at the address, the save sends it no token, saves nothing, and the step says why, because the media manager's own test of a webhook would carry the token to whatever answers there.

For Bazarr, the save writes the trigger's address into Bazarr's one webhook, with `token` as the username and the token as the password. A webhook that already calls a trigger of Tabularr keeps calling it, with that trigger's task. When the webhook calls something else, such as Autopulse, the step asks in a dialog before it replaces that address, and leaves it as it is when you answer *Cancel*. Bazarr sends no test message to an address it has not saved, so the check button leaves Bazarr out. Instead, before the save writes Bazarr's webhook, Tabularr sends a check message to the address itself, and when that message does not reach this Tabularr, the save sends Bazarr no token, changes nothing in Bazarr, and the step says why.

Unchecking an app that is set up switches its trigger off and leaves the webhook in the media manager, so checking it again is all it takes. Setup never rewrites a webhook it did not add. When the media manager already holds one named Tabularr that calls something else, the save says so, and you rename or remove that one in the media manager first. An app that does not answer when the step opens is left as it is. When you gave the trigger that *Setup* added a task that a trigger cannot start, the save names the trigger and the reason and leaves it off, and you change its task on {page:Settings.Triggers} before you save the step again.

### After you change Tabularr's port

A webhook keeps the port it was written with, so after you change `server.port` each app still calls the old port. {page:Settings.Status} then shows *Webhooks may still call the old port* with an *Update Webhooks* button. It asks each app for the webhook named Tabularr that *Setup* added, and moves it to the new port on the same host, with a new token. It changes no other webhook, so one you added yourself keeps its address. When an app does not answer, the note under *Health* names it and the button stays, so choose it again once that app is up. The item then names only the apps whose webhook is still to move, and the next click asks only those.

While the apps answer, the button reads *Updating Webhooks…* and cannot be clicked, and the item says which apps Tabularr is asking. Each app sends a test message to the new port before it saves a webhook, and Tabularr waits up to 40 seconds for each app. Tabularr asks every app at the same time in the background, so the click ends at once, and the item shows each app's result as soon as that app answers or its wait ends. Leaving the page does not stop the move, and the item shows the results when you come back. A second click, or the same button in another browser tab, moves nothing while a move runs, and a page you reload during the move shows it at work.

When a firewall on the computer that runs Tabularr does not allow the new port, the apps' test messages get no answer and no app saves its webhook. The note then names each app and the port, and says that a firewall is the likely cause. Allow the port, and choose *Update Webhooks* again. On Windows the note adds that the Windows Firewall rule named Tabularr may still allow only the old port: running the Tabularr installer again moves the rule to the new port, or an administrator runs the command the note gives. Sonarr and Radarr can take up to two minutes to give up a test that a firewall held, and a click in that time can still report a timeout for one of them, so wait a moment and choose the button once more.

An app whose connection is turned off on {page:Settings.Connections} is not asked, so its webhook keeps the old port. The item stays and names that app until you turn its connection on and choose *Update Webhooks* again. While only such apps are left, the item has no button, and it offers *Update Webhooks* again once one of them is turned on. Removing the connection of an app Tabularr no longer uses ends the item.

An app that saves its webhook after the 40 seconds Tabularr waits, as a slow Sonarr can, is named as not answering, and its webhook may already name the new port with a token Tabularr took back. The next *Update Webhooks*, or the next save of the *Automation* step in {page:Setup}, writes that app's webhook again with a new token, whatever port it already names.

## See what each request did

Each trigger's row shows its *Last Request*, and its menu's *Activity* lists the newest requests it received, with the event the calling app named and the number of paths.

| Outcome | Means |
|---|---|
| *Accepted* | The task is queued, to start now or after a short wait |
| *Skipped* | The task is already running for that path, or another soft reason the detail names |
| *Ignored* | Nothing ran, for one of the reasons listed below the table, and the detail says which |
| *Test* | The calling app's Test button, and nothing ran |
| *Rejected* | The request was refused, and the detail says why, such as a path outside every library |

A request is *Ignored* for one of these reasons:

- The request carried no file to run on, such as a deleted subtitle.
- The trigger is switched off.
- The trigger's preset would change the video again at each call.

The link beside an accepted request opens the task's run in the {page:Tasks}. A rejected request also adds a row on {page:Settings.Events}, and so does a request ignored because the trigger's preset would change the video again at each call, which [A trigger whose preset would change the video again at each call](/manual/settings/triggers#a-trigger-whose-preset-would-change-the-video-again-at-each-call) lists. A request whose token is missing, deleted, revoked, or expired is rejected too, and *Activity* shows the newest one with the reason. When an app's calls keep being refused, {page:Settings.Status} and the top bar's badge say which trigger it is and what to do.

A trigger whose token was revoked, expired, or deleted, or may no longer fire triggers, says in its row that it needs a token. Edit it and choose another token on the *Access* step, and paste the new password into the other app.

After you install Tabularr again on a machine that had it before, Sonarr and Radarr may still hold the webhooks of the earlier installation. Their calls are refused, and each one's row on {page:Settings.Events} says that another app still calls a trigger of an earlier installation. In Sonarr or Radarr, open *Settings*, then *Connect*, and delete those webhooks. Keep the one named *Tabularr*, which *Setup* added for this installation.

---

## Switch a trigger off

The *Enabled* switch in the trigger's row stops it starting tasks. The calling app still gets an answer that says the request was ignored, so it does not retry or mark its webhook as failed. *Delete* in the row's menu removes the trigger and its activity, and the calling app's next request fails. It also removes from Sonarr, Radarr, or Lidarr each webhook that Tabularr added for the trigger, and says so. When that app does not answer, the trigger is deleted all the same, and the message says that the webhook is still there and that you remove it under *Settings → Connect* in that app.
