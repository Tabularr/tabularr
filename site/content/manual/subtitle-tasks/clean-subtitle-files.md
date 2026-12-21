---
title: Clean Subtitle Files
description: Clean Subtitle Files removes the advertisements and credits that subtitle sites and fan groups add to the SRT, ASS, and SSA files beside your videos, and repairs broken characters, music notes, and stray numbers in the text.
order: 3
covers:
  - task:4b48ea81
  - src/Tasks/User/Subtitles/CleanSubtitleFiles.php
  - src/Tasks/User/Subtitles/SubtitleCleaningReport.php
  - src/Tasks/Execution/Models/SubtitleCleaningTaskOption.php
  - src/MediaProcessing/Subtitles/Cleaning
help:
  - task:4b48ea81
---

## When to use it

Reach for it when a subtitle opens with "Subtitles by" a stranger, closes with a web address, or shows `â€™` where an apostrophe belongs. At its defaults it removes a cue only on strong evidence and keeps every line of dialogue. {task:d306d14d} does the same for the tracks inside a video, and this page explains the cleaning for both.

## What it does

A subtitle downloaded from a subtitle site or made by a fan group often carries lines that are not part of the film:

- A credit for whoever made, synced, or corrected it, often in the first or last seconds.
- The address of the site it came from, or a request to rate it.
- A release tag, such as the name of a rip or a fansub group.
- An email address set between marks such as `.::` or `***`, as a fan who made the subtitle signs it, or one after words such as "My Mail ID:".

Subtitles also arrive with text a player shows wrongly: `â€™` for an apostrophe saved in the wrong encoding, `¶` where a music note belongs, or an escape code such as `\h`.

For each `.srt` and `.ass` file, the task:

1. Reads the file.
2. Removes the cues it judges to be advertisements.
3. Corrects the text.
4. Writes the file, only when something changed.

Official captioning credits, such as a line naming CaptionMax, stay.

## How it works

<!-- task:summary 4b48ea81 -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*. A folder outside every library, and a library whose first scan has not finished, is read from the disk.

1. It reads the subtitle's language from its name, such as `en` in `Show - S01E01.en.srt`. A name with no language tag reads as Undetermined. A subtitle outside *Subtitle Languages to Clean* is left as it is. A file that is empty, or whose text has no cue, is skipped with "The file holds no subtitles".
2. It reads the file as UTF-8, converting a file saved in another encoding. A file saved in an older code page is read in the one
   whose words fit it, such as Windows-1251 for Russian. When no word decides, a language tag in the name does, such as `el` for
   Greek. A file that neither decides fails with the reason and stays as it is.
3. It runs the text corrections whose switches are on, under *Text Corrections*.
4. With *Advertisements* on, it scores each cue against the patterns, as [How a cue is scored](#how-a-cue-is-scored) explains, and removes the cues it judges to be advertisements. A cue that holds one of your [own strings](#strings-to-keep-and-strings-to-remove) is kept or removed as that list says. With *Advertisements* off, no cue is removed or flagged.
5. When the cleaning would remove every cue, it stops and the file fails with "Cleaning stops, because it would remove every line of the subtitle. Check the cleaning options." Nothing changes.
6. In an SRT file, it sorts the cues by their start time and numbers them from 1.
7. When nothing but the line endings or the byte order mark would change, it leaves the file with "The subtitle is already clean", and so it does with a file in UTF-16 or UTF-32 that needs nothing else. A cleaned file keeps the original's encoding when it is UTF-16 or UTF-32, its line endings, and its byte order mark. A file whose lines end in more than one way is written with the ending most of its lines use.
8. Otherwise it keeps a copy of the original and writes the cleaned text in its place, under the same name. A subtitle that is read only, or that another program has locked, fails on its own with the reason, stays as it was, and leaves no copy in the trash. A write that stops partway, as on a full disk, puts back what the file held. With *Finished Output* at *Always Wait* or *Wait When Unsure*, it cleans a copy of the subtitle in the `.tmp` folder beside it instead, and the subtitle stays as it is until the copy is accepted, as [Undo](#undo) says.

The task monitor's line for a cleaned file says how many cues went, such as "Removed 2 ad cues", or "Removed 2 ad cues and the ad lines of 1 cue" when a cue kept its line of dialogue, or "Cleaned the subtitle" when only the text changed. Its *Also* tags name the other changes, such as a corrected text or a converted encoding, and the details list each removed cue with its start time, and of a cue that kept its dialogue only the lines that went.

### How a cue is scored

Every cue starts at no points. The cleaner reads its rows as one line and matches it against four kinds of pattern, each a heading of folded switches under *Options*:

| Kind | Heading | Points | What a match does |
|---|---|---|---|
| Removal | *Removal Patterns* | 3 for each different match | One match reaches the threshold on its own |
| Warning | *Warning Patterns* | 1 for each different match | Three in one cue reach the threshold |
| Always warn | *Always Warn Patterns* | None | Flags the cue in the run's log |
| Keep list | *Keep List Patterns* | None | Keeps the cue whatever its score |

The first cue of the file gets one point more when it starts within *Opening Ad Window*, 2 seconds by default, because advertisements open a file.

Then each cue is judged in turn:

1. A cue that holds a string from *Strings to Keep* stays, and a cue that holds a string from *Strings to Remove* is removed, whatever its score.
2. A cue that matches the keep list stays.
3. A cue whose score reaches *Removal Score Threshold*, 3 by default, is removed. A cue of several rows in which one row holds the advertisement and another reads as a line of dialogue keeps that line and loses the rest, as [A line of dialogue beside a credit stays](#a-line-of-dialogue-beside-a-credit-stays) explains.
4. A cue next to a removed one goes with it, when the two are less than *Adjacent Cue Removal Gap* apart, 1 second by default. That holds for the first cue of the file before a removed cue, the last cue after one, and a cue between two removed cues, close to both.
5. A cue one point short of the threshold, or between two removed cues and further from them, stays and is flagged.

A flagged cue stays in the file, and the run's log for the file lists it. The *Clean* step of *Edit Subtitles* shows each removed, trimmed, and flagged cue with its score, and offers *Keep* on a cue it would remove and *Remove* on a flagged or trimmed one. *Remove* on a trimmed cue removes its line of dialogue too. A cue you edit there with its pencil keeps your text, and the run never removes it or changes it again, so a cue that holds an ad and a line of dialogue can keep the dialogue alone. *Always Keep* and *Always Remove* there add a cue's text to *Strings to Keep* or *Strings to Remove* on [Settings → Subtitles](../settings/subtitles.md), which every run reads together with the task's own lists.

### Undo

With *Finished Output* at *Always Wait*, the cleaned subtitle waits in [Staged Files](/manual/tasks/staged-files) and the original stays in place and in use. *Accept* writes it over the original, and *Reject* moves it to the trash, so nothing has changed. At *Wait When Unsure*, a cleaned subtitle waits there only when the cleaner removed a cue whose score is exactly the *Removal Score Threshold*, the closest call it makes, and its row names the cue by its time and its words. Every other cleaned subtitle takes the original's place at once.

*Open in Edit Subtitles*, in the *Outputs* of the row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), opens [Edit Subtitles](/manual/media-table/edit-subtitles) on the original, on the *Clean* step with the options of the run, so you can change an option or keep a cue the cleaner removed and apply it again. The new subtitle takes the place of the one that waits in *Staged Files*.

Before it writes over the original, the task copies the original subtitle to [the trash](/manual/tasks/trash), in the folder of its title, and at *Install* it keeps a copy of the cleaned one there too. [File History](/manual/tasks/file-history) records the cleaning as a new version of the subtitle, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back. The copy lasts as long as the trash keeps it.

A dry run shows what a real run would remove, as "Would remove 2 ad cues", and changes nothing. The *Clean* step of *Edit Subtitles* previews one subtitle the same way before any run.

## What it needs

<!-- task:needs 4b48ea81 -->

The cleaner is part of Tabularr and needs no tool. It reads SRT, ASS, and SSA. In an ASS or SSA file it ignores the `{…}` style tags while it scores a cue, and it writes the file back in its own format, with each note line such as `; Timed by` still before the event it stood before. An SRT cue's position after its times, such as `X1:100 X2:500 Y1:10 Y2:40`, stays too.

A Sonarr, Radarr, or Bazarr trigger names the video it imported, so the task cleans the subtitles beside it, such as `Show - S01E01.en.srt` beside `Show - S01E01.mkv`. An import of a whole season starts many runs at once, and they run side by side. [Bazarr](/guides/connections/bazarr) covers the trigger that runs after each subtitle download.

## Options

<!-- task:options 4b48ea81 -->

### Subtitle Languages to Clean

The patterns are written for English, so the task cleans English and Undetermined subtitles by default. Some releases tag English subtitles `enm`, the code for Middle English, which `en` does not cover, so the default lists `enm` on its own. `und` covers a subtitle whose name carries no language tag. Left blank, the task cleans every language with the same English patterns, as [The patterns are English](#the-patterns-are-english) explains.

### Advertisements

It is the master switch of the ad cleaning, on by default and first under *Text Corrections*. While it is off, no cue is removed or flagged, and the patterns, *Strings to Keep*, *Strings to Remove*, and the three numbers below are folded away. The text corrections still run, so a subtitle can have its broken characters repaired and every line kept.

### Removal Score Threshold

It is the one number worth changing, and the default suits most libraries. At 2, a pair of weak signals removes a cue, such as two credit words in one line of dialogue. At 4 or more, one removal match no longer removes a cue on its own, so an advertisement stays unless something else in it also matches.

### Adjacent Cue Removal Gap and Opening Ad Window

*Adjacent Cue Removal Gap* decides how close a cue must be to a removed one to go with it, when it is the first or last cue or sits between two removed cues. 0 judges every cue on its own score. *Opening Ad Window* decides how early the first cue must start to begin with a point. 0 judges the first cue like any other.

### Text Corrections

| Switch | What it corrects |
|---|---|
| *Fix Music Notes* | `¶`, `<s m/>`, and a cue wrapped in `#` become `♪` |
| *Repair Broken Characters* | Text saved in the wrong encoding, such as `â€™` for `'`, `â€¦` for `…`, and `Γ©` for `é` |
| *Remove Escape Codes* | Turns a `\h` between two words into a space, removes any other `\h`, and turns `\"` into a quote |
| *Remove Stray Cue Numbers* | Removes the number on the last row of each cue when most cues of the subtitle end with a number within 2 of their own, as a broken subtitle that repeats each cue's number below its text does. A number below the text of one cue among many, such as a score or a count, stays, because a player shows it |
| *Remove Malformed Timing Lines* | Removes the number and the timing line of another cue that a malformed subtitle file left inside a cue's text, such as `299 00:15: 00:15:14,145`, and keeps the text on each side of it. It runs before every other correction, and before *Fix Subtitle Files* wraps or measures a line. A cue that only mentions a time or a number, such as "Meet me at 10:30", "Room 299", or "At 00:00:10,000 we leave.", is kept as it is, because a timing line holds more than one time alone: a cue number, an arrow or a tilde between two times, or a second time |

### Strings to Keep and Strings to Remove

They sit under *Advanced* below the text corrections, and each holds text of your own. A cue that holds a string from *Strings to Keep* stays even when the cleaner would remove it, such as a credit you want to see. A cue that holds a string from *Strings to Remove* is removed even when the cleaner would keep it, such as a fan group's tagline the patterns do not know.

- A string matches anywhere in a cue, as a whole line or as part of one, and capital and small letters count the same, so `synced by` matches `Synced by Ann`.
- The cue's rows are read as one line, joined by a space, so a string can run across a line break. In an ASS file the `{…}` style tags are left out, and a line break written as `\N` reads as a space, as a viewer reads the cue.
- A string is one whole entry and may hold a comma. Press Enter after each, or paste several, one on each line.
- A match keeps or removes the whole cue, never part of it. A cue removed by a string takes no neighbor with it, because only a cue's score does that.
- A string to keep wins over a string to remove, and both win over the patterns, the keep list, and the score.
- Both lists work only while *Advertisements* is on.

The *Clean* step of *Edit Subtitles* names the list beside each cue it keeps or removes for one of your strings.

### The pattern switches

The switches under *Removal Patterns*, *Warning Patterns*, *Always Warn Patterns*, and *Keep List Patterns* are folded, and each turns one category of pattern off. They are folded away while *Advertisements* is off. Turn one off when it removes lines your subtitles need, such as *Score Release Tags* for a show about video formats.

## What it skips

<!-- task:skips 4b48ea81 -->

A subtitle with a second name on disk, such as a file Sonarr hard-linked from its downloads, follows *Hard-Linked Files* on {page:Settings.Tasks}. At the default, *Edit a Copy*, the task gives the subtitle its own copy before it writes, so the other name keeps the original. *Skip* leaves the file with "The hard-linked file was skipped, because Hard-Linked Files is set to Skip", and the next run tries it again.

## What overrides it

<!-- task:overrides 4b48ea81 -->

*Skip Processed Files* starts off for it, so a subtitle that Bazarr replaced after the last run is cleaned again. A subtitle the task already cleaned normally comes out the same on a second run and is left with "The subtitle is already clean".

## Pitfalls and quirks

### A cue between an advertisement and the dialogue stays

*Adjacent Cue Removal Gap* removes a cue along with a removed neighbor only at the start or end of the file, or between two removed cues. That is cautious on purpose, so a line of dialogue right after an advertisement is never lost. A short line such as "Enjoy the show." a fifth of a second after an opening credit therefore stays when dialogue follows it, as [the second example](#a-line-after-the-opening-credit) shows. The *Clean* step of *Edit Subtitles* offers *Remove* only on a flagged or trimmed cue, and this one is neither, so it cannot remove it either.

### A line of dialogue beside a credit stays

Some subbers write their credit into a cue that already holds a line of dialogue, such as "Did you turn these away from each other?" above "subtitles ripped and synced by" a name. The cleaner then removes only the credit's row and keeps the line of dialogue, which the *Clean* step of *Edit Subtitles* shows as *Trimmed*. A row stays only when all of these hold:

- No pattern matches the row on its own.
- It reads as a sentence: it starts with a capital letter, ends with a period, a question mark, an exclamation point, or a music note, and has at least three words, most of them after the first in small letters.
- No other removed cue of the file holds the same row, because a subber's notice, such as a request not to sell the subtitle, is written into many cues.
- It asks for no donation: a row that names Ko-fi, Patreon, PayPal, or Buy Me a Coffee together with a word such as support, donate, or tip, such as "If you enjoy it, consider supporting me on Ko-fi.", goes with the credit. A line of dialogue that names one of these sites in a cue with no credit beside it is never judged this way, so it stays.

A row in capitals or with every word capitalized, such as a team's name, goes with the credit, and so does every row of a cue with italic or other tags, because a row kept alone could open a tag the removed row closes. A language written without capital letters, such as Japanese, keeps no row, so such a cue is removed whole. A notice written once as a sentence, such as "May contain inaccuracies or missing lines." beside a credit, stays, and *Remove* on the *Trimmed* row of the *Clean* step removes it.

### The last cue goes with a closing credit

The rule works the other way at the end of a file. A last line of dialogue that starts less than a second after a removed credit is removed with it, as `Bye.` is in [the first example](#a-downloaded-subtitle). Lower *Adjacent Cue Removal Gap* to 0 to keep it.

### Dialogue can sound like a credit

The warning patterns count words such as edited, translated, corrected, synced, fixed, downloaded, and subs, one point each. A line of dialogue with three of them is removed: "Then he edited, translated and corrected it." scores 3 and goes. With two, it is flagged and stays, unless *Removal Score Threshold* is 2.

### The patterns are English

The patterns are written for English, and they run unchanged over every language in *Subtitle Languages to Clean*. A subtitle in another language matches fewer of them, so an advertisement in that language stays, and an English word in its dialogue can still score. A company's name counts only as a whole word, so the Spanish word `invitación`, which holds the captioning company VITAC, stays.

### A subtitle of advertisements alone fails

When every cue scores as an advertisement, the task stops rather than write an empty file, and the file fails with "Cleaning stops, because it would remove every line of the subtitle. Check the cleaning options." {task:d306d14d} keeps such a track as it is and cleans the video's other tracks.

### Official credits stay

The keep list protects lines from captioning companies and studios, such as "Captioning provided by CaptionMax", even when they score high. Turn off *Keep Company Credits* under *Keep List Patterns* to let them be scored like any other line.

The keep list names only some companies, so a credit such as "Subtitling:" followed by another company's name, or "Subtitle translation by" followed by a person's name, is removed while *Remove Subtitle Credits* is on, as it is by default here. Turn it off, with *Score Credit Words*, to keep every credit, as {task:dca621c0} and {task:2b024fe0} do by default.

### An untagged subtitle is cleaned

`und` is in *Subtitle Languages to Clean* by default, and a subtitle whose name has no language tag reads as Undetermined. A subtitle in another language without a tag is therefore cleaned with the English patterns. Rename it with its language, or take `und` out of the list.

## Examples

### A downloaded subtitle

With the defaults, `Show - S01E01.en.srt`:

```srt
1
00:00:00,500 --> 00:00:03,000
Subtitles by explosiveskull
www.OpenSubtitles.org

2
00:00:05,000 --> 00:00:07,000
We should go.

3
00:00:30,000 --> 00:00:32,000
I fixed the engine and synced the radio.

4
00:40:00,000 --> 00:40:03,000
Captioning provided by CaptionMax

5
00:40:05,000 --> 00:40:08,000
Sync and corrections by n17t01
www.addic7ed.com

6
00:40:08,300 --> 00:40:09,000
Bye.
```

becomes

```srt
1
00:00:05,000 --> 00:00:07,000
We should go.

2
00:00:30,000 --> 00:00:32,000
I fixed the engine and synced the radio.

3
00:40:00,000 --> 00:40:03,000
Captioning provided by CaptionMax
```

| Cue | Score | Result | Why |
|---|---|---|---|
| Subtitles by explosiveskull | 17 | Removed | A fan credit and a subtitle site, worth several removal matches, plus the opening point |
| We should go. | 0 | Stays | Nothing matches |
| I fixed the engine and synced the radio. | 2 | Flagged, stays | Two warning words, one short of the threshold |
| Captioning provided by CaptionMax | 3 | Stays | The keep list protects it |
| Sync and corrections by n17t01 | 11 | Removed | A known name and a subtitle site |
| Bye. | 0 | Removed | The last cue, 300 milliseconds after a removed one |

The task monitor's line says "Removed 3 ad cues".

### A line after the opening credit

```srt
1
00:00:00,500 --> 00:00:03,000
Subtitles by explosiveskull
www.OpenSubtitles.org

2
00:00:03,200 --> 00:00:04,000
Enjoy the show.

3
00:00:05,000 --> 00:00:07,000
We should go.
```

loses only its first cue. "Enjoy the show." starts 200 milliseconds after the credit, and stays, because it is neither the first nor the last cue and the dialogue after it is not removed.

### A string of your own

The first example with `explosiveskull` in *Strings to Keep* keeps its first cue, `Subtitles by explosiveskull` and the site's address, although it scores 17, and still removes the closing credit and `Bye.`. With `engine` in *Strings to Remove* as well, it also removes "I fixed the engine and synced the radio.", which the cleaner only flags.

### Removal Score Threshold at 2

The first example with *Removal Score Threshold* at 2 also removes "I fixed the engine and synced the radio.", whose two warning words now reach the threshold. "We should go." sits between two removed cues more than a second from each, so it is flagged and stays. Two cues remain: "We should go." and the CaptionMax credit.

### Text corrections

```srt
1
00:00:01,000 --> 00:00:03,000
¶ Happy birthday to you ¶
1

2
00:00:04,000 --> 00:00:06,000
Itâ€™s a cafΓ©.
2

3
00:00:07,000 --> 00:00:09,000
Wait\h for me.
3
```

becomes

```srt
1
00:00:01,000 --> 00:00:03,000
♪ Happy birthday to you ♪

2
00:00:04,000 --> 00:00:06,000
It's a café.

3
00:00:07,000 --> 00:00:09,000
Wait for me.
```

Each switch mends one thing:

- *Fix Music Notes* turns the `¶` into notes.
- *Repair Broken Characters* repairs the apostrophe and the accent.
- *Remove Escape Codes* removes the `\h`.
- *Remove Stray Cue Numbers* removes the number that each cue repeats on its last row.

No cue is removed, and the task monitor's line says "Cleaned the subtitle".
