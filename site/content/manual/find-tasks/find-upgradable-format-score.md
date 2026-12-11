---
title: Find Upgradable Format Score
description: Find Upgradable Format Score asks Sonarr or Radarr for each file's custom format score and lists the files that score below the quality profile's cutoff, or below a score you set.
order: 14
covers:
  - task:c15d4521
  - src/Tasks/User/Find/FindUpgradableFormatScore.php
help:
  - task:c15d4521
---

## When to use it

Use it after you change your custom formats or their scores, to see which files Sonarr or Radarr would now want to replace. It lists them with the formats each one matches. It does not start a search.

## What it does

Sonarr and Radarr score each file by the custom formats it matches, and keep upgrading a title until its file reaches the cutoff format score of its quality profile. A file grabbed before you added a format or changed its points can sit below the cutoff with nothing searching for a better one.

The task reads each file's score and the title's quality profile from Sonarr or Radarr, and lists the files that fall short of the target by *Minimum Score Gap* or more.

## How it works

<!-- task:summary c15d4521 -->

1. It groups the files a run selects by title, and asks the library's media manager for the scores of the title's files.
2. It reads the title's quality profile. A title whose profile does not allow upgrades is skipped whole.
3. With *Score Target* at *Profile Cutoff*, the target is the profile's cutoff format score. With it at *Fixed Score*, the target is the number in *Fixed Score*.
4. A file at least *Minimum Score Gap* under the target is listed as *Upgradable*, such as "Score 50, 1,950 under the target of 2,000", with each format it matches and its points.
5. A file at or over the target, or closer to it than the gap, is listed as *At target*.

### Undo

It changes no file and no setting in Sonarr or Radarr, so there is nothing to undo.

## What it needs

<!-- task:needs c15d4521 -->

The library needs a media manager, Sonarr for a series library or Radarr for a movie library, set on its library settings. A library without one is skipped with "No media manager is set for this library".

## Options

<!-- task:options c15d4521 -->

### Score Target

*Profile Cutoff* measures each title against its own profile, the point where Sonarr and Radarr stop upgrading. *Fixed Score* measures every file against one number you set, which suits a library whose profiles all score alike.

### Minimum Score Gap

At the default 1, a file one point under the target is listed. Raise it to list only the files a new release would clearly beat.

## What it skips

<!-- task:skips c15d4521 -->

## What overrides it

<!-- task:overrides c15d4521 -->

## Pitfalls and quirks

### A file Sonarr does not track has no score

A file Sonarr or Radarr does not list for the title, such as a duplicate or a file it never imported, reads "Sonarr has no score for this file". {task:15b5854f} lists such files.

### The score is Sonarr's, not Tabularr's

The score is what Sonarr or Radarr gives the file today. A file renamed outside them may score differently after they rescan it.

### A failed answer fails the title

When Sonarr or Radarr returns no scores or no quality profile for the title, every file of the title fails, such as with "The custom format scores of this title could not be read", and the line under it names the connection and why, such as "Sonarr did not answer at 192.168.1.20:8989". When a connection did not answer, the task asks it nothing more in the run and names it once at the start of its message. When the run ends, {page:Settings.Events} gets one warning for each connection that left titles unread, which says how many and why, such as "The custom format scores of 12 titles could not be read, because Sonarr did not answer."

A copy of a title in a second root folder is different. Sonarr or Radarr holds the series or movie at the other folder and scores the files there, so each file of the copy is skipped with "Sonarr holds this title at another folder", followed by that folder.

## Examples

A series whose profile has a cutoff format score of 2,000, at the default settings.

| File | Score | Result | Its line in the task monitor |
|---|---|---|---|
| `Show (2019) - S01E01 [WEBDL-1080p].mkv` | 2,150 | *At target* | Score 2,150, at or over the target of 2,000 |
| `Show (2019) - S01E02 [HDTV-720p].mkv` | 50 | *Upgradable* | Score 50, 1,950 under the target of 2,000 |
| `Show (2019) - S01E03 [WEBDL-1080p].mkv` | 0 | *Upgradable* | No custom format matches, under the target of 2,000 |

The *Upgradable* row with formats names each one under *Matching formats*, such as "x264: 50".

With *Minimum Score Gap* at 100, a file at 1,950 reads "Score 1,950, 50 under the target of 2,000, which is less than the Minimum Score Gap of 100" and is listed as *At target*.
