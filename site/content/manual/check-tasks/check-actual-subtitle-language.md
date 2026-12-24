---
title: Check Actual Subtitle Language
description: Check Actual Subtitle Language reads the text of each subtitle and lists the ones whose words read as another language than their tag, such as an English track tagged French.
order: 6
covers:
  - task:1a61c5be
  - src/Tasks/User/Check/CheckSubtitleLanguages.php
  - src/MediaProcessing/Subtitles/Analysis/Language/LanguageTagChecker.php
help:
  - task:1a61c5be
---

## When to use it

Reach for it when a player offers the wrong subtitle for a language, or a release is known to tag its tracks carelessly. It points at the mislabeled subtitles and changes no tag itself.

## What it does

A subtitle's language tag decides which track a player picks. A track muxed with the wrong tag, or a file named `.fr.srt` that holds English, is offered for the wrong language, and the right one may look missing.

The task reads each subtitle's text, decides which language the words are in, and compares it with the tag. A subtitle that reads clearly as another language is listed with the language it reads as. You then fix the tag, for example with {task:c89a360c} for an embedded track or {task:007417ad} for a file.

## How it works

<!-- task:summary 1a61c5be -->

1. For a video, it finds the subtitle files beside it that share its name and the text tracks inside it, or only one of the two when *Subtitle Sources* says so. A subtitle file selected on its own is checked as well.
2. It keeps the subtitles whose format is in *Subtitle Formats to Check* and whose tag is in *Tagged Languages to Check*.
3. It extracts each embedded track it keeps, with mkvextract for an MKV and with FFmpeg for any other container, and reads each subtitle file as it is. An MP4's or an M4V's timed text track is extracted as SRT, so `srt` in *Subtitle Formats to Check* covers it.
4. It reads which language the text is in and compares it with the tag. Only a clear reading counts: a subtitle whose text is too short or too mixed to decide is passed over, and so is one tagged in a language the check cannot read.
5. A subtitle that reads as another language is flagged, and so is an untagged one that reads clearly as one language. The flagged subtitles are listed in the *Reads As* column, such as "Track 3: Tagged French, but the text reads as English".
6. With *Copy Flagged to Trash* on, a copy of each flagged embedded track goes to the trash, so you can open it and read it. A dry run copies none.
7. A file with no flagged subtitle says whether the text of its subtitles matches their tags, such as "The subtitle's text matches its English tag" for one subtitle or "Every subtitle's text matches its language tag" for several. When it has more than one, or one the check could not judge, a line below the result answers for each subtitle, such as "Track 4: Tagged French, but the language of the text could not be told". A file with a subtitle the check could not judge is listed as *Blocked*, because nobody knows yet whether that subtitle matches its tag. When it could judge none of them, the result says why, such as "The language of the text could not be told", or counts the subtitles and the reasons when those differ, such as "2 subtitles could not be judged, for 2 different reasons". When the check left some of the file's subtitles out, another line says how many, such as "The check left out 2 subtitles, because their language or format is not in Tagged Languages to Check or Subtitle Formats to Check".
8. A blank subtitle is one with no cues, or whose every cue holds only spaces, zero-width spaces, or markup, such as the track {task:e14e526a} adds where a video's subtitles are burned into the picture. Nothing in it can disagree with its tag, so the check reads no language in it and never lists it as *Blocked*. A file whose only subtitle is blank reads "The subtitle is blank, so it has no language to check", and a file whose subtitles are all blank reads "Every subtitle is blank, so none has a language to check", each listed as *Skipped*. Beside other subtitles, a blank one leaves the result the others give, and a line below the result names it, such as "Track 2: The track is blank, so it has no language to check".

{page:NewSubtitles} reads the text of each new text subtitle with the same detection and the same rule for a clear reading, and a subtitle this task would list as reading as another language shows an alert there, such as "Reads as French". The page never flags an untagged subtitle, and never reads an image subtitle.

Each subtitle file is read once per run, even when a run reaches it both from its video and on its own. A mislabeled one is listed under the file that reaches it first. The other is listed as *Skipped* with "A subtitle's text does not match its language tag, as listed under" and that file's name.

### Undo

It changes no subtitle and no video, so a run leaves nothing to undo. Nothing waits in [Staged Files](/manual/tasks/staged-files), and no version is added to a file's [File History](/manual/tasks/file-history). The copies *Copy Flagged to Trash* puts in [the trash](/manual/tasks/trash) are extra files beside the originals, and the trash deletes them when they expire.

## What it needs

<!-- task:needs 1a61c5be -->

An embedded track is extracted before it is read, so a video needs mkvextract for an MKV, MKA, MKS, or WebM, and FFmpeg for any other container. Subtitle files need no tool.

## Options

<!-- task:options 1a61c5be -->

### Tagged Languages to Check

The default checks English and untagged subtitles, `en` and `und`. `und` covers a track with no language tag and a file whose name gives none. Add the languages your library holds, or leave the list blank to check every subtitle.

### Copy Flagged to Trash

The option is off by default and sits in the *Advanced* section. Turn it on to read a flagged embedded track: each one is also copied to the trash as a subtitle file of its own, which you can open in a text editor. No file in a library changes. When the trash's disk has no room for a copy, the track is listed all the same, and the {page:Settings.Events} says how much room the copy needs.

### Logged Cues Per Subtitle

The run log shows the first cues of each flagged subtitle, up to this many, each after its start time, so you can see what the subtitle says without opening it.

## What it skips

<!-- task:skips 1a61c5be -->

A subtitle outside *Subtitle Formats to Check* or *Tagged Languages to Check* is left out, and the report does not mention it. A video left with no subtitle to read is listed as *Skipped*, with "No subtitle found" when it has none, and with "The check leaves out every subtitle, because each one's language or format is not in Tagged Languages to Check or Subtitle Formats to Check" when it has some, all outside those options. A video with one such subtitle, or a subtitle file run on its own, reads "The check leaves out the subtitle" in the same way. A video whose subtitles could not be read is *Failed*, such as with "Could not read the subtitle file". When only some could not be read, the report says how many. A video whose folder Tabularr may not list is checked by its tracks alone. When they are fine, the report says "The folder could not be listed, so no subtitle file was checked", and a video with no track to check is *Failed* with that reason.

## What overrides it

<!-- task:overrides 1a61c5be -->

*Skip Processed Files* starts off, so a second run reads every subtitle again. *Dry Run* lists the same subtitles and saves no copy to the trash.

## Pitfalls and quirks

### An untagged subtitle is flagged when it reads clearly

A track tagged `und`, or a file whose name gives no language, has no tag to agree with. When its text reads clearly as one language, it is flagged with that language, such as "Track 4: Has no language tag, and the text reads as English", so you can give it the tag. Take `und` out of *Tagged Languages to Check* to check tagged subtitles only.

### Short subtitles are rarely flagged

Tabularr is sure of most languages from about 20 lines of dialogue on. Indonesian, Malay, and Serbian in Latin letters need about 60 lines, and Croatian up to 200. A forced track of a few signs, or a subtitle of names and numbers, has too few words for a clear reading, so it passes whatever its tag.

### Some languages are never compared

Tabularr reads text in these languages: Afrikaans, Albanian, Amharic, Arabic, Armenian, Azerbaijani, Basque, Belarusian, Bengali, Bosnian, Breton, Bulgarian, Burmese, Catalan, Chinese, Croatian, Czech, Danish, Dutch, English, Esperanto, Estonian, Faroese, Finnish, French, Galician, Georgian, German, Greek, Gujarati, Haitian Creole, Hebrew, Hindi, Hungarian, Icelandic, Indonesian, Irish, Italian, Japanese, Kannada, Kazakh, Khmer, Korean, Kurdish, Kyrgyz, Lao, Latin, Latvian, Lithuanian, Luxembourgish, Macedonian, Malay, Malayalam, Maltese, Maori, Marathi, Mongolian, Nepali, Norwegian Bokmål, Norwegian Nynorsk, Pashto, Persian, Polish, Portuguese, Punjabi, Romanian, Russian, Serbian, Sinhala, Slovak, Slovenian, Spanish, Swahili, Swedish, Tagalog, Tajik, Tamil, Telugu, Thai, Turkish, Ukrainian, Urdu, Uzbek, Vietnamese, Welsh, and Yiddish.

A subtitle tagged in another language is passed over. With *Log Per-File Reasoning* on, the run log says the check cannot read its tag. A text in another language, such as Occitan or Frisian, is not taken for the closest one in the list, so it is passed over too, whatever its tag.

### Close languages can read alike

Languages that share most of their words need more text before Tabularr is sure which one it reads. Bosnian is the hardest to tell, because its words are those of Croatian and Serbian, so a subtitle in Bosnian is often passed over. A Bosnian tag also agrees with a text that reads as Croatian or Serbian, and the tag `no` agrees with both written forms of Norwegian, Bokmål and Nynorsk. Cantonese reads as Chinese. Read the cues of each subtitle in the run log before you change a tag.

## Examples

A movie with an English track tagged French, an English file named for Spanish, and a correctly tagged track, with *Tagged Languages to Check* set to `en`, `fr`, `es`, and `und`. At the default `en` and `und`, the French track and the Spanish file are left out, and the movie reads "The subtitle's text matches its English tag".

| Subtitle | Tag | Reads as | Result |
|---|---|---|---|
| `Movie (2010).es.srt` | `es` | English | Flagged as "Movie (2010).es.srt: Tagged Spanish, but the text reads as English" |
| Track 2 | `fre` | English | Flagged as "Track 2: Tagged French, but the text reads as English" |
| Track 3 | `eng` | English | Passed |

The video's line in the task monitor joins both, files beside the video first, "Movie (2010).es.srt: Tagged Spanish, but the text reads as English; Track 2: Tagged French, but the text reads as English", under the result *Mislabeled*. The track numbers count the file's streams from 0, as mkvmerge numbers them, so a movie with one video and one audio track numbers its subtitles from 2, in an MP4 as in an MKV.

A video whose only English track reads as English is listed under *Matches tag* with "The subtitle's text matches its English tag". A subtitle file run on its own needs no name in its line, so an English file named for Spanish reads "Tagged Spanish, but the text reads as English".

A video with no subtitle is listed as *Skipped* with "No subtitle found". A video with only an image track, such as a PGS subtitle, is listed as *Skipped* too, with "The check leaves out the subtitle, because its language or format is not in Tagged Languages to Check or Subtitle Formats to Check".
