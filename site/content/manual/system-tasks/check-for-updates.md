---
title: Check for Updates
description: Check for Updates reads the release feed and records whether a newer version exists. It downloads and installs nothing.
order: 55
covers:
  - task:67c2f357
  - src/Tasks/System/UpdateCheckSystemTask.php
help:
  - task:67c2f357
---

## When to use it

It runs by itself every day at 06:00. Press *Check Now* on {page:Settings.Status} when you know a new release is out.

## What it does

It asks the release feed whether a newer version of Tabularr is out, and the update card on {page:Settings.Status} shows the answer. When a newer version is out, the badge in the top bar also shows a reminder on every page, and the card shows the *Install Update* button where your installation can update itself, which {task:a41edb3f} describes, or the commands that update it. When a version you would skip asks you to do something before you update, the card lists it above the button. It runs as a task rather than from the page, because waiting on the feed while the page loads would freeze every other tab of Tabularr in that browser.

## How it works

<!-- task:summary 67c2f357 -->

1. It reads the release feed and checks its signature. A feed that is unsigned, altered, or older than one already seen is refused, and nothing in it counts.
2. It finds the newest release on the update channel you chose.
3. It records what it found for the card on {page:Settings.Status}. A release the feed no longer lists is forgotten.

### Undo

It changes no file, so there is nothing to undo.

## What it needs

<!-- task:needs 67c2f357 -->

It needs an update feed and a network connection to it. A packaged install follows the website's feed, while a copy run from source follows none until `updates.feed_url` names one. [Privacy](../reference/privacy.md) says what the request sends.

## Options

<!-- task:options 67c2f357 -->

Its one option is the time limit.

## What it skips

<!-- task:skips 67c2f357 -->

With no feed to ask, it says so and ends as completed.

## What overrides it

<!-- task:overrides 67c2f357 -->

*Check Now* works even with the schedule off, because you asked. {page:Settings.SystemSchedules} turns the daily check on or off. With `updates.feed_url` set to `off` in `config.json` there is no feed to ask, so *Check Now* finds nothing either.

## Pitfalls and quirks

### Only Check Now turns red

When the feed cannot be read or is refused, a run you started with *Check Now* fails. A scheduled run completes and gives the reason, because it tries again the next day. Either way, the card shows the reason.

## Examples

The lines a run can close with.

| Result | Closing line |
|---|---|
| No feed to ask | No update feed is configured, so there is nothing to check. |
| A newer release | Update available: 0.2.0 (this installation runs 0.1.0). |
| Nothing newer | 0.1.0 is the newest release on the beta channel. |
| A build newer than every release | 0.2.0.24000-beta is newer than 0.1.0, the newest release on the beta channel. |
| Nothing on the channel | The update feed lists no release on the beta channel. |
