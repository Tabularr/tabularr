---
title: Fix Subtitle Files
description: Fix Subtitle Files repairs the text errors and timing mistakes of the SRT files beside your videos, and its presets can also reshape each subtitle so every line stays on screen long enough to read.
order: 1
covers:
  - task:dca621c0
  - src/Tasks/User/Subtitles/FixSubtitleFiles.php
  - src/Tasks/User/Subtitles/FixBuiltInPresets.php
  - src/MediaProcessing/Subtitles/Fixing
  - src/MediaProcessing/Subtitles/FixingPlugins
  - src/Tasks/SubtitleApply/SubtitleFilePlanAdmission.php
  - src/Tasks/SubtitleApply/SkipsFilesOffThePlan.php
  - src/Tasks/SubtitleApply/RefusesPlannedLineChoices.php
help:
  - task:dca621c0
---

## When to use it

Reach for it when a subtitle:

- shows broken characters or escape codes
- runs a line off the edge of the screen
- shows cues out of order
- blinks past too fast to read

At its defaults it:

- repairs what is broken
- keeps every line that fits as it was written
- merges, splits, or extends no cue

That way, a subtitle from a disc or a streaming service stays as it is. [The presets](#the-three-presets) choose between repairing the text alone and reshaping a subtitle a great deal. {task:2b024fe0} does the same for the SRT tracks inside a video, and this page explains the fix for both.

## What it does

Subtitles reach a library from many places: a disc rip, an OCR pass, a conversion from another format, or a download by Bazarr. Many arrive with flaws a player shows exactly as they are:

- A one-word cue on screen for a quarter of a second.
- Two cues whose times overlap, so one covers the other or the player drops one.
- A line too long for one row, or a cue on three rows.
- Text from the wrong encoding, such as `â€™` where an apostrophe belongs.

The task reads each `.srt` file and runs the fixer over the text. With *Subtitle Cleaning* on, it cleans the file first, as {task:4b48ea81} does. It writes the file only when a cue's text or times changed, and it keeps a copy of the original.

## How it works

<!-- task:summary dca621c0 -->

A run you start on a library or a folder looks in the library database for its files, so a file copied in since the last scan is found only by a run that reads the disk: one that names the file, one that a trigger or an API call starts, or one with *File List Source* set to *Disk*. A folder outside every library, and a library whose first scan has not finished, is read from the disk.

1. A file that is neither SRT nor WebVTT, such as an ASS file added to *Required Extensions*, is skipped with "Fix Subtitle Files works on SRT and WebVTT files, so the ASS file was left as it is. Convert Subtitle Files makes an SRT file of it". A file that is empty, or whose text has no cue, is skipped with "The file holds no subtitles". It copies any other subtitle to a working copy in the `.tmp` folder beside it, so a refusal or a failure leaves the file untouched. A WebVTT file's working copy holds its cues alone, as SRT, which the cleaning and the fix read.
   A file saved in an older code page is read as {task:4b48ea81} reads it, and one whose code page cannot be told fails and stays
   as it is.
2. With *Subtitle Cleaning* on, it cleans the copy with this task's cleaning options, as {task:4b48ea81} would. The language comes from the original's name, such as `en` in `Show - S01E01.en.srt`. A subtitle outside *Subtitle Languages to Clean* skips the cleaning, and the fix still runs, since timing and line breaks mean the same in every language.
3. It runs the fix over the copy, one step after another. A step whose option is off is passed over.
4. When the fixed text holds no cue at all, or less than half the cues of a subtitle of more than 10, it refuses to write, and the file fails with "Could not fix the subtitle". A subtitle of one cue, such as a forced subtitle of one sign, is fixed like any other.
5. When no cue's text or times changed, it leaves the file with *The subtitle needs no fix*.
6. Otherwise it keeps a copy of the original and writes the fixed text in its place, under the same name, or holds it in *Staged Files*. The fixed text keeps the original's encoding when it is UTF-16 or UTF-32, its line endings, Windows, Linux, or the carriage returns of an old Mac file, and its byte order mark, so the file differs from the original only where the fix changed a cue. A file whose lines end in more than one way is written with the ending most of its lines use.
   A WebVTT file is written back as WebVTT, with its `WEBVTT` header and the lines below it, its `STYLE`, `REGION`, and `NOTE` blocks, its times written with a dot, and the identifier and the settings of each cue, such as `align:start`, so a player that reads WebVTT plays it as before. A cue the fix split or merged takes the settings of the cue it came from, and an identifier stays only on a cue whose times the fix kept, because an identifier names one cue. A `.vtt` file whose text lacks the `WEBVTT` header gets it.

A run from the Fix step of *Edit Subtitles* writes what its preview showed, and the step previews a WebVTT file as WebVTT, as the run writes it. A change you left out with *Undo* is not made, and a cue you edited with its pencil keeps your text and its own times. The fix runs on the other cues, and a fixed cue beside a held one ends where the held one starts, never past the times of the cue it came from. [Edit Subtitles](/manual/media-table/edit-subtitles#change-a-result-by-hand) says how.

The fix runs its steps in this order. The Fix step of *Edit Subtitles* names the same steps beside each change it previews.

| Step | Option | What it does |
|---|---|---|
| Text repairs | *Repair Text Errors* | Repairs what no correct subtitle holds: characters and music notes a wrong encoding broke, such as `â€™` for an apostrophe and `â€¦` for an ellipsis, escape codes such as `&amp;` and `\N`, an italic tag left open or left empty, blank rows inside a cue, and empty brackets. In an English, French, Swedish, or Spanish subtitle, it also repairs the letters that OCR misreads in that language, which the section on OCR repairs below lists, and in a French subtitle it restores a lost cedilla, as in `Ça va`, and in an English subtitle it turns back into music notes the question marks that a wrong encoding left in their place, as the section on lost music notes below explains |
| Restyling | *Restyle Punctuation and Capitals* | Rewrites correct text into one style: straightens curly quotes and apostrophes, removes font, bold, and underline tags, adds a space after punctuation and removes one before it, writes a speaker dash with a space and removes it from a cue of one speaker, capitalizes the first word of a sentence, and puts a cue of three rows or more on one row |
| Removing empty cues | *Merge and Split Cues*, and always for a cue with no text at all | Drops a cue with no words, such as a lone `♪`, so no step times another cue around it. A cue with no text at all is dropped whatever the switches say, because it would be written as a block that players read as broken |
| Timing repairs | *Repair Timing Mistakes* | Puts cues out of order back in order, gives a cue whose end is not after its start an end at the next cue or after its reading time, and ends a cue where the next one starts when it runs into a cue shown at the same place for less than half of its own time. Two cues meant to show at once, such as a sign at the top during dialogue, keep their times |
| Text rewrites | *Treat Parentheses as SDH*, *Treat Italics as SDH*, *Remove Translator Notes*, *Remove Chinese Characters*, *Convert Equals-Sign Lyrics*, *Convert Symbol Lyric Markers* | Each rewrites the text its option names |
| Separating | *Separate Lyrics*, *Separate SDH Cues* | Gives lyrics or a sound description sharing a cue with dialogue a cue of its own |
| Merging duplicates | *Merge Duplicate Cues* | Joins nearby cues that repeat the same text into one longer cue |
| Merging overlaps | *Merge Overlapping Cues* | Joins two dialogue cues whose times overlap, keeping a speaker dash where one is needed, and joins the next one too while the joined cue still overlaps it |
| Moving up | *Move Lyrics to Top*, *Move SDH to Top* | Shows lyrics or a sound description at the top of the screen when they would crowd the dialogue |
| Limiting | *Limit Cue Duration* | Cuts a cue shown longer than *Maximum Cue Duration*, or lyrics longer than *Maximum Lyrics Duration* |
| Extending | *Extend Short Cues* | Keeps a short cue on screen until its text can be read, while there is room before the next cue |
| Unwrapping | *Unwrap Short Lines* | Puts a short cue on several rows onto one row |
| Merging fast lines | *Merge Fast Cues* | Joins neighboring cues that read too fast into one cue |
| Wrapping and splitting | *Wrap Long Lines*, *Split Long Cues* | Wraps a long row onto two rows, splits a cue still too long into two cues, then wraps again |
| Second pass | *Unwrap Short Lines*, *Extend Short Cues* | Unwraps and extends again, for the cues a split made |
| Capitalizing again | *Restyle Punctuation and Capitals* | Capitalizes the first word of a cue that a split, a merge, or a move put after the end of a sentence |
| Lowering | *Lower Uncrowded Cues* | Returns a cue at the top of the screen to the bottom when nothing else shows with it |
| Lyrics repair | *Repair Timing Mistakes* | Ends lyrics before the next lyrics in the same place on screen start |
| Empty Cue Removal | *Merge and Split Cues*, and always for a cue with no text at all | Removes the cues a fix left empty, as the first removal does |

With *Merge Duplicates Only* on, the fix runs the text steps, then *Merge Duplicate Cues* five times, and nothing else.

A step under a master switch runs only while that switch is on, whatever its own switch says, and *Run Task* and the Fix step of *Edit Subtitles* fold it away while the master switch is off. [Master switches](#master-switches) lists them.

The task monitor's line for a fixed file says *Fixed the subtitle*, or what the cleaning removed when it removed something. Its *Found* tags name the kinds of problem the fix found, such as *Too Fast*, *Overlapping*, or *Duration Too Long*, and the run's log for the file holds the cues behind each.

### Undo

With *Finished Output* at *Always Wait*, the fixed subtitle waits in [Staged Files](/manual/tasks/staged-files) and the original stays in place and in use. *Accept* installs the fixed text and keeps a copy of the original, and *Reject* moves the fixed copy to the trash, so nothing has changed. At *Wait When Unsure*, with *Subtitle Cleaning* on, a fixed subtitle waits there only when the cleaner removed a cue whose score is exactly the *Removal Score Threshold*, as [Clean Subtitle Files](/manual/subtitle-tasks/clean-subtitle-files) holds such a cue, and its row names the cue by its time and its words. Every other fixed subtitle takes the original's place at once.

*Open in Edit Subtitles*, in the *Outputs* of the row in [Staged Files](/manual/tasks/staged-files#adjust-a-tasks-output), opens [Edit Subtitles](/manual/media-table/edit-subtitles) on the original, on the *Fix* step with the options of the run, so you can change an option or undo a change to one cue and apply it again. The new subtitle takes the place of the one that waits in *Staged Files*.

Unless *Finished Output* is *Always Wait*, the task copies the original subtitle to [the trash](/manual/tasks/trash) before it writes, in the folder of its title. [File History](/manual/tasks/file-history) records the fix as a new version of the subtitle, and *Restore* there, or *Restore Original* in the run's task monitor, puts the original back. The copy lasts as long as the trash keeps it. A run that stopped after it copied the original leaves that copy in the trash, and the next run takes it rather than copying the original again. A subtitle that is read only, or that another program has locked, fails on its own with the reason and stays as it was. A write that stops partway, as on a full disk, puts back what the file held.

## What it needs

<!-- task:needs dca621c0 -->

The fixer is part of Tabularr. It reads SRT and WebVTT files, which *Required Extensions* names, `srt` and `vtt` at the default. A preset or a schedule saved in Tabularr 0.2.0 or earlier that holds `srt` alone holds it because *Run Task* saved every value it showed, so it takes `srt` and `vtt` now. One saved with any other list of extensions keeps that list. {task:a5f62764} turns any other format into SRT first.

A Sonarr or Radarr import names the video it imported, so a trigger on import fixes the subtitle that came with the episode, such as `Show - S01E01.en.srt` beside `Show - S01E01.mkv`.

## Options

<!-- task:options dca621c0 -->

### The three presets

*Presets* in *Run Task* offers three ways to start. Each turns *Subtitle Cleaning* on, sets every fix switch, every number, *Advertisements*, *Remove Subtitle Credits*, and *Score Credit Words*, and leaves the other cleaning options as they are.

| Preset | What it changes from the defaults |
|---|---|
| *Safe Text Normalization* | *Subtitle Cleaning* on, and *Repair Timing Mistakes*, *Wrap Long Lines*, and *Merge Overlapping Cues* off, so only the text errors are repaired. No start or end moves, no line is wrapped, and no advertisement or credit is removed. |
| *Standard Fix* | *Subtitle Cleaning* and *Advertisements* on. Text errors and plain timing mistakes are repaired, advertisements are removed, only a row longer than *Wrap Length Threshold* is wrapped, and every credit stays. No cue is merged, split, or extended. |
| *Advanced One-Line Reshape* | Shapes each subtitle toward one wide row and rewrites its style: *Keep Line Breaks* off, *Wrap Length Threshold* 50, and *Subtitle Cleaning*, *Advertisements*, *Merge and Split Cues*, *Extend Short Cues*, *Unwrap Short Lines*, *Merge Fast Cues*, *Merge Duplicate Cues*, *Split Long Cues*, *Separate Lyrics*, *Separate SDH Cues*, *Move Lyrics to Top*, *Move SDH to Top*, *Lower Uncrowded Cues*, *Restyle Punctuation and Capitals*, *Remove Subtitle Credits*, and *Score Credit Words* on |

*Safe Text Normalization* and *Standard Fix* suit a subtitle from a disc or a streaming service, and neither changes a word, a punctuation mark, or a time that is not a mistake. *Advanced One-Line Reshape* suits a subtitle made by OCR or by a fan, and it changes nearly every cue of any subtitle.

[Task presets](/guides/tasks/task-presets) covers saving your own.

### Merge Duplicates Only

It is a mode rather than one more fix. When it is on, the fix runs the text steps and merges repeated cues, and skips every other step. It merges only while *Merge Duplicate Cues* and *Merge and Split Cues* are on as well, which they are not by default.

### Master switches

A master switch turns a group of steps on and off. While it is off, no step under it runs, whatever the step's own switch says, and the steps are folded away in *Run Task* and in the Fix step of *Edit Subtitles*.

| Master switch | Default | The steps under it |
|---|---|---|
| *Subtitle Cleaning* | Off | *Subtitle Languages to Clean*, *Advertisements*, and the text corrections |
| *Advertisements* | Off | The ad patterns, *Strings to Keep*, and *Strings to Remove* |
| *Merge and Split Cues* | Off | *Merge Fast Cues*, *Merge Duplicate Cues*, *Merge Overlapping Cues*, *Split Long Cues*, *Separate Lyrics*, *Separate SDH Cues*, and the removal of a cue with no words |
| *Merge Duplicate Cues* | Off | *Merge Duplicates Only* |
| *Wrap Long Lines* | On | *Keep Line Breaks* |
| *Unwrap Short Lines* | Off | *Join Dialogue Rows* |

*Extend Short Cues*, *Repair Timing Mistakes*, and the wrapping are not under *Merge and Split Cues*, so turning it off does not keep every time as it was. *Safe Text Normalization* does.

### Subtitle Cleaning

It is off by default and sits in the *Advanced* section with every cleaning option, because removing advertisements and credits is what {task:4b48ea81} is for. When it is on, the task also cleans each subtitle as {task:4b48ea81} does before any fix runs, and it never cleans after the fix. While it is off, no subtitle is cleaned. *Advertisements*, under it, turns the removal of advertisements on and off, while the text corrections still run. Because the text corrections run first, *Remove Malformed Timing Lines* takes the number and timing line of another cue out of a cue's text, such as `299 00:15: 00:15:14,145`, before the fix wraps or measures any line, so such a cue is never wrapped. A fix keeps every credit, such as `Subtitles by` and a name, while *Remove Subtitle Credits* and *Score Credit Words* are off, as they are by default, because a subtitle from a disc or a streaming service credits the people who made it as a fan subtitle does. [Clean Subtitle Files](/manual/subtitle-tasks/clean-subtitle-files#strings-to-keep-and-strings-to-remove) says how *Strings to Keep* and *Strings to Remove* match a cue.

### Repair Text Errors and Restyle Punctuation and Capitals

*Repair Text Errors* is on by default, and it repairs only what no correct subtitle holds, so a correct subtitle passes through it unchanged. It never leaves a bracket or a parenthesis open that the subtitle closed, so a stray bracket typed just before a closing one, as in `[tense music[]`, is removed and the closing bracket stays, giving `[tense music]`. A repair never hides or removes a word a player shows: a brace that opens no ASS tag becomes the bracket that closes it, so `{Heyman] Speed.` becomes `[Heyman] Speed.`, or is removed with its words kept, and an ASS tag left open, such as `{\an8 Where are you going?`, is closed right after its codes, also when its first code holds a number, as the color in `{\1c&HFFFFFF& Hello` does, when a word touches the code, as in `{\kfHello`, which becomes `{\kf}Hello`, and when the subtitle ends inside the code's values, as in `{\pos(320,`. When the codes stood between two words with no space, as in `1,000{\c&H00FF00&Hello`, the tag is closed with a space after it, so the words stay apart. A styling code that a wrap split over two rows, such as `{\pos(320,` with `50)}` on the next row, stays as it is. A number below the text of a cue is removed only when most cues of the subtitle end with their own number, as a broken subtitle that repeats each cue's number does, so a count or a score below one cue's text stays. A repair between two words keeps them apart, so `now{\an8 go` becomes `now{\an8} go` and `Hello[ ]there` becomes `Hello there`. No repair or restyle turns a half-written tag, such as the `<i` of `<i[ there > there`, into a tag that hides the words after it, so such a cue keeps every word on screen. *Restyle Punctuation and Capitals* is off by default, and it rewrites the spacing, punctuation, quotation marks, tags, and capital letters of every cue into one style. That suits a subtitle made by OCR or by a fan, and it changes a correct subtitle too, such as one that writes a dialogue dash without a space or goes on with a sentence in small letters after a dash. It also turns Greek text that a wrong character set broke, such as `Ξ“ΞµΞΉΞ±` for `Γεια`, back into the Greek it was, and it removes only a run of such text that cannot be turned back, because a byte of it was lost. It adds the bracket or the parenthesis that a cue leaves unpaired, but not where a brace was typed in its place, as in `{Heyman] Speed.`, because only *Repair Text Errors* turns that brace into the bracket. It writes no space inside an ASS styling code, so `{\pos(320,50)}` and `{\t(0,500,\frz360)}` stay as written, and it removes a font tag without the words after it, so `<font>Hello</font> there` becomes `Hello there`. It keeps the space between two words that only a styling code or a tag stands beside, so `Hello{\an8} [laughs]` stays two words on screen, and the space beside a brace that pairs with no other, so `Hello }{ world` keeps its words apart. It removes the space before a period or a comma, as in `Hello , world`, but keeps the space before a number written with a leading dot, so `a .45 caliber` and `go .5` stay as written. While both are off, the text stays as written, except for the text rewrites whose own switches are on.

### Keep Line Breaks and Wrap Long Lines

*Wrap Long Lines* wraps a row longer than *Wrap Length Threshold*, 80 characters by default, at a natural break. A subtitle from a disc or a streaming service writes rows of up to about 75 characters, so the default wraps none of them. *Keep Line Breaks*, on by default, leaves a cue's rows as they were written while each fits that length, and a row is measured without the spaces at its end. When *Keep Line Breaks* is off, the fix may also rebalance a cue whose two rows are very unequal. *Advanced One-Line Reshape* wraps at 50 characters, and *Safe Text Normalization* turns wrapping off altogether.

### Join Dialogue Rows

It puts a short cue of two speakers on one row, such as `- Hi. - Hello.`, so the cue covers a subtitle burned into the picture. It works only with *Unwrap Short Lines* on, which is its master switch, and both start off. The presets of {task:47b73511} turn them on for that purpose.

### The numbers

The numbers sit under *Advanced*, grouped as *Reading Speed*, *Timing*, *Merging*, *Splitting*, *Wrapping*, and *Placement*, and the defaults suit most subtitles. Every length is counted in characters, whatever the script, so a Russian or Hebrew cue reads at the same speed as an English one of the same length. The one that changes the most is *Target Reading Speed*, 15 characters a second: a cue's ideal time on screen is its length read at that speed, never less than *Minimum Cue Duration*, one second. *Extend Short Cues* and *Merge Fast Cues* both aim for it, and an extended or merged cue ends at least *Gap Between Cues*, 25 milliseconds, before the next one starts.

## What it skips

<!-- task:skips dca621c0 -->

A subtitle with a second name on disk, such as a file Sonarr hard-linked from its downloads, follows *Hard-Linked Files* on {page:Settings.Tasks}. At the default, *Edit a Copy*, the task gives the subtitle its own copy before it writes, so the other name keeps the original. *Skip* leaves the file with "The hard-linked file was skipped, because Hard-Linked Files is set to Skip", and the next run tries it again. A staged fix replaces the file later and leaves its links alone, so the setting applies only unless *Finished Output* is *Always Wait*.

A subtitle can also be a symbolic link, a name that points at a file kept somewhere else. Unless *Finished Output* is *Always Wait*, the task fixes it only when that file is in a library or a work folder too, and leaves a link to a file outside every library as it is, with the task monitor saying where it leads. A staged fix replaces the link itself and leaves the file it points to alone.

A subtitle outside *Subtitle Languages to Clean* is not skipped. Only its cleaning is, and the task monitor's log for the file says so.

## What overrides it

<!-- task:overrides dca621c0 -->

*Skip Processed Files* starts off for it, so a subtitle that Bazarr replaced after the last run is fixed again. A subtitle the task already fixed normally comes out the same on a second run and is left with *The subtitle needs no fix*. [A second fix can still change a few cues](#a-second-fix-can-still-change-a-few-cues) says when it does not.

## Pitfalls and quirks

### A fix that keeps less than half the cues is refused

A subtitle of more than 10 cues whose fix would keep less than half of them is left as it was, and the log for the file says how many, such as "The fix would keep 1 of 120 cues." A clean that reads nearly every cue as an advertisement does that. Check the file's cues and the cleaning options before running it again. A subtitle of 10 cues or fewer may lose any share short of all of them.

### A second fix can still change a few cues

With *Merge Fast Cues* and *Split Long Cues* both on, a cue that reads too fast can be split in two, and a second fix then joins the two halves and splits them again at a slightly different time. *Merge Duplicate Cues* can also join two repeats on a second fix when a later step shortened one of them. Each case moves a time, a cue boundary, a row break, or a speaker dash, and changes no word. Most subtitles stay as they are on a second fix.

### The defaults repair, and the shaping choices are off

*Standard Fix* keeps your line breaks and leaves the switches that reshape a subtitle off, such as *Merge and Split Cues*, *Extend Short Cues*, *Unwrap Short Lines*, and the moves to the top. So two cues meant to show at once stay two cues, and a cue too short to read keeps its time. A subtitle that looks crowded or blinks past after a run may need *Advanced One-Line Reshape*, which turns them on.

### The OCR repairs follow the language of the subtitle
<!-- earlier name: the-english-ocr-repairs-follow-the-language-of-the-subtitle -->

*Repair Text Errors* repairs the letters and signs that OCR misreads in English, French, Swedish, and Spanish text, the same repairs {task:38fe7369} makes when it reads an image-based subtitle, so a subtitle that a person or another program read with OCR gets them too. Each repair changes only text that no correct subtitle holds:

| Read as | Written as |
|---|---|
| `l'm`, `\|'m`, `/'m`, `l have`, `\| think`, `-l can't`, `I-l was`, `l...`, a lone `i` | `I'm`, `I have`, `I think`, `-I can't`, `I-I was`, `I...`, `I` |
| `lcan't`, `lsn't` | `I can't`, `Isn't` |
| `lwant`, `lthink`, `lwill` | `I want`, `I think`, `I will` |
| `lt's`, `ls`, `ln`, `lf`, `lnspector`, `lmpossible` | `It's`, `Is`, `In`, `If`, `Inspector`, `Impossible` |
| `1t`, `I-1 see`, `l1 think` | `It`, `I-I see`, `I think` |
| `[ON TVI:`, `[ Screaming \|` | `[ON TV]:`, `[ Screaming ]` |
| `I'l`, `I'lll`, `willl` | `I'll`, `will` |
| `Hey!1l`, `youl!`, `How dare youl` | `Hey!!!`, `you!!`, `How dare you!` |
| `yOu`, `yOur` | `you`, `your` |
| `S0`, `SO0`, `everyb0dy` | `So`, `everybody` |
| `I'am`, `Iam here`, `itis`, `ofthe` | `I'm`, `I am here`, `it is`, `of the` |
| `Dont`, `Didnt`, `didn . t` | `Don't`, `Didn't`, `didn't` |
| `lan` | `Ian` |
| `= \[e}`, `2 \\[o}`, `= \[e]`, `= \[e} sir`, `\[o]!` | `- No.`, `- No,`, `- No, sir`, `- No!` |

An `l` at the start of a word becomes `I` only when Tabularr's list of common English words holds the word it makes, so a name such as `lwabe` stays. Words that look like a misreading stay as they are, such as `li'l`, `Hell!`, the name `McOwen`, a season such as `S0 E1`, the name `Iam` before a capital, a Roman numeral such as `VIII` written `Vlll`, and `cant`, `wont`, `Ill`, and `Id`, which are words without their apostrophe.

French, Swedish, and Spanish text get the repairs of their own language:

| Language | Read as | Written as |
|---|---|---|
| French | `ll est`, `\|! fait`, `lls sont` | `Il est`, `Il fait`, `Ils sont` |
| French | `Mais ll faut`, `Que fait-ll`, `où lls sont` | `Mais il faut`, `Que fait-il`, `où ils sont` |
| French | `Ily a`, `s'ily a` | `Il y a`, `s'il y a` |
| French | `lci`, `lmpossible`, `ltalie` | `Ici`, `Impossible`, `Italie` |
| French | `assis lvl`, `sortir d'lvl` | `assis ici`, `sortir d'ici` |
| French | `Je I'ai vu`, `I'homme` | `Je l'ai vu`, `l'homme` |
| French | `Ca va`, `comme ca` | `Ça va`, `comme ça` |
| French | `Ft alors` | `Et alors` |
| Swedish | `SOm` | `Som` |
| Swedish, Spanish | `g0tt`, `s0y` | `gott`, `soy` |
| Spanish | `iVamos!`, `-iNo, que es para el viaje!` | `¡Vamos!`, `-¡No, que es para el viaje!` |
| French, Swedish, Spanish | `= \[e}`, `a \\[o} señor` | `- No.`, `- No, señor` |

The French repair of `Ca` and `ca` also restores a cedilla that a person left out when typing the subtitle, and not only one OCR misread, because a French subtitle without its cedilla is wrong whoever wrote it. French text keeps `Louis II`, `5 lbs`, `lvl` where it is short for level, as in `lvl 20` or `mon lvl`, an English `I'm` inside a French line, `CA` in capitals, and the abbreviation `ca.` before a year. Spanish writes a small `i` before a capital as `¡` only where the line, or a later line of the same cue, ends in an exclamation mark, and keeps names that start that way, such as `iPhone`, `iPad`, and `iTunes`.

Each subtitle gets the repairs of the language its text reads as, whatever its name says, so an English subtitle named `.fr.srt` gets the English repairs and never the French ones. When the text is too short or too mixed to tell its language, the name decides, and the *Text errors* alert of [New Subtitles](/manual/media-table/new-subtitles) counts the repairs of the same language: a subtitle named `.en.srt` gets the English repairs, and so does one named `.enm.srt`, the code for Middle English, which some releases give English subtitles. A subtitle in a language with no list, such as an Italian one, keeps `i ragazzi` as it is, and a subtitle too short to tell whose name says no language gets no repairs.

### Lost music notes come back as notes

A subtitle saved in an encoding that has no music note, such as Windows-1252, gets a question mark wherever a `♪` was, so its sung cues read `?if it told that i love` or `?Boys and things that come dime a dozen ?`. *Repair Text Errors* writes those question marks as `♪` again, in a subtitle whose text reads as English, or whose name says English where the text is too short to tell, and only when the whole subtitle shows that its notes were lost: at least three lines start with a question mark before a word, no cue holds a music note, though a lyric written between `#` signs may, and no question mark stands inside a word, as one does in `don?t` when the apostrophes were lost too. It turns a question mark that starts a word, one that stands alone after a space at the end of a line or between words, and a line of two or more question marks alone into notes. A real question mark stays, such as the first one in `doing to me? ?`, the one in `What?!`, and a cue that holds a single `?`. A subtitle in another language keeps every question mark, because in Spanish a question mark at the start of a line is more likely a lost `¿`, and in French a lost capital with an accent, such as `?a` for `Ça`.

### Restyle Punctuation and Capitals changes correct text

*Restyle Punctuation and Capitals* writes `"` for `“` and `”`, and `'` for `’`, adds a space after a dialogue dash, and capitalizes a word that follows a dash or a cue that ended a sentence. A subtitle from a disc or a streaming service often writes these on purpose, such as `-Yeah.` for a second speaker, or a small letter where a sentence goes on from the cue before, so the restyle changes it. Only *Advanced One-Line Reshape* turns it on, and the change shows in *Edit Subtitles* as *Restyle Punctuation and Capitals*.

### Treat Italics as SDH also converts speech

Subtitles use italics for sound descriptions, and also for speech from off screen, a narrator, or a phone. *Treat Italics as SDH* turns every italic span into a bracketed description, so `<i>Where are you?</i>` from a phone becomes `[Where are you?]`. Turn it on only for a subtitle that uses italics for sounds alone.

### Remove Chinese Characters also removes Japanese kanji

Japanese writes many words with the same characters, so *Remove Chinese Characters* deletes them from a Japanese subtitle too.

### Translator notes go before parentheses become SDH

*Remove Translator Notes* deletes a note such as `(T/N: a pun)` before *Treat Parentheses as SDH* runs, so with both on the note is gone rather than turned into `[T/N: a pun]`.

## Examples

### Standard Fix

A subtitle with a cue too short to read, a row too long for the screen, an escape code, a cue that runs into the next one, and a cue out of order. With the defaults:

```srt
1
00:00:01,000 --> 00:00:01,400
Hi.

2
00:00:04,000 --> 00:00:06,000
This line is far too long to sit on one row of the screen at once, so the fix wraps it.

3
00:00:07,000 --> 00:00:09,000
Tom &amp; Jerry are here.

4
00:00:08,500 --> 00:00:10,000
It’s “fine”.

5
00:00:15,000 --> 00:00:17,000
See you tomorrow.

6
00:00:12,000 --> 00:00:14,000
-Where were you?
-Out.
```

becomes

```srt
1
00:00:01,000 --> 00:00:01,400
Hi.

2
00:00:04,000 --> 00:00:06,000
This line is far too long to sit on one row
of the screen at once, so the fix wraps it.

3
00:00:07,000 --> 00:00:08,500
Tom & Jerry are here.

4
00:00:08,500 --> 00:00:10,000
It’s “fine”.

5
00:00:12,000 --> 00:00:14,000
-Where were you?
-Out.

6
00:00:15,000 --> 00:00:17,000
See you tomorrow.
```

| Cue | Step | Why |
|---|---|---|
| This line is far too long | *Wrap Long Lines* | 87 characters is longer than the 80 of one row |
| Tom & Jerry are here. | *Repair Text Errors* | `&amp;` is an escape code for `&` |
| Tom & Jerry are here. | *Repair Timing Mistakes* | It ran into the next cue at the same place for a quarter of its time, so it ends where the next one starts |
| Where were you? | *Repair Timing Mistakes* | It started before the cue above it, so it moves into order |

`Hi.` keeps its 400 milliseconds, because *Extend Short Cues* is off. The curly quotes and the dialogue dashes without a space stay as written, because *Restyle Punctuation and Capitals* is off.

### Cleaning first

A run with *Subtitle Cleaning* and *Advertisements* on, as *Standard Fix* has them, also removes an advertisement before the dialogue, because the subtitle is English.

```srt
1
00:00:00,500 --> 00:00:03,000
Subtitles by explosiveskull
www.OpenSubtitles.org

2
00:00:05,000 --> 00:00:07,000
We should go.

3
00:00:07,100 --> 00:00:09,000
Now.

4
00:00:10,000 --> 00:00:13,000
I never thought
I would see this place again.
```

becomes

```srt
1
00:00:05,000 --> 00:00:07,000
We should go.

2
00:00:07,100 --> 00:00:09,000
Now.

3
00:00:10,000 --> 00:00:13,000
I never thought
I would see this place again.
```

It loses its first cue, and the dialogue is numbered from 1. Nothing else changes, and *Keep Line Breaks* keeps the last cue's two rows. The task monitor's line says what the cleaning removed.

Had the subtitle held the advertisement and one line of dialogue, the task would write that one line alone, as it writes a forced subtitle of one sign.

### Standard Fix against Advanced One-Line Reshape

```srt
1
00:00:01,000 --> 00:00:03,000
Where are
you going?

2
00:00:04,000 --> 00:00:05,000
[DOOR SLAMS] Get back here!

3
00:00:05,000 --> 00:00:05,600
No.

4
00:00:05,700 --> 00:00:06,300
Not now.
```

*Standard Fix* leaves it as it is, with *The subtitle needs no fix*. It keeps:

- both rows of the first cue
- the sound description beside the dialogue
- the two short cues as they are timed

*Advanced One-Line Reshape* extends the two short cues, `No.` to 05,675, 25 milliseconds before `Not now.`, and `Not now.` to 06,700, a full second. It also puts the first cue on one row and gives the sound description a cue of its own at the top of the screen:

```srt
1
00:00:01,000 --> 00:00:03,000
Where are you going?

2
00:00:04,000 --> 00:00:05,000
{\an8}[DOOR SLAMS]

3
00:00:04,000 --> 00:00:05,000
Get back here!
```

The `{\an8}` tag asks the player to show the cue at the top. Cues 2 and 3 share their times, which a Matroska track shows together and an MP4 cannot. {task:2b024fe0} handles that case.

### A forced subtitle of one sign

`Show - S01E01.en.forced.srt` holds one cue that flashes past in 300 milliseconds:

```srt
1
00:01:12,000 --> 00:01:12,300
POLICE
```

At the defaults the task leaves it as it is, with *The subtitle needs no fix*. With *Extend Short Cues* on, it stays on screen for the minimum of one second, until `00:01:13,000`, and the task monitor's line says "Fixed the subtitle".

### A French subtitle

`Show - S01E01.fr.srt` keeps its `l'`, which an English subtitle would have read as a misread `I`, because its name says French. *Subtitle Cleaning* passes it over, since French is outside *Subtitle Languages to Clean*, and at the defaults the task leaves it with *The subtitle needs no fix*:

```srt
1
00:00:01,000 --> 00:00:03,000
C'est l'homme. L'heure est venue.

2
00:00:04,000 --> 00:00:06,000
Les enfants sont partis.
```

With *Extend Short Cues* on, the fix extends the first cue to fit its reading time, so it ends at 03,200, and every word stays as written.
