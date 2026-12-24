---
title: Add Streaming Service Tags
description: Add Streaming Service Tags tags a title in Sonarr or Radarr with the streaming service in its file names, so a release profile can keep later downloads to the same service.
order: 2
covers:
  - task:ae01d58d
  - src/Tasks/User/Manage/AddStreamingServiceTags.php
help:
  - task:ae01d58d
---

## When to use it

Use it when a show should keep coming from one streaming service, such as Disney+ or Netflix, so its episodes match. A tag on the title in Sonarr or Radarr does nothing by itself. A release profile or a custom format that looks for the tag does the keeping. {task:9c14f09e} adds a tag and the release profile together. {task:5184af5c} tags the release group.

## What it does

The same episode from two streaming services differs in its picture, its audio tracks, and its subtitles. The task reads the streaming service from a file's name and adds its code as a tag on the title in Sonarr or Radarr. A release profile or custom format that scores the tag then prefers that service for the rest of the title.

| File | Tag added to the title |
|---|---|
| `Andor (2022) - S01E01 - Kassa [DSNP WEBDL-1080p][EAC3 5.1][h264]-GRP.mkv` | `dsnp` |

## How it works

<!-- task:summary ae01d58d -->

1. It finds the Sonarr or Radarr connection whose root folder holds the file, and reads the title's tags. When Sonarr or Radarr does not answer, the file fails with "The media manager did not answer when Tabularr asked for the tags of this title", and so do the title's other files in the run, without asking again, so the next run tags them.
2. A title with the *Opt-Out Tag* is skipped.
3. With *Remove Duplicate Service Tags* on, a title with two or more tags from *Streaming Services to Tag* keeps the one listed first and loses the rest.
4. It reads the streaming service from the file's name.
5. A service in *Streaming Services to Tag* becomes its code in lower case. A title that already has another tag from the list keeps that one and gets no second.
6. It sends each change to Sonarr or Radarr, which creates the tag when it does not exist yet. A dry run sends nothing, and counts a tag it would add to a title once, so the title's other files read as already tagged, as they do in a real run.

The task monitor lists the tags added, removed, and kept on each title, and a dry run says how many duplicate tags it would remove.

### Undo

The task changes no file and keeps no list of its tags. To take a tag off, remove it in the title's edit dialog in Sonarr or Radarr.

## What it needs

<!-- task:needs ae01d58d -->

It needs a Sonarr or Radarr connection with a root folder that holds the title, and the title added there. The streaming service comes from the file name, so the name has to contain it, as Sonarr and Radarr write it with `{Custom Formats}` or `{Quality Full}`.

## Options

<!-- task:options ae01d58d -->

### Streaming Services to Tag

Only the services you list become tags, so a title is never tagged for a service you did not choose. The list starts empty, and the task refuses to start until it holds something.

### Opt-Out Tag

The default, `dont-auto-tag`, lets you exclude a title from Sonarr or Radarr itself, by giving it that tag there. Leave it blank to tag every title.

### Remove Duplicate Service Tags

A title that carries the tags of two services can match two release profiles that each prefer a different service, so its downloads keep switching between them. With this option on, a title keeps only the first of the listed streaming service tags it carries, in the order of *Streaming Services to Tag*. If `NF` and `AMZN` are listed in that order and a title carries both tags, `amzn` is removed. The option starts off, because it removes tags, which a person may have set by hand.

## What it skips

<!-- task:skips ae01d58d -->

A title whose tags are already right is listed as unchanged, with its tags.

## What overrides it

<!-- task:overrides ae01d58d -->

*Skip Processed Files* starts off, and by default the run reads only video files. The task works well from a [trigger](/guides/connections/triggers-from-sonarr-and-radarr) on Sonarr's or Radarr's import, which runs it for each new file.

## Pitfalls and quirks

### A title tagged for one service stays with it

A title with a tag from *Streaming Services to Tag* gets no other service's tag, even when every later episode comes from another service. Remove the old tag in Sonarr or Radarr so the task can tag the new service. *Remove Duplicate Service Tags* does not do this for you, because it keeps the service listed first, not the newest one.

## Examples

*Streaming Services to Tag* holds `AMZN`, `DSNP`, and `NF`.

| File | Tags on the title before | Result |
|---|---|---|
| `Andor (2022) - S01E01 - Kassa [DSNP WEBDL-1080p][EAC3 5.1][h264]-GRP.mkv` | none | Added `dsnp` |
| `The Boys (2019) - S04E01 - Department of Dirty Tricks [AMZN WEBDL-1080p][EAC3 5.1][h264]-GROUP.mkv` | `nf` | Kept `nf` |
| `Wednesday (2022) - S01E01 - Wednesday's Child Is Full of Woe [NF WEBDL-1080p][EAC3 5.1][h264]-GRP.mkv` | `dont-auto-tag` | Skipped: The title has the opt-out tag dont-auto-tag |
