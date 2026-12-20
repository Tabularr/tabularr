---
title: Matcher Calibration
description: Matcher Calibration measures how well matching by name finds the right TMDB title, by hiding your library's IDs from the matcher and grading its answers by them. It changes nothing in the library.
order: 59
covers:
  - task:afd4e3e8
  - src/Tasks/System/MatcherCalibrationSystemTask.php
  - src/MetadataProvider/Calibration
  - src/MetadataProvider/Matching
  - src/Web/Views/pages/developer/matcher-calibration.php
help:
  - task:afd4e3e8
---

## When to use it

Use it when you work on how Tabularr matches a title to TMDB by its name, and want to know whether a change makes matching better or worse before it reaches anyone's library. It is a developer tool, and it runs only while `development_mode` is `true` in `config.json`.

## What it does

A title with no TMDB ID from its folder, Sonarr, Radarr, or a media server has to be matched by its name and year, and nothing tells you how often such a match is right. Most of your titles do have an ID, so the task searches for them as if they did not, and checks every answer against the ID it hid.

<!-- fold What is "matching by name"? -->
TMDB is a free online database of movies and series. When a title has no TMDB ID, Tabularr searches TMDB for the title's name and picks the result whose title, year, seasons, runtime, and original language match your files best. A pick is accepted when its score reaches 0.85, it leads the next result by 0.10, and its title alone scores at least 0.90. Anything closer is left for a person to review.
<!-- /fold -->

## How it works

<!-- task:summary afd4e3e8 -->

1. It picks the titles: a sample drawn evenly across kinds, library paths, decades, and languages, every movie and series, or one library path.
2. It builds the answer key from the IDs your folders and connections hold. A title whose sources name two different TMDB IDs is set aside rather than graded. Two TVDB or IMDb IDs set it aside only when the TMDB ID is looked up from them.
3. It searches TMDB for each title under each name style you chose, with the IDs hidden from the matcher, and reads the details of the best three results, and of any other result that would lead the list without having been read. A name that finds nothing is searched again in these forms, in this order:
   1. without its year
   2. with a bracketed release tag such as `[YTS.MX]` cut from either end
   3. as the part before ` AKA `, and then as the part after it
   4. with a country tag such as `(CN)` cut
   5. with its punctuation read as spaces
   6. with the part after ` - ` cut
   7. with `and` written `&`, or the reverse

   TVDB is also searched by the name's first four words, because its search finds nothing for many long names. A folder name Sonarr cut with `...` is searched by the part before the cut.
4. It grades each answer against the key by the same rule a scan uses to accept a match, and records every TMDB answer, so a rescore searches TMDB for nothing. A rescore of a run recorded before Tabularr read the details of a result that leads its list unread asks TMDB for those details once and records them, so it grades every title as a scan would. {task:748b6b6d} deletes answers and runs older than 180 days, because TMDB's terms allow its data to be kept for six months.

### Undo

It changes no file and writes nothing to the library, so there is nothing to undo.

## What it needs

<!-- task:needs afd4e3e8 -->

It needs a TMDB connection that is turned on, and `development_mode` set to `true` in `config.json`. *Run Task* does not offer it. Start it from the command line, and read its results on {page:Settings.Developer}, where *Rescore* grades a run again.

```console
$ php bin/run.php --run matcher-calibration --option sample_size=2000 --option name_styles=as_named,no_year
```

<!-- fold What is development_mode? -->
`development_mode` is a switch in Tabularr's `config.json` file that shows pages and tasks meant for people working on Tabularr itself. With it off, this task refuses to start and its results page answers as a page that does not exist.
<!-- /fold -->

## Options

<!-- task:options afd4e3e8 -->

*ID Hiding Level* set to `full` hides every ID from the matcher. Set to `folder`, it hides only the ID in the folder name, so a title Sonarr, Radarr, or a media server already names is answered by them, as it is in a real scan. *Run to Rescore* grades an earlier run again with the current weights and thresholds.

*Search Name Styles* searches for each title under each style it lists. A style is a way a person names a folder, so the run measures the matcher on names messier than the ones Sonarr and Radarr write:

| Style | What it makes of `The Office (US) (2005)` |
|---|---|
| `as_named` | `The Office (US) (2005)` |
| `no_year` | `The Office (US)` |
| `release_name` | `The.Office.US.S01-S09.1080p.WEB-DL.x264-GROUP` |
| `lower_case` | `the office us`, in small letters and without punctuation |
| `article_moved` | `Office (US), The (2005)`, with The, A, or An moved to the end |
| `localized` | The title's name in its original language, with its year |
| `typo` | The name with one letter dropped or two letters swapped |

## What it skips

<!-- task:skips afd4e3e8 -->

Music is left out, because albums have no TMDB ID. A name style that would not change a title's name, such as `article_moved` for a title that does not start with The, A, or An, skips that title.

## What overrides it

<!-- task:overrides afd4e3e8 -->

It has no schedule. It reads the library as it is and writes nothing back.

## Pitfalls and quirks

### A wrong answer can be a wrong ID in your library

When a folder and Radarr both name the wrong title, the answer key is wrong too, and a correct match is graded as wrong. The cause *File matches another* marks the case where your file's runtime matches the accepted title rather than the ID you hold.

### A pick with no key is graded by its links

When no ID your library holds leads to the provider's own record, the answer key has no ID to grade a pick by. The pick's own page then decides: it is *Accepted, right* when it links an IMDb or TMDB ID your library holds for the title, and *Accepted, wrong* when it links only other IDs where your library holds one. A pick that links none is listed as *Accepted, cannot be checked*, not as wrong. Most of these are TVDB movies, because TVDB holds no record for about one movie in thirteen that TMDB holds.

### A provider can hold one title twice

TVDB sometimes holds a film under two records, or its record for your film carries another film's name. A pick of the other record is *Accepted, duplicate record* in two cases:

- The record links an IMDb or TMDB ID your library holds for the title.
- The record links no other ID, has the name of the record the key expects, and one of the two has no year.

Any other pick of another record stays *Accepted, wrong*. The results list the IDs each candidate links to, and mark with *named* each ID your library holds.

### Adult titles are searched too

TMDB hides titles it marks as adult from a search unless it is asked for them. The matcher asks, because it matches files you already have, and some films in a library are marked adult on TMDB.

### TMDB's search is exact about spelling

TMDB answers nothing for a name with one letter wrong, so the `typo` style leaves most titles with no candidate.

## Examples

On the development copy of the library, a sample of 2,000 titles searched as named.

```text title="Closing line"
Calibration run 2 finished: 4640 requests sent, 1944 answered from the record. 2,000 titles graded.
```
