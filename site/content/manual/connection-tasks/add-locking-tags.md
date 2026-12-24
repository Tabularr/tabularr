---
title: Add Locking Tags
description: Add Locking Tags keeps a series or movie in Sonarr or Radarr to one release group, one streaming service, or one word in the release name, so later downloads match the files you have.
order: 6
covers:
  - task:9c14f09e
  - src/Tasks/User/Manage/LockTitlesToReleases.php
  - src/Tasks/User/Manage/AbstractFilenameTagTask.php
  - src/MediaManager/ReleaseLocks
  - src/Connections/Servarr/Services/ServarrReleaseProfiles.php
help:
  - task:9c14f09e
---

## When to use it

Use it when a show should keep coming from the release group or the streaming service it started with, so its episodes have the same picture, subtitles, and intro. {task:5184af5c} and {task:ae01d58d} only mark a title with a tag, which other programs can read, and lock nothing.

## What it does

Sonarr and Radarr pick each release on its own merits and have no preference for the group a season started with. A locked title downloads releases of one group only, and turns every other release away.

A lock has two parts in Sonarr or Radarr, and the task adds both:

- a tag on the title, such as `lock-mark` for the group MARK
- a release profile named "Tabularr: Lock to MARK", which requires MARK of every title with that tag

The `lock-` at the start tells a locking tag from every other tag you have.

<!-- fold What is a release profile? -->
A release profile is a rule in Sonarr or Radarr about which releases a title may download. "Must Contain" lists what a release name has to hold, and one of its entries is enough. "Tags" limits the rule to the titles that carry one of the tags. You find the profiles on the "Settings" page, in the "Profiles" tab, in the "Release Profiles" section.
<!-- /fold -->

### What a lock costs you

A locked title downloads nothing else. When its group skips an episode or stops releasing the show, Sonarr finds no release it may take, and the episode stays missing until you unlock the title. So list only groups that finish what they start.

## How it works

<!-- task:summary 9c14f09e -->

1. It finds the Sonarr or Radarr connection whose root folder holds the title, and reads the title's tags, its files, and the release profiles there.
2. A title with the *Opt-Out Tag* is skipped.
3. A title that a release profile already holds to one group, service, or word keeps that lock, whoever made the profile and whatever its tag is called.
4. For each list you filled, it counts how many of the title's files fit each entry, and takes the entry most files fit. When two entries fit as many files, the one listed first wins, and the title's row says how many files decided it.
5. It adds the tag to the title, and then the release profile, unless a profile for that tag is there. One profile serves every title with the tag.
6. It reads the new profile back from Sonarr or Radarr. A profile without a tag would hold for every title, so when the tag is missing, Tabularr deletes that profile at once, and the run ends with an error that says so.

A run that stops between the tag and the profile leaves a tag that locks nothing yet, and the next run adds the profile. Tabularr searches for nothing and downloads nothing again.

### Undo

The task changes no file. To unlock one title, take its `lock-` tag off in the title's edit dialog in Sonarr or Radarr. A later run of this task locks it again, so also give it the *Opt-Out Tag* when it should stay unlocked.

To unlock every title of a group at once, turn off the release profile in Sonarr or Radarr. Tabularr never turns it on again. If you delete the profile instead, the next run adds a new one.

### Lock a title by hand

Once a release profile is there, you can add its tag, such as `lock-mark`, to any title in Sonarr or Radarr yourself, and the title is locked from then on.

### Release profiles you made

Tabularr never changes, turns on, or deletes a release profile that you made. A profile counts as a lock when each entry of its "Must Contain" asks for the same group, service, or word. A profile that lists both `dual` and `-MARK` is no lock to MARK, because it lets every release with `dual` in its name through, so the task adds its own lock beside it, and a release then has to pass both.

## What it needs

<!-- task:needs 9c14f09e -->

It needs a Sonarr or Radarr connection with a root folder that holds the title, and the title added there. The connection also needs *Allow Adding Release Profiles*, which is off until you turn it on:

1. Open {page:Settings.Connections} and choose the Sonarr or Radarr connection.
2. Under Sonarr Permissions or Radarr Permissions, turn on *Allow Adding Release Profiles*, and save.

Without it, the run adds no tag and no profile. A dry run works without it.

## Options

<!-- task:options 9c14f09e -->

The three lists work apart from each other. A title gets at most one lock from each list, and its locks add up, so a title locked to MARK and to 1080p downloads only 1080p releases of MARK. To use different folders or schedules for each kind of lock, save one preset for each.

### Release Groups to Lock

The group comes from what Sonarr or Radarr records for each file, and never from the file name. A leading hyphen makes no difference, so `MARK` and `-MARK` are the same entry.

### Streaming Services to Lock

The service comes from the file name, as in {task:ae01d58d}, so the name has to hold its code, such as `AMZN` or `DSNP`.

### Words to Lock

A word can be anything a release name holds between dots, spaces, or brackets, such as `1080p`, `DUAL`, or `REMUX`. The word has to stand in the file name for the title to be locked, and later releases have to hold it too, in capitals or not. To choose only a resolution, a quality profile in Sonarr or Radarr does more, because it can also prefer one quality and take another until then.

### Opt-Out Tag

The default, `dont-auto-tag`, lets you exclude a title from Sonarr or Radarr itself, by giving it that tag there. Leave it blank to lock every title that fits.

## What it skips

<!-- task:skips 9c14f09e -->

## What overrides it

<!-- task:overrides 9c14f09e -->

The task works well from a [trigger](/guides/connections/triggers-from-sonarr-and-radarr) on Sonarr's or Radarr's import, so a new show is locked to the group of its first episode as soon as it arrives.

## Pitfalls and quirks

### The first file can decide a lock

A new show with one episode is locked to that episode's group, when the group is in the list. A later episode from another group cannot arrive, so the lock does not change by itself. Take the tag off to choose again.

### A title that holds the group's name

Sonarr and Radarr search the whole release name. The lock accepts a group only after a hyphen or a bracket, or at the end of the name or of its brackets, so the lock to MARK turns away `Mark.of.Cain.S01E01.x264-OTHER` and `x264-MARKET`. It still accepts a title that holds the name after a hyphen, such as `Show.X-Mark.S01E01.x264-OTHER`.

### Groups with other characters

A tag in Sonarr and Radarr holds only letters, digits, and hyphens, so the group `E.N.D` gets the tag `lock-e-n-d`. A group whose name has none of them, such as one written in Chinese, cannot be locked, and its row says so.

## Examples

*Release Groups to Lock* holds `MARK` and `GROUP`.

| Files of the title | In Sonarr before | Result |
|---|---|---|
| 8 from MARK | nothing | Added the tag `lock-mark` and the release profile |
| 5 from GROUP and 3 from MARK | nothing | Added `lock-group`, and the row says "5 of its 8 files are from GROUP, and 3 from MARK." |
| 8 from MARK | a profile you made that requires `-GROUP` | The title is already locked to GROUP |
| 8 from MARK | the tag `dont-auto-tag` | The title has the opt-out tag dont-auto-tag |
| 8 from another group | nothing | No file of the title fits the lists |
