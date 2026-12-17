---
title: Notifications
description: Notifications lists every place Tabularr sends its events to, such as Discord, ntfy, Apprise, a webhook, or a script, with the events each one takes and whether it was reached.
order: 19
where:
  - Settings → Notifications
covers:
  - page:Settings.Notifications
  - src/Web/Views/pages/settings/notifications.php
  - src/Web/Views/partials/settings/notifications
  - web/assets/js/app/settings-notifications.js
help:
  - page:Settings.Notifications
---

Come here to be told when a task fails, a scan adds a title, a health problem appears, or a new release is out, without keeping Tabularr open. [Notifications](../../guides/monitoring/notifications.md) shows each kind of target with an example.

## Targets

A target receives the events it subscribes to, narrowed by its conditions, as each one happens. *Refresh* reads the list again, and only what changed is redrawn, so a menu you opened stays open.

| Column | Shows |
|---|---|
| *Target* | The target's name beside the service's logo or the kind's icon, and below it why it can't send, if something is wrong |
| *Type* | The service, or the kind of target |
| *Events* | The events it receives |
| *Latest Delivery* | When the newest event was sent, and whether it was accepted |
| *Enabled* | A switch that pauses the target. A paused target receives nothing. |

The menu at the end of a row edits the target, opens *Deliveries*, sends a test, and deletes it.

A right click on a target's row opens the menu at the end of the row at the mouse, with the same items. The Menu key or Shift+F10 on a control of the row opens it under the row, and Escape closes it and returns to the control.

## Add Target

*Add Target* asks for the kind, a *Webhook*, a chat or push service, or a *Script*, then for its address and the *Events* it receives. Each event can be narrowed down, such as to some libraries or to a minimum severity. With no media server connected, *Media Server Shows the Wrong Episode* says “Needs a media server” and cannot be checked, because no event of it would come. Which files it counts is set by the *Media Server Matching* switches of [Title Matching](metadata.md#title-matching) on {page:Settings.Metadata}. *Send Test* sends a test at once and shows the answer. [Add a target](../../guides/monitoring/notifications.md#add-a-target) describes each field.

{setting:server.app_address} on {page:Settings.General} lets a chat or push message link back to the task run, {page:Settings.Status}, or the library.

## Deliveries

*Deliveries* lists a target's newest 50 events.

| Column | Shows |
|---|---|
| *Raised* | When the event happened |
| *Event* | The kind of event |
| *State* | *Waiting*, *Sending*, *Delivered*, or *Failed* |
| *Status* | The receiver's answer |
| *Duration* | How long the receiver took |
| *Detail* | The error, when there was one |

## Pitfalls

### A target stopped receiving

A delivery that fails is tried again after 1 minute, 5 minutes, 30 minutes, 2 hours, and 6 hours, and later events wait behind it. One still unsent after 24 hours, or one the receiver flatly refuses, is dropped. {page:Settings.Status} warns once a target has been failing for over an hour.

### A script target switched itself off

The script file changed, so Tabularr switched the target off until you check the new version. {page:Settings.Status} names it. Switch the target back on to send to it again.
