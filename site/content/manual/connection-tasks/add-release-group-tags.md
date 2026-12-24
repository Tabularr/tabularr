---
title: Add Release Group Tags
description: Add Release Group Tags tags a title in Sonarr or Radarr with the release group Sonarr or Radarr records for its files, so a release profile you add there can keep later downloads to the same group.
order: 1
covers:
  - task:5184af5c
  - src/Tasks/User/Manage/AddReleaseGroupTags.php
  - src/Tasks/User/Manage/AbstractFilenameTagTask.php
  - src/MediaManager/Repositories/MediaManagerReleaseGroupRepository.php
  - src/Web/ValueCatalogs/ReleaseGroupCatalogProvider.php
help:
  - task:5184af5c
---

## When to use it

Use it when a show should keep coming from one release group, so its episodes match, and you want to make the release profile yourself, or when another program reads the tag. {task:9c14f09e} adds a tag and the release profile together. {task:ae01d58d} tags the streaming service.

## What it does

A season grabbed from three groups has three encodes, three subtitle styles, and three intros. Sonarr picks each episode's release on its own merits and has no preference for the group the season started with.

The task reads the release group Sonarr or Radarr records for a file and adds it as a tag on the title there, such as the tag `-mark` for the group MARK.

### A tag locks nothing by itself

The tag only marks the title. Sonarr and Radarr keep downloading from any group until you add a release profile that requires the group for that tag. To keep a title to the group MARK:

1. In Sonarr, open the "Settings" page, then the "Profiles" tab, and click the plus button in the "Release Profiles" section.
2. In "Must Contain", type the group as release names write it, with its hyphen, such as `-MARK`.
3. In "Tags", pick the tag this task added, such as `-mark`, and save the profile.

Every title that carries the tag `-mark` then downloads only releases whose names contain `-MARK`. A title without the tag is not affected. Radarr has the same "Release Profiles" section in the same place. This task does not write the release profile for you, so you add one profile for each group you list. {task:9c14f09e} does both.

<!-- fold What is a release profile? -->
A release profile is a rule in Sonarr or Radarr about which releases a title may download. "Must Contain" lists words a release name has to hold, and "Tags" limits the rule to the titles that carry one of the tags, so one profile can lock many titles to one group while other titles download as before.
<!-- /fold -->

## How it works

<!-- task:summary 5184af5c -->

1. It finds the Sonarr or Radarr connection whose root folder holds the file, and reads the title's tags. When Sonarr or Radarr does not answer, the file fails with "The media manager did not answer when Tabularr asked for the tags of this title", and so do the title's other files in the run, without asking again, so the next run tags them.
2. A title with the *Opt-Out Tag* is skipped.
3. With *Remove Duplicate Group Tags* on, a title with two or more tags from *Release Groups to Tag* keeps the one listed first and loses the rest.
4. It reads the release group Sonarr or Radarr recorded for the file, which a library scan keeps. When Tabularr holds no group for the file yet, as for a file Sonarr imported a second before its trigger started the run, the task asks Sonarr or Radarr for the title's files, in one request for each title in the run, and takes the group from there. The file name is not read, because a group read from a name can be wrong, and a file Sonarr or Radarr does not track belongs to no title it could tag. Such a file reads "Sonarr records no release group for this file". When Sonarr or Radarr does not answer, because it is stopped or the request failed, the file fails with "The media manager did not answer when Tabularr asked for the release group of this file", so the next run tags it.
5. A group in *Release Groups to Tag* becomes the tag `-group`, in lower case. A title that already has another tag from the list keeps that one and gets no second.
6. It sends each change to Sonarr or Radarr, which creates any tag that does not exist yet. A dry run sends nothing, and counts a tag it would add to a title once, so the title's other files read as already tagged, as they do in a real run.

The task monitor lists the tags added, removed, and kept on each title.

### Undo

The task changes no file and keeps no list of its tags. To take a tag off, remove it in the title's edit dialog in Sonarr or Radarr.

## What it needs

<!-- task:needs 5184af5c -->

It needs a Sonarr or Radarr connection with a root folder that holds the title, and the title added there. The release group comes from Sonarr's or Radarr's record of the file, which the task asks Sonarr or Radarr for when no library scan has read the title since the file arrived.

## Options

<!-- task:options 5184af5c -->

### Release Groups to Tag

Only the groups you list become tags, so a title is never tagged for a group you did not choose. When you click the box, it offers the release groups Sonarr and Radarr record for your library in alphabetical order, and typing narrows the list. A group you type that is not offered works too. The list starts empty, and the task refuses to start until it holds something. A group without a leading hyphen gets one, which keeps group tags apart from streaming service tags in Sonarr's tag list.

### Opt-Out Tag

The default, `dont-auto-tag`, lets you exclude a title from Sonarr or Radarr itself, by giving it that tag there. Leave it blank to tag every title.

### Remove Duplicate Group Tags

A title locked to two groups by two release profiles can download from neither, because no release name holds both groups. With this option on, a title keeps only the first of the listed release group tags it carries, in the order of *Release Groups to Tag*. If `MARK` and `GROUP` are listed in that order and a title carries both tags, `-group` is removed. The option starts off, because it removes tags, which a person may have set by hand.

## What it skips

<!-- task:skips 5184af5c -->

A title whose tags are already right is listed as unchanged, with its tags.

## What overrides it

<!-- task:overrides 5184af5c -->

*Skip Processed Files* starts off, and by default the run reads only video files. The task works well from a [trigger](/guides/connections/triggers-from-sonarr-and-radarr) on Sonarr's or Radarr's import, which runs it for each new file as soon as Sonarr or Radarr has imported it.

## Pitfalls and quirks

### A title tagged for one group stays with it

A title with a tag from *Release Groups to Tag* gets no other group's tag, even when every later episode comes from another group. Remove the old tag in Sonarr or Radarr so the task can tag the new group.

### A group Sonarr cannot make a tag of

Sonarr and Radarr take only letters, digits, and hyphens in a tag, so the group `E.N.D` becomes the tag `-e-n-d`. A group whose name has none of them, such as one written in Chinese, cannot become a tag, and its titles get none.

## Examples

*Release Groups to Tag* holds `MARK` and `GROUP`, and *Remove Duplicate Group Tags* is on.

| Release group Sonarr records | Tags on the title before | Result |
|---|---|---|
| MARK | none | Added `-mark` |
| GROUP | `-mark`, `-group` | Removed `-group`, kept `-mark` |
| MARK | `dont-auto-tag` | Skipped: The title has the opt-out tag dont-auto-tag |
| none | none | Sonarr records no release group for this file |
