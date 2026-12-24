---
covers:
  - src/MediaProcessing/Subtitles/Inventory
  - src/MediaProcessing/Subtitles/Extraction/EmbeddedText
  - src/MediaProcessing/Subtitles/Analysis
  - src/MediaProcessing/Subtitles/Cleaning
  - src/MediaProcessing/Subtitles/Fixing
  - src/MediaProcessing/Subtitles/Conversion
  - src/MediaProcessing/Subtitles/Cover
  - src/MediaProcessing/Subtitles/Naming
  - src/MediaProcessing/Subtitles/Timing
  - src/MediaProcessing/Subtitles/Parsing
  - src/MediaProcessing/Subtitles/Embedding
  - src/MediaProcessing/Subtitles/Received
  - src/MediaProcessing/Subtitles/Checks
  - src/Tasks/SubtitleChecks/ReadNewSubtitlesDuty.php
  - src/Tasks/System/ReadNewSubtitlesSystemTask.php
  - src/Tasks/Execution/Models/SubtitleCleaningTaskOption.php
  - src/Tasks/SubtitleApply
  - src/Tasks/User/Subtitles
  - src/Web/Services/SubtitleManager
  - src/Web/Controllers/SubtitleManagerController.php
  - src/Web/Controllers/SubtitlePreviewController.php
  - src/Web/Controllers/SubtitleApplyController.php
  - src/Web/Controllers/ReceivedSubtitleController.php
  - src/Web/Routing/SubtitleManagerRoutes.php
  - src/Web/Routing/SubtitlePreviewRoutes.php
  - src/Web/Views/partials/subtitle-manager.php
  - src/Web/Views/partials/subtitle-manager-tree.php
  - src/Web/Views/partials/subtitle-step.php
  - src/Web/Views/partials/_cue-diff.php
  - src/Web/Views/partials/_diff-kinds.php
  - src/Web/Presenters/Diff
  - web/assets/js/app/subtitle-manager.js
  - web/assets/js/app/subtitle-tree.js
  - web/assets/js/app/subtitle-filters.js
  - web/assets/js/app/received-subtitles.js
  - web/assets/js/app/subtitle-preview.js
  - web/assets/js/app/subtitle-step-table.js
  - web/assets/js/app/subtitle-diff.js
  - web/assets/js/app/diff-view.js
  - web/assets/css/app/diff-view.css
  - web/assets/js/app/subtitle-step-options.js
  - web/assets/js/app/subtitle-step-layout.js
  - web/assets/js/app/subtitle-step-player.js
  - web/assets/js/app/subtitle-step-rows.js
  - web/assets/js/app/subtitle-audio.js
  - web/assets/js/app/subtitle-step-sync.js
  - web/assets/js/app/subtitle-step-convert.js
  - web/assets/js/app/subtitle-step-cover.js
  - web/assets/js/app/subtitle-fonts.js
---

# Edit Subtitles

Edit Subtitles is one modal for every subtitle a video has, external or embedded. It opens on
one video, a selection of videos, a title folder, or a subtitle file. A mixed selection of
files and title folders resolves to their videos without repeats. A subtitle file opens
its containing folder so the matching video and sidecar appear together, with its row checked,
previewed, and in view. Step 1 selects
subtitles and spot checks them against the video. Step 2 configures one action, previews its
result, and launches it as a task. Nothing is written before Apply.

This document is the contract the code keeps.

## Contents

- [Sources and identity](#sources-and-identity)
- [The inventory](#the-inventory)
- [The embedded text cache](#the-embedded-text-cache)
- [Edit Tracks analysis](#edit-tracks-analysis)
- [The preview contract](#the-preview-contract)
- [The language of a text](#the-language-of-a-text)
- [The SRT readers](#the-srt-readers)
- [Cleaning options](#cleaning-options)
- [Plans and the apply router](#plans-and-the-apply-router)
- [Tasks](#tasks)
- [ASS tags in SRT](#ass-tags-in-srt)
- [Changes by hand](#changes-by-hand)
- [Label](#label)
- [Basic Sync](#basic-sync)
- [Subtitle checks](#subtitle-checks)
- [Routes](#routes)
- [Front end](#front-end)
- [Measurements](#measurements)
- [Limits](#limits)

## Sources and identity

A subtitle source is one of two kinds, and every layer names it by one key,
`SubtitleSource::key()`. A track a run wrote into a copy of the video that waits in Staged Files
is an embedded source of its own key, because it is in another file than the video's tracks.

| Kind | Key | Staleness check |
|---|---|---|
| External | `external:<video id>:<subtitle path>` | Size and mtime of the subtitle file |
| Embedded | `embedded:<video id>:uid:<unique id>`, or `embedded:<video id>:order:<stream order>` for a track with no UID | Size and mtime of the video |
| Track of a waiting copy | `staged:<video id>:<staged row id>:track:<place among the copy's subtitle tracks, from 0>` | Size and mtime of the copy, as the Edit step read it |

- A preview and a plan entry carry the key and the fingerprint the preview read. The task
  refuses an entry whose fingerprint changed since, with "{file} changed after Edit Subtitles
  read it, so it was left as it is. Open it in Edit Subtitles again" in the file's report,
  because the user approved a result that no longer applies. Edit Subtitle Files, Clean
  Subtitle Files, and Fix Subtitle Files say it in the run's closing line too, through
  `ChangedFilesNote`, and compare the fingerprint again once they hold the file, in place of the
  two-minute wait for a recently written file, as FILE_USE.md "A plan from Edit Subtitles" says.
  Once such a run the dialog started has ended, `GET /ui/subtitles/changed` answers the same
  sentence from the run's file list, which `SubtitleChangedFiles` reads, and the dialog shows it
  in a warning toast. The fingerprint
  is checked first, so a changed file gets that reason even when its entry also carries
  Keep or Remove choices a task other than Clean Subtitle Files refuses.
- An embedded track is numbered by its stream order, as mkvmerge and MKVToolNix number it,
  in the tree, the preview, and the task reports.
- A run that writes a video again gives it a new `media_files` ID, and so new keys for its
  subtitles. An open dialog goes on under them, as
  [A file that is replaced while the dialog is open](#a-file-that-is-replaced-while-the-dialog-is-open)
  says. The router refuses a key that no subtitle took over with "This subtitle is no longer listed
  for its video."
- A fingerprint also names the text a page read, as `SourceFingerprint::ofText()` writes it, so an
  edit is compared with the text itself where the size and the time of its file changed. The byte order
  mark and the kind of line endings are left out of it, because a run that copies a track into another
  container may change both and changes no cue.

## The inventory

`SubtitleInventoryService` answers which subtitles each video in a scope has, without
probing a file.

- Embedded tracks come from `mediainfo_text_tracks`, the stored MediaInfo record.
- External files come from one directory listing per folder in the scope, read once through
  `SubtitleFolderLister` and matched to the folder's videos by `VideoMatcher`.
- A file whose stem matches no video is matched by episode evidence such as `S01E04` or
  `1x03` in its name, and the tree shows that evidence. Runtime is never evidence, because
  the episodes of a season share a runtime. A file that still has no match is listed as
  needing a video.
- A folder the listing cannot reach falls back to the subtitle files the library indexed
  there, by stem only, and is named in `unlistedFolders`.
- `VideoSubtitles::videoListed` says whether the listing holds the video itself. The preview
  mounts no player for a video that left its folder.
- A scope over 1,000 videos is cut and marked `truncated`. A selection of more than 1,000 files, as
  a select all of the Media table is, opens on its first 1,000 videos, which
  `SubtitleTreeService::firstVideos()` finds by extension in the selection's order, so a selection
  whose first files are music still opens on its videos. A mixed selection of files and folders
  is refused before the dialog opens when it holds more than 1,000 video files, and only video
  files count toward that, through `EditFileLimit::videoFiles()`, so the subtitle files in a
  show's folders do not refuse a show whose videos fit.
- The tree lists its videos by path. A Review of New Subtitles lists them in the order of the files
  it names, which is the order of the page, because `SubtitleManagerScope::keepingOrder()` sends
  `keep_order` with every request of the tree, so a tree drawn again keeps it too.
- `ExternalSubtitleReader::describe()` reads one external file's fingerprint and cue count,
  for the rows a person opens, one file at a time.
- `SubtitleSourceDetailsReader` reads the cue count and language each external text row shows.
  It asks the file's stat and `PlayableFileLocator::questionsFor()` in one guard call, so a share
  costs one child a file, then reads at most 16 MB from the real path the locator allows. A link
  to a file outside every library is not read, and its row says so.

The inventory never stats a file per row, because a stat on a dead share blocks the request.

## The embedded text cache

Subtitle packets are interleaved through the file, so reading an embedded track demuxes the whole
video, except where `EmbeddedSubtitleReader` reads an MKV's PGS, VobSub, SubRip, SSA, or ASS tracks
by the places the index gives for their blocks, on every platform, and writes what mkvextract writes
there, the `.idx` and `.sub` files of a VobSub track and the line ends of a text file included. CODING_STANDARDS
"Reading a subtitle track inside a video" says when it does.

- `EmbeddedTextCache::lookup()` answers pending, ready, or failed for a video without waiting.
- One extraction per video reads every text track in one pass and stores them under the data root.
  A shared filesystem queue admits at most two detached workers across requests.
  Workers drain queued videos while holding operating-system slot locks.
  A request a person waits on, from Edit Subtitles or an open page, is a `.queued-` file, and one
  Read New Subtitles makes inside `EmbeddedTextCache::inBackground()` is a `.background-` file,
  which a request a person makes for the same video replaces. A worker takes the oldest waiting
  request first, and a background one only when none waits and no library scan runs or waits, as
  `LibraryScanActivity` answers, so the extractions Read New Subtitles asked for wait for a scan and
  go on after it.
  Failed starts release reservations, and expired requests permit an explicit retry.
  Completion on `MercureTopics::embeddedText($id)` includes the source `cache_key`.
- A PGS track keeps its timing and its `.sup` stream up to 64 MiB, so the preview can draw
  it. VobSub and DVB give no cues.
- Every time it keeps is one of the clock the player shows the video on, which counts from 0. ffmpeg
  writes such times, and mkvextract writes the times an MKV holds, so `SubtitleRetimer` takes the
  start off every time of an MKV whose clock starts far from 0. Manifest version 4 marks extractions
  made under this rule, and one of an earlier version is made again when asked for. Extract Subtitles writes the
  files beside such an MKV from 0 as well, as Plex, Jellyfin, and mpv place a file beside a video,
  through `SubtitleExtractorUsingMkvMerge`, which has mkvmerge copy the tracks into a temporary MKV
  with the start taken off before mkvextract reads them, so every codec keeps its format.
- An extraction past `EMBEDDED_TEXT_EXTRACTION_MAX_BYTES`, 4 GB, is stopped and fails, because a
  small video can hold far more once it is unpacked.
- `EmbeddedTextCachePruner` deletes entries unread for 7 days, then the least recently read
  until the cache is under 256 MiB, and never an entry whose lock is held.
- The copy of an image-based track that the Spelling step draws its images from is an entry of its own,
  whose `EmbeddedTextKey` names the track, so the text of a video is read without its images and either
  can be there without the other. "The Spelling step" says when it is made.

## Edit Tracks analysis

[Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) consumes completed extraction manifests and compact analysis results without starting extraction.
Check Subtitle Content explicitly admits the selected file or selection to the shared worker queue.
Per-track statuses are Ready, Not analyzed, Pending, Unavailable, and Failed.
Bitmap tracks may have timing analysis without dialogue or language analysis.
A missing analysis does not imply empty, duplicate, or incorrectly labeled content.

`EmbeddedSubtitleAnalysisService` parses each eligible cached track once and stores its derived facts
in `runtime.cache_embedded_subtitle_analyses`. A row carries the file ID, source track identity, and
video size/mtime fingerprint. A changed fingerprint invalidates its results.
Compact analysis results survive eviction of the extracted files from the 256 MiB cache.
The analysis parser reads tracks up to 16 MiB and leaves larger tracks unavailable.
The worker persists analysis results before cache pruning and completion publication.

Content checks cover identical parsed events, cue ends beyond the video, reliable language
mismatches, and forced tracks containing at least 90% of a likely full reference's dialogue.
Dialogue matches are one-to-one text matches within 500 ms of both cue endpoints.
Ambiguous ASS/SSA segmentation remains unavailable. Styled duplicate signatures preserve
rendering differences. A track is blank when it has no cue, or when every cue holds only spaces,
zero-width spaces, or markup, whichever program wrote it, by `CueList::isBlank()`, the one rule
Check Actual Subtitle Language reads too, so a blank track is never checked for its language.
Pending language edits change the verdict without changing the cached detection.

The editor subscribes while analysis is pending and accepts completion only for the current
file and source fingerprint. Closing or replacing the modal removes its listeners and topics.
Check Again refreshes completed results without extraction or polling.

## The preview contract

A preview runs the engine its task runs, on text in memory, with the task's gates and
options, so it never shows a change the Apply will not make. The preview's After text and
the applied file are equal for the same source, options, and cue choices. A track a gate
refuses is listed under "Can't be processed" with the gate's reason.

| Action | Engine | Change kinds |
|---|---|---|
| Clean | `Cleaning\CleanPreview::fromText()` | Removed, trimmed, warning, always warn, protected, corrected |
| Fix | `Fixing\FixPreview::fromText()`, SubFixer with provenance | Merged, split, wrapped, moved, retimed, rewritten, cleaned, removed |
| Basic Sync | `Timing\SubtitleRetimer::retime()` | Moved, removed |
| Convert | `Conversion\ConvertPreview::fromText()` | Tags converted, effects dropped, position kept, corrected |
| Cover | `Cover\CoverPreview::fromText()`, Fix Subtitles First through the Fix preview | Fix kinds, bridged |
| Label | `Naming\NameAndLanguagePreview`, `Naming\SubtitleFileNamer` | Renamed, language set, role set, flag set, title set, name taken, left out |

- The step route previews the focused subtitle only, one read per request.
- Every action draws its diff through one component. The action only pairs its Before cues
  with its After cues and names what changed, as `CueDiffGroup`s, and `CueDiffBuilder`
  turns those into the rows `partials/_cue-diff.php` draws. A changed row's reason sits on
  one note line under both columns, with Keep, Remove, Undo, and Fix's option links at its
  right end. `CueDiffMarkupOwnershipTest` fails on a view that draws a diff row itself.
- The subtitle compare draws the same component read only, from File History, the task
  monitor, and Staged Files. With no change list after the fact, `CueAligner` pairs the cues:
  the same text near the same start, the same text anywhere as a longest common subsequence,
  then the same start, then splits and merges. `SubtitleCompareDiff` names each pair Text
  changed, Retimed, or Restyled, and a text change marks its words with `markWords`. The
  compare's scope is its own, so its filters never reach step 2's.
- Clean takes Keep and Remove choices per line, keyed by `CleanCueIdentity`. The identity is
  the parsed text, so a choice still names a cue after a correction.
- The parser reads each cue's own text, and every Before list and the cue table show it.
  A cue only a text correction changed has the kind corrected in Clean and Convert.
- Fix takes no per-line choice, and its options tune the result instead. A group whose
  After cues equal SubFixer's parse of its source cues is no change, even when a merge was
  undone by a later split.
- Fix runs SubFixer on the cleaned text. A Before cue the clean corrected is matched by its
  corrected text, and its group names Subtitle Cleaning and is rewritten. A Before cue the
  clean removed is its own group, cleaned.
- Every rule of SubFixer that can change a cue is a case of `Fixing\FixRule`, which names the
  option it runs under and says in one sentence what it did. `CueTextTransformer` and `SrtFile`
  record the rules that changed each line, `TracedCue` carries them, and `FixPreviewGroup` keeps
  those of its own options, so the change label of a Fix row has a tooltip, `labelTooltip`, with
  a sentence for each rule, and `FixRuleTest` holds that every rule has one. A cue whose Before and
  After look the same, such as `<i>Yes?` whose italic tag was closed, says what changed in it.
- A cue of Fix that shows no words, because it holds nothing, only spaces, or only tags a player
  hides, writes Empty where its text would be, on its Before side and on its After side when the
  fix keeps it, in the size and italics of Removed and the muted color, as `CueDiffCue::$empty`
  marks it. The panes draw each cue as `CueFactory` reads it, which hides the tags a player hides
  as styling, `<i>`, `<b>`, `<u>`, `<s>`, `<font>`, the WebVTT tags, and ASS override blocks, and
  keeps any other text between angle brackets, such as `5 < 6 and 7 > 3`. A row whose one cue
  reads the same on both sides but whose `<b>`, `<u>`, `<s>`, or `<font>` tags changed, such as a
  red `<font color>` that Restyle Punctuation and Capitals removed, draws both sides with their
  tags set apart, because a player shows that styling, and `SubtitleFixStep::onlyStylingChanged()`
  decides it.
- A repair of Repair Text Errors or a restyle never leaves fewer words on screen.
  `CueTextTransformer::withRepairedBraces()` turns a brace that opens no ASS tag into the bracket
  that closes it, or removes it with its words kept, and closes an ASS tag left open right after
  its codes, and `withoutNewDashRows()` drops a line a repair left holding only a dialogue dash.
  It reads only the code names a player knows, so a word that touches a code with no number in
  its value, as the Hello of `{\kfHello` does, stays a word, and a font's or a style's name after
  `\fn` or `\r` runs up to a space, as a player reads it in a closed block. A code whose name
  holds a number, such as the color `\1c&HFFFFFF&` or the transparency `\4a&H00&`, is a code, a
  transform that holds a clip keeps its parentheses, and a code the cue ends inside, as the cut
  `{\pos(320,`, is closed at the end of the cue. The repair reads the rows of a cue apart only
  outside override blocks, so a block that a wrap split over two rows, such as `{\pos(320,` with
  `50)}` on the next row, or whose row break follows its brace, stays a block rather than losing its
  braces and showing its codes.
  A repair between two words keeps them apart, because a player draws a tag or an override block
  with no width: the tag closed after a word keeps the space after its codes, as in
  `now{\an8} go`, the tag closed between two words its codes touched gets a space after it, as
  `1,000{\c&H00FF00&} Hello`, and a brace or an empty pair of brackets removed between two words,
  even beside a tag, leaves a space.
  A half-written tag, an `<i` or a `</i` with no `>` of its own, stays text a player shows:
  every rule's change passes through `HalfWrittenTags::keep()`, as it passes through
  `BracketBalance::keep()`, and a change that would join such a `<` and a later `>` into one tag,
  as removing the underline tag of `</i <u>> Hello` would, leaves the cue as it was. The same guard
  counts what override blocks and the codes of an override tag nothing closes hide, because those
  codes end at the first space: a change that removes that space, as the restyle's spacing of
  `{\i1 ...42` would, makes the number one of the codes, so the cue keeps its space.
  The restyle adds no bracket or parenthesis that such a stray brace pairs, as in `{Heyman]`,
  because `CueTextTransformer::strayBracePairs()` finds the brace and leaves it to that repair.
  The restyle's spacing writes no space inside an override block or the codes of an override tag
  nothing closes, because a space changes a code such as `{\pos(320,50)}` into text a player no
  longer reads, so each spacing pattern passes through `OverrideCodes::skipping()`. The font tag
  rule removes a tag that ends at its own `>`, so a bare `<font>` or a `<font` that no `>` of its
  own closes never takes the words up to a later tag's `>` with it.
  Two words that only markup and a space stand between stay apart, because a player shows the
  space and not the markup: every change also passes through `WordsBesideMarkup::keep()`, which
  refuses one that leaves more words touching an override block or a tag on both sides than the
  cue had, as removing the space of `Hello{\an8} [laughs]` would, and it reads a number written
  with a leading dot or an ellipsis, as `.5` and `...3:30` are, as a word. The rule that removes
  the space inside brackets counts a brace only inside the block it opens or closes, because a
  brace that pairs with no other is text, as in `Hello }{ world`, and the rule that removes a space
  before punctuation keeps the space before a number with a leading dot, as in `a .45 caliber`.
  The rule that moves a space out
  of a tag runs before the one that removes spaces inside it, so the space of `Hello<i> world`
  moves before the tag rather than going.
  `FixKeepsEveryWordTest` runs Fix over the subtitle fixtures and counts the words a player shows
  before and after each repair. Only Subtitle Cleaning, Remove Translator Notes, Remove Chinese
  Characters, and the options whose names say they remove text may remove words.
- Cover previews the script the task writes, and the video draws it live as the Position
  strip or a drag on the box changes the margin, font size, or padding. The option is set,
  and the preview reruns, when the change ends.
- A Cover row is a fix group with Fix Subtitles First on, else one source cue. A row whose only
  change is the cover timing folds as timing only, and a row whose gap closed is bridged.
- Fix refuses a result with no cue, as `FixPreview::REFUSED_EMPTY`, and one that keeps less
  than half the cues of an input of more than 10. `CueLossGuard` owns that bound, and the
  preview and Fix Subtitle Files read it. The task refuses before it
  writes anything, and a result of one cue from one is written like any other.
- An embedded track is compared cue by cue, because mkvextract's bytes never match
  SubFixer's layout. An external file is compared byte by byte, and a result that differs
  only in its layout, such as its line endings or a byte order mark, while
  `FixProvenance::changesNoCue()` finds every cue's times and text unchanged, needs no fix
  and is not written. A file in UTF-16 or UTF-32 is read in UTF-8 for that comparison,
  because the task writes it back in its own encoding, and its decoding is
  `SubtitleChangeReason::UnicodeDecoded`, a normalization, so Clean Subtitle Files leaves
  such a file as it is when nothing else changes.

## The language of a text

`TextLanguageDetector` reads which language a subtitle's text is in, with a confidence, and every
feature that asks goes through it: Check Actual Subtitle Language, the two tasks that set the
languages of undetermined subtitles, Embed Subtitles, New Subtitles, and the choice of OCR repairs.
A caller that writes or warns acts only on a detection whose `isReliable()` holds.

Tabularr reads text in these languages: Afrikaans, Albanian, Amharic, Arabic, Armenian, Azerbaijani, Basque, Belarusian, Bengali, Bosnian, Breton, Bulgarian, Burmese, Catalan, Chinese, Croatian, Czech, Danish, Dutch, English, Esperanto, Estonian, Faroese, Finnish, French, Galician, Georgian, German, Greek, Gujarati, Haitian Creole, Hebrew, Hindi, Hungarian, Icelandic, Indonesian, Irish, Italian, Japanese, Kannada, Kazakh, Khmer, Korean, Kurdish, Kyrgyz, Lao, Latin, Latvian, Lithuanian, Luxembourgish, Macedonian, Malay, Malayalam, Maltese, Maori, Marathi, Mongolian, Nepali, Norwegian Bokmål, Norwegian Nynorsk, Pashto, Persian, Polish, Portuguese, Punjabi, Romanian, Russian, Serbian, Sinhala, Slovak, Slovenian, Spanish, Swahili, Swedish, Tagalog, Tajik, Tamil, Telugu, Thai, Turkish, Ukrainian, Urdu, Uzbek, Vietnamese, Welsh, and Yiddish.

- The script decides first. Greek, Thai, and most others name their language alone. Han text is
  Chinese, Cantonese included, because Tabularr reads the tag `yue` as Chinese.
- In a shared script, `LanguageVocabulary` holds about 300 words for each language. A word that two
  languages say about as often is in both lists or in neither, so a word only one of them lists tells
  them apart. `LanguageVocabularyTest` fails when a list is much longer or shorter than the others.
- Each list names the share of a text it must cover. The list of a neighbor covers less of a text in
  a language with no list than it covers of its own, so such a text is not sure.
- `LanguageLetters` holds the letters each language writes. A word with a letter only one of two
  neighbors writes counts for that one, and a text with many letters its leader does not write is in
  another language. Assamese and Tigrinya have no list, and their letters keep them from reading as
  Bengali and Amharic.
- `NeighborSpellings` counts words by how they are spelled, for Danish and Norwegian and for Croatian
  and Serbian. `SerboCroatianForms` tells Bosnian from Croatian: both write `ije`, and Bosnian says
  `šta` and `ko` where Croatian says `što` and `tko`. A text that picks none of the words only one of
  them picks is not sure.

The lists were measured on everyday sentences that were not used to choose the words, 100 samples for
each language and length. On average over the languages that share a script, 92% of the samples of 20
lines read right and sure, 99% of those of 60 lines, and all of those of 200. Of ten lines, about half
of the samples are sure. Indonesian, Malay, and Serbian in Latin letters are often not sure at 20 lines
and nearly always sure at 60. Croatian is sure in half of the samples of 60 lines and in all of those
of 200. Bosnian is sure in half of the samples of 200 lines. The sentences are those of Tatoeba (CC BY
2.0), Common Voice (CC0), and FLORES-200 (CC BY-SA 4.0), and none is in the repository.

A change to a list needs its share measured again, and `SubtitleFactsRules::VERSION` raised, so New
Subtitles reads each kept answer again. After a language gets a list, run
`php tools/export-subtitle-languages.php`, which writes the languages above and in the manual.

## Legacy code pages

`LegacyEncoding` reads a subtitle that is not UTF-8. Every reader and writer goes through it, SubFixer included.

- Each code page it tries reads the bytes, and the one whose words outside ASCII hold the most
  `LanguageVocabulary` words wins, with at least two. Windows-1252 wins a tie and keeps valid UTF-8
  beside invalid bytes.
- When no reading wins, a language tag in the file name picks its code page, such as Windows-1253 for `el`.
  Greek, Thai, Japanese, Chinese, and Korean have no word list, so their name decides.
- A Windows-1252 reading whose words are mostly letters outside ASCII is a guess. The reader then fails
  with `LegacyEncoding::UNSURE`, and Clean, Fix, Join Video Parts, and their previews leave the file as it is.

## The SRT readers

The cleaner reads SRT through `Parsing\SrtParsingRule`, and WebVTT through it after
`Parsing\VttParsingRule` keeps the cue blocks alone, numbered. SubFixer reads through
`SrtFile::CUE_PATTERN`. The two stay separate classes and read the same cues, which
`Tests\Support\Subtitles\SrtReaderEdgeCases` holds for both. A shared model would slow the
cleaner, because `SrtLine` carries far more state per cue than `SubtitleLine`.

- A time may have an hour of one to four digits or none, and a fraction of one to three digits is
  decimal, so `00:03,50` is 3,500 ms.
- The arrow needs no spaces around it. The rest of the timing line, such as coordinates, is
  read apart from the times, and a rewrite keeps SubRip's `X1:… X2:… Y1:… Y2:…` there. Fix
  Subtitle Files drops it, because its splits and merges make new cues.
- A tilde stands for the arrow on a timing line of its own, as in `00:00:51,500 ~ 00:00:53,200`,
  which some files write, so that cue keeps its own timing. Two times joined by a tilde inside a
  line of text stay text.
- A cue ends at the next timing line, with or without its cue number. A time inside a line
  of text ends nothing unless an arrow follows it.
- A last cue with no line feed, a cue with no text, and a UTF-16 or UTF-32 file with a byte
  order mark all read. UTF-16 with no mark reads too, told by the zero bytes of its ASCII.
- A row of an ASS file's `[Events]` that is no event, such as a `; note`, is written back before
  the event that followed it, and a blank line stays between `[Events]` and the next section.

Fix Subtitle Files works on SRT and WebVTT files and leaves any other format, such as an ASS file a
person added to Required Extensions, with a reason that names Convert Subtitle Files, because the
fixer would read no cue in it. The file counts as skipped and offers no Retry, since a retry leaves it
the same. `Fixing\WebVttWriteBack` hands the cleaner and the fixer an SRT copy of
a WebVTT file's cues alone, since `SrtFile::CUE_PATTERN` would read a cue identifier or a `NOTE`
block as text of the cue before it, and writes the fixed cues back as WebVTT. The header and the
lines below it stay, and so do the `STYLE`, `REGION`, and `NOTE` blocks, a block between two cues
before the cue that followed it by start time. A fixed cue takes the settings of the cue it overlaps
most, and the identifier of a cue only when it kept that cue's times, so two halves of a split never
share one. An ampersand and a `<` that opens no tag are written as references, and a `.vtt` file
without the `WEBVTT` header gets it. `FixPreview` reads a WebVTT file the same way, so the Fix step of
Edit Subtitles shows Before and After as the cues of that SRT copy and the After text as the WebVTT
the task writes, and `FixPreviewTest` holds the two to the same bytes.

## Cleaning options

The Clean tasks, [Fix Subtitle Files](../site/content/manual/subtitle-tasks/fix-subtitle-files.md) and [Fix Embedded Subtitles](../site/content/manual/subtitle-tasks/fix-embedded-subtitles.md) take the same cleaning options, and
`SubtitleCleaningOptions::fromValues()` reads them for a preview and a run alike. Every
option is on by default, and the two string lists start empty, except that the Fix tasks start
with Subtitle Cleaning, Advertisements, Score Credit Words, and Remove Subtitle Credits off, so a
fix cleans only when a person turns Subtitle Cleaning on, as the built-in Fix presets do. A subtitle from a disc or a streaming
service credits its makers as a fan subtitle does, so a fix keeps every credit unless a run
turns those two on. `SubFixerTaskOptionsMapper::CLEANING_DEFAULTS` holds the two, and the
mapper lays them under a run's own options.

Strings to Keep and Strings to Remove on Settings, Subtitles, the settings
`subtitles.strings_to_keep` and `subtitles.strings_to_remove`, one string per line, are no tier
of the run's options. A tier replaces the tiers below it, and these lists hold what a person
wants every run to keep or remove, so `SavedCleaningStrings` joins them to whatever list the run
resolved, from the task's default, a preset, or the run itself, with the saved strings first and
a string in both lists counted once. `SubtitleCleaner::cleanParsedSubtitle()`, which every clean
and every preview passes through, joins them, so no task or preview reads its options without
them.

| Group | Options | Effect when off |
|---|---|---|
| Text Corrections | Advertisements | No cue is removed or flagged, and every pattern, string, and number below is folded away |
| Text Corrections | Fix Music Notes, Repair Broken Characters, Remove Escape Codes, Remove Stray Cue Numbers, Remove Malformed Timing Lines | The cue keeps the text the file holds |
| Text Corrections, under Advanced | Strings to Keep, Strings to Remove | A person's own strings, each a whole value that may hold a comma |
| Keep List Patterns | Keep Company Credits, Keep Company Websites, Keep Sponsor Phrases | Their lines are scored like any other |
| Always Warn Patterns | Flag Credit Words, Flag Promotion Phrases | Their lines are no longer flagged |
| Warning Patterns | Score Credit Words, Score Subtitler Names, Score Web Addresses, Score Sign-Off Phrases, Score Spam Sponsors, Score Release Tags, Score Copyright Signs | Their matches score nothing |
| Removal Patterns | Remove Subtitle Credits, Remove Subtitler Names, Remove Website Lines, Remove Email Addresses, Remove Ad Phrases, Remove Spam Lines, Remove Release Tags | Their matches score nothing |

- `Cleaning\CueTextCorrector` applies the corrections in a fixed order before scoring, so a
  pattern reads the text the file is written with. An ASS file takes none, because `\h` is
  its hard space. Remove Malformed Timing Lines runs first: it removes the number and the
  timing of another cue that a malformed block left inside a cue's text, such as
  `299 00:15: 00:15:14,145`, which holds at least one whole time with its milliseconds, so a
  cue that only mentions a time or a number keeps its text. A whole time alone, which dialogue
  that reads one out writes, is kept too, so a removed timing line holds a cue number, an arrow
  or a tilde between two times, or a second time. A fix cleans before it wraps, so
  such a cue is never wrapped, and New Subtitles counts it as a text error rather than a long
  line, because `SubtitleFixChecks` runs the fixer with the cleaner's text corrections and
  without its ad checks.
- Remove Stray Cue Numbers, and Repair Text Errors' rule `FixRule::StrayCueNumber`, take away a
  last row that holds only a number near the cue's own only when `StrayCueNumbers::inMostCues()`
  finds such a row in at least half of the subtitle's cues, and in two at least. A writer that
  repeats each cue's number below its text does so in every cue, and a missing blank line before
  the next cue's number never leaves the number in the text, because the parser ends a cue at the
  next timing line. A number below one cue's text among many is a count or a score a player shows,
  so it stays. The cleaner allows a number within 2 of the cue's index, the fixer within 5.
- A line break code takes the spaces beside it, so `Hello\N there` becomes two rows with no space
  at the start of the second, and Wrap Long Lines drops a part of a row that holds only spaces,
  because a part with no letters measures zero after trimming.
- The VTT and SRT conversions and the SRT trimmer run every correction, and the Convert
  preview does the same. ASS to SRT runs none.
- The patterns live in `src/MediaProcessing/Subtitles/Cleaning/SubtitleCleanerRegex.php`,
  44 whole patterns in 19 sections. A section is one category of one kind, and its name
  lowercased is its option. `SubtitleRegexCategoryCatalogTest` keeps the file, the task
  fields, and `SubtitleCleaningOptions::REGEX_CATEGORY_DEFAULTS` equal.
- `SubtitleAdDetector` reads a person's strings before the shipped patterns. A string
  matches part of a cue in any case, against `SubtitleCleaningOptions::textForStrings()`: the
  rows joined by one space, and in an ASS cue without its `{...}` tags and with `\N`, `\n`,
  and `\h` read as spaces. A string to keep wins over a string to remove, and a cue removed
  by a string takes no neighbor with it, because `$isAd` reads the score alone. `CleanPreview`
  names the list in the cue's reason.
- The cleaner merges the enabled sections of a kind and counts each distinct match once, so
  splitting a section never raises a score. An always warn match only flags a cue, so a
  cue other patterns score to the threshold is still removed.
- The Text Corrections are a heading of the Clean panel, with Advertisements first. The
  string lists and the pattern categories sit in the closed More Options fold, whose summary
  counts the options changed from the defaults. Fix lists Subtitle Cleaning, `clean_first`, and
  every cleaning field under Cleaning in the closed fold, and each hangs under Subtitle Cleaning
  by its `depends_on`.
- A field with `depends_on` is folded away while its switch, or any switch over that one, is
  off, and a heading whose fields are all folded away is folded away with them.
  `refreshSwitchDependents()` in `task-picker-fields.js` does this for Run Task and step 2
  alike. The fix's master switches are `SubFixerTaskOptionsMapper::MASTER_SWITCHES`, which
  `SubFixerOptions` enforces for the pipeline and `FixMasterSwitchTest` holds to the schema.
- A redraw after an option change keeps the options panel scrolled where it was and the More
  Options fold as it was, and `keepInPlace()` scrolls the panel by as much as the change moved
  the changed row. The panel turns off the browser's scroll anchoring, which would keep a row
  below it in place instead.
- Apply is off while the server counts nothing to apply, and while every included subtitle's
  preview found nothing to change, with `NOTHING_TO_APPLY` as its tooltip. A kind chip with no
  row is off and not pressed.
- The kind chips above a Clean or Fix result follow the word Show, and each leads with an eye,
  open while its rows show and crossed while they are hidden. `_diff-kinds.php` draws them with
  `eyes`, and each kind's `DiffKind::$showTooltip` says which cues it shows or hides and that a
  hidden change still applies.
- A step that holds an edit or a choice a person has not saved, a Keep or Remove choice, a cue
  edited with its pencil, a Fix change left out with Undo, or the Edit step's cues, asks before
  the dialog closes, with Discard Edits and Keep Editing. `hasUnsavedEdits()` of
  `subtitle-step-table.js` answers it, and the dialog's close guard in `subtitle-tree.js` asks
  `discardEditsBeforeClose()` before it discards received files. Back asks the same through
  `leaveStepAsking()`, because returning to the list drops the step's edits. Escape in a text box of the
  dialog only leaves the box, because `leaveTextBoxesOnEscape()` gives a focused box an Escape
  layer of its own, and a cue's box of the Edit step puts back what it held.
- A step folds the fields its task folds. More Options holds them, as Advanced does in Run Task,
  so Fix and Cover open on the options most runs change.

## Plans and the apply router

`SubtitleApplyRouter` splits an Apply's subtitles by file kind and launches one task per
kind, so a mixed selection launches two jobs. An external subtitle and a video are two
different files, and a task's name and its processed-file record say which one it touched.
`POST …/check` answers the same routing and every refusal without launching.

| Plan | Names | Carries per entry |
|---|---|---|
| `SubtitleFilePlan` | External files | Key, fingerprint, Clean's cue choices, the cues a person edited in Clean and Fix, the Fix changes a person left out, and the Edit step's whole cue list |
| `VideoSubtitlePlan` | Videos and the tracks to change in each | Video fingerprint, each track's UID and stream order, the cues a person edited and the Fix changes a person left out, and the Edit step's whole cue list |
| `SubtitleEmbedPlan` | Videos and the files to embed | Language, forced, and SDH as the tree read them |
| `UploadSubtitlesPlan` | Received files and the video each goes beside | Saved name, language, and the Taken Name choice |
| `TrackEditPlan` | Every stream of a video, for [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) | The stream list after the change, so a left out stream is removed, and the streams it was made from, so a file that gained one is refused |
| `StagedTrackEditPlan` | Copies that wait in Staged Files and the tracks to write in each, for [Edit Subtitle Tracks in Staged Files](../site/content/manual/subtitle-tasks/edit-subtitle-tracks-in-staged-files.md) | The staged row, the copy's fingerprint as the Edit step read it, and each track's place in the copy, the format its text was read in, and the Edit step's whole cue list |

- The run's options stay options, so a preset applies as it does anywhere else. A plan only
  narrows what an existing task processes, and a task keeps its Task Picker behavior.
- Save As beside a previewed action's preset menu stores every shown option as a new preset
  and selects it. It shows only while the Apply launches one task, because a preset belongs
  to one task, so a Fix or Clean of both external files and embedded tracks offers none.
- A plan names its tracks, so it replaces the video task's `subtitle_languages` filter.
  Subtitle Languages to Clean still applies.
- The launch's after-run options, `ask_connections_to_rescan`, `rename_in_media_manager`, and
  `check_file_use`, reach the task as run options, as Edit
  Tracks sends them. Every task that changes a subtitle marks the file as needing an update,
  and the options decide whether anything is sent.
- `skip_processed` is off, because the user chose these files.

## Tasks

| Action | External files | Embedded tracks |
|---|---|---|
| Clean | `clean-subtitle-files` | `clean-embedded-subtitles` |
| Fix | `fix-subtitle-files` | `fix-embedded-subtitles` |
| [Edit](../site/content/manual/subtitle-tasks/edit-subtitle-files.md) | `edit-subtitle-files`, SRT, ASS, SSA, and WebVTT, plan only | [`edit-embedded-subtitles`](../site/content/manual/subtitle-tasks/edit-embedded-subtitles.md), the same formats, plan only |
| Basic Sync | `retime-subtitle-files`, SRT, WebVTT, ASS, and SSA | `retime-embedded-subtitles`, SRT only |
| Convert | `convert-subtitle-files` | `convert-ass-subtitles-to-srt-tracks`, `convert-vtt-subtitles-to-srt-tracks` |
| [Cover Burned-in Subtitles](../site/content/manual/subtitle-tasks/cover-burned-in-subtitles.md) | `cover-burned-in-subtitles`, SRT only | none |
| Label | `rename-subtitle-files`, plan only | `edit-tracks` |
| Upload | `upload-subtitles`, plan only | none |
| Extract | none | `extract-subtitles` |
| Embed into the video | `embed-subtitles` | none |
| [Move to Trash](../site/content/manual/manage-tasks/move-to-trash.md) | `move-to-trash` | `edit-tracks`, which leaves the tracks out |

- A video task applies every change of one video in one extraction and one remux, through
  `EmbeddedTrackRewriter`. Tracks keep their position, UID, and flags. MKV and the MP4 family
  only. An MKV holding a track mkvmerge cannot read, such as a DVB track whose codec data has no
  headers, would lose that track in a mkvmerge mux, so `ContainerLayoutReader` counts its streams
  with ffprobe, and for such a file reads its layout with ffprobe, which ffmpeg then writes as it
  writes an MP4, with each attachment, chapter, and tag. ffprobe reads no track UID, so a plan for
  such a file is checked by its stream index and the video's fingerprint, and ffmpeg writes new
  track and segment UIDs. `RewriteVerifier` compares every track's order, codec, flags, language,
  title, and tags, and each attachment, chapter, and file tag, and refuses an output that differs
  with `FFMPEG_WOULD_LOSE` and what it would lose. In the MP4 family it reads a track with no
  language as `und`, because FFmpeg's MOV muxer writes `und` as no language, and in Matroska it does
  not, because a Matroska track with no language is English. Add Blank Forced Subtitle Tracks writes such a file
  the same way, and Fix ASS Subtitle Playback, which remuxes with mkvmerge, still refuses it.
- [Fix Subtitle Files](../site/content/manual/subtitle-tasks/fix-subtitle-files.md) cleans and fixes a working copy, and the source changes only on install.
- [Fix Embedded Subtitles](../site/content/manual/subtitle-tasks/fix-embedded-subtitles.md) removes every overlap in an MP4, whose text track shows one cue at a
  time.
- One video holding ASS and WebVTT tracks converts one format per Apply. The router takes
  the first format and refuses the video's other tracks with the reason, because two remuxes
  of one video would each invalidate the other's plan.
- Embed, Label, and Move to Trash take a video whose container cannot hold the change by converting
  it to MKV. `SubtitleActionRules::conversions()` names the actions that convert a row's video, the
  tree writes them to `data-converts`, and `subtitle-manager.js` asks `askToConvert()` before it
  opens the step. The yes goes along as the option `convert_to_mkv`. Embed sends
  `convert_only_needed` too, and the router then marks each video that takes its files as it is with
  `keeps_container` in the plan, so an MP4 beside an AVI stays an MP4.
- A conversion of Embed Subtitles whose MKV would hold fewer tracks than the video fails, and nothing
  changes, whatever Finished Output says. `SubtitleEmbedderUsingMkvMerge::addedTrackCount()` counts
  what the run adds: one track for each language it takes from a VobSub index, and what mkvmerge lists
  for any other file. A count that cannot be read fails the conversion too.
  A conversion whose MKV would lack frames of the video fails the same way, as TASK_ENGINE.md
  "Unreadable sources" describes.
  The frames an H.265 MP4 holds before its first keyframe are no such loss, because no player shows
  them, and `Mp4VideoEnd::leadNote()` gives the row its sentence about them, as Convert to MKV has it.
- Embed Subtitles takes each language of a VobSub index as a subtitle of its own, with the track IDs
  mkvmerge lists. An index with one language goes by the language of its name, as every file does, and
  by its own when the name has none. An index with several goes by its own languages, because a name
  has room for one, and the flags of its name are those of every track.
- A track of a WebM has a UID in the library and none in the cue extraction, which reads UIDs from an
  MKV alone, so `EmbeddedTextManifest::findTrack()` finds it by its place in the file.
- Convert skips an external file whose target name exists, with the conflict as its reason.
  No embedded track converts to ASS.
- Keep Both inserts a counter before the language, as `Name.1.en.srt`. In a check on
  2026-09-27, Plex, Jellyfin, and Emby all attached that name and read its language, while
  `Name (1).en.srt` attached in Plex alone.
- Upload holds the Apply until every taken name has Replace, Keep Both, or Skip. A row on
  Skip stays received, so nothing is discarded unsaved.

## ASS tags in SRT

Two Task Picker tasks remove ASS overrides from SRT subtitles. They are not actions of the
modal. [Remove ASS Tags from SRT Files](../site/content/manual/subtitle-tasks/remove-ass-tags-from-srt-files.md) processes sidecars. [Remove ASS Tags from Embedded SRT](../site/content/manual/subtitle-tasks/remove-ass-tags-from-embedded-srt.md)
processes SRT tracks through the subtitle rewrite workflow. Both use `AssSrtConverter` and
preserve italic, bold, and underline formatting while removing colors, fonts, drawing shapes,
and effects. A cue left with no text is deleted.
The run panel warns that positioned subtitles move to the bottom.

Only overlapping groups with removed placement change their timing. An overlap shorter than
500 ms loses its earlier tail and the SubFixer gap. Longer overlaps split at cue boundaries,
with top text above middle and bottom text. Identical active text appears once.
Groups without removed placement retain their overlaps.

A subtitle without ASS overrides or escapes reports "No ASS tags" and is left untouched.
Sidecars keep their encoding, byte order mark, and line endings. Embedded tracks keep the
workflow's track ordering, metadata, attachments, and chapters.
The embedded task defaults to Matroska because MP4 text muxing consumes the ASS overrides.

## Changes by hand

A person changes a preview's result by hand in three ways, and each travels in the plan, so the
run writes what the preview showed.

- Undo on a row of Fix leaves that one change out. The plan's `undone_changes` names each left
  out change by the identities of the source cues it took, where an identity is the cue's start
  in milliseconds and the SHA-256 of its text, as `CueHolds::identity()` and
  `CleanCueIdentity::forLine()` write it. Redo brings the change back.
- The pencil on an After cue of Clean or Fix edits that cue's text, and `cue_edits` maps the
  cue's identity to the person's text. Undo on an edited row gives the cue back to the run.
- Always Keep on a cue Clean removes adds its text to Strings to Keep on Settings, Subtitles, and
  Always Remove on a cue a person removed adds it to Strings to Remove there, through
  `POST /settings/subtitles/add-string`, so every clean of every run reads it and the preview runs
  again with it. The step's own options do not change.

Fix holds a left out change's source cues and each edited cue out of the run.
`HeldCueSplice` gives SubFixer the text of the other cues, puts the held cues back at their own
times, and ends a fixed neighbor the run lengthened into a held cue where the held cue starts,
but never before the neighbor's own source started or after it ended. The cues of one left out
change trace to every source cue of that change, so the preview shows the change as one row.
`FixPreview` writes the result as `srtText`, and Fix Subtitle Files writes those bytes for a plan
entry that holds a cue, a WebVTT file's written back as WebVTT, so the file is the preview the person
approved. Fix Embedded Subtitles
runs through `FixPreview` already. Clean takes an edit as a Keep choice for its cue, so the
cleaner never removes it, and gives the cue the person's text after the ad detection, with the
reason `CuesEditedByHand`.

The Edit step is its own action, because the first page stays a preview. `SubtitleCueEditor`
reads the cues of an SRT, ASS, SSA, or WebVTT subtitle for the step, each keyed by its identity
with `#2` and on added to a second cue of the same identity, and writes the list a person left back
in the subtitle's own format, encoding, byte order mark, and line endings. `CueFile` holds the
subtitle as pieces, the cues and everything between them, so a cue whose time and text a person left
as they were is written with the bytes it had, and a WebVTT header, `STYLE`, `REGION`, or `NOTE`
block and the script info and styles of an ASS or SSA subtitle stay in their places. A changed cue
starts from the cue it came from, so an ASS or SSA cue keeps its style and fields and a WebVTT cue
its settings and identifier. An inserted cue and the second half of a split cue take the style or
the settings of the cue they come from and no identifier. A cue whose text the person emptied is left
out, and a cue the subtitle already held with no text keeps its bytes. A list with no text left is
refused, by the step before Save and by the plan, because Move to Trash is what removes a subtitle.
`WebVttCueText` turns a WebVTT cue's text into what the text box shows and back, so an ampersand, a
less-than sign, an arrow, or an empty line a person types never ends the cue or the file, and
`app/subtitle-cue-text` does the same in the page for the video that shows the unsaved edits. Both
are tested against `tests/Fixtures/webvtt-cue-text.json`. The page keeps the list in `subtitle-step-table` and draws
the table in `subtitle-step-edit`, and step 2 is drawn again by the server only when a file turns
edited or unedited, so the list on the left and the Apply button count it. That request carries one cue
of each edited list in place of the list, because the step's drawing needs to know only that the
subtitle is edited and has text left, and it names the subtitles whose own cues the page holds in
`held_cues`, whose cues the answer then leaves out while the file is the one the page read. Apply sends
the whole lists. Edit Subtitle Files
refuses a list whose cues the file no longer holds, as every plan task refuses a file that
changed since its preview.

A track inside a video of the library opens from the embedded text cache, so the step shows that the
video's subtitles are being read while the cache holds none, and `/subtitles/embedded/{videoId}`
draws the step again when they are ready. Edit Embedded Subtitles writes every edited track of a
video in one pass. `EditedTrackWriter` reads each track out of the video on the video's own clock,
writes the person's cues into it, and hands the tracks to `EmbeddedTrackRewriter`, and Edit Subtitle
Tracks in Staged Files writes a waiting copy through the same class. It ends a cue that ends before
it starts where the cue starts, and gives an SRT cue at least a millisecond, because mkvmerge leaves
such a cue out without a word and ffmpeg refuses the whole MP4.

An edit belongs to the text the person saw. `SubtitleEditFit` compares that text with the one the
subtitle holds now, before step 2 is drawn and before an Apply starts its runs. Where the text is the
same, as in a track that a run of another track copied, the edit is dated by the new file and saves into
it. Where it is another text, or the subtitle is gone, the edit is taken out of the request, and nothing is
saved over the new text. `subtitle-step-lost` then shows what the person had written, with the reason, until
Copy Edits or Discard Edits. An Apply that comes while the tracks of a new video are still being read
starts nothing and says so. An external file's text is compared every time, because a small file can
change within a second and keep its size.

Save closes the step before its runs end, so `keepEdits()` of `subtitle-step-table` holds the list of
each subtitle it sent. `GET /ui/subtitles/changed` answers which of them the runs wrote, and
`settleEdits()` drops those and keeps the rest for the next time the step opens.

A text track of an MP4, M4V, or MOV video shows one cue at a time, and ffmpeg gives an overlapping
cue no time of its own: with two cues that start together, the first is written with a duration of 0.
So `OneCueAtATime` ends a cue that overlaps the next one where the next one starts, and joins cues
that start at the same time with `JoinedCueText`, as the overlap step of Fix Embedded Subtitles joins
them. The step warns of both before Save, and only for a track that goes into such a video. The page
counts them with rules of its own, and both are tested against `tests/Fixtures/one-cue-at-a-time.json`.

A row of the Edit step is selected as a row of the Media table is, by a click, a Ctrl+click, or a
Shift+click from the row clicked last, which `clickSelection()` of `subtitle-step-table` decides for
both, and its checkbox is the same selection, so every button that acts on checked cues acts on the
selected rows. Duration, Gap, and Chars/sec are measured in the page from each cue and the next, and
a cell past a limit of Netflix's subtitle guide is tinted with the limit in its tooltip. One keydown
listener on the document steps the unit of a time box under the caret, by one or, with Shift, by ten,
and the stepped time reaches the undo history as one change when the box loses the focus. A
time or a text a person types is in the list at once, through `takeLetters()`, so Save, its count,
and the questions before the step is left or the dialog closes know of it while the box keeps the
focus. The first letter of a visit to a box puts the list as it was on the undo history, the rest
join it without a redraw or a sort, and `finishTyping()` ends the visit as one change when the box
loses the focus, Enter is pressed, Undo or Redo runs, or Save runs, which Ctrl+S, Cmd+S on a Mac,
presses from the box. A guide
callout above the table, `HelpTip::SubtitlesEditTimes`, says so until a person hides it, and a low
dialog with a Large or Hidden video leaves it out, because the list is at its least there. Set In and Set Out act on exactly one
selected cue while the video shows. A double-click on a row, outside its boxes, plays the video from
the cue's start, as a click on the cue's number does. Download is a link to `/ui/subtitles/source-file` with
`download=1`, so it serves the file as last saved, a waiting staged file included.

The buttons stand in groups named with `.modal-form-section` headings, Cues, Times, Find and
Replace, and View, under Undo, Redo, and Download, and in the compact form above the cues, where the
headings are hidden, each group keeps its name for a screen reader. The warning sign of a cue stands left of
its number in a width every row keeps, so no number and no column moves when the first warning comes
or the last one goes. After an edit, `matchRows()` keeps the row of every cue that did not change,
and the row a person typed in with its boxes and cursor, because the server draws step 2 again at
the first edit, while the person may type on.
`placeStep()` keeps where the cues are scrolled for each subtitle by itself, in every step that shows
one subtitle at a time, so another subtitle opens at its first cue, or where the person left it.
The place is the row at the top of the list, not a number of pixels, because an option can hide rows or
make them higher. `listPlace()` reads it before the step is drawn again, and `keepListAt()` goes back to
it last, once the chips, the folds, and the size of the video are painted. The list on the left is folded,
and the options are opened, before the step enters the page, because both change how wide the cues are.

### The Spelling step

Tabularr reads an image-based subtitle with Tesseract and repairs what it is known to misread. Half of the
words that are still wrong are ordinary words, which no spell checker marks, so the Spelling step shows each
line of a cue's image over the same line of its text, and a person who reads it sees them. The step corrects
nothing by itself, marks nothing, and never says that a subtitle is checked.

Edit and Spelling read and write one list of cues, `readCueList()` of
`subtitle-step-table`, so a person goes from one to the other with unsaved changes, through `switchStep()`,
which also opens the other step at the cue they were in. The undo and the redo list stand in that list.
Undo in one step takes back what was done in the other, what is typed in one visit to a text is one
undo, and the history lasts while the dialog is open. A save, and Discard Edits, end it, because the
lists before them no longer fit. Spelling saves through the action `edit`, so its Save is Edit's.

`SubtitleCueImageFinder` looks in the library's video, also for a subtitle
that waits in Staged Files, because that video keeps its image-based tracks until the output is accepted.
What Tesseract read of each track is kept in `runtime.cache_ocr_readings`, and a subtitle finds its reading by
the starts of its cues and by its words, so it finds it through a rename, an edit, a save, and Accept. The
reading names its track by the times and the sizes of its pictures, which no other track shares. The
record can be lost: a subtitle without one gets the track of its own language whose cues start when its own
do. When there are no images, the step says why in one line and shows the text alone. `SubtitleActionRules`
opens the step only for SRT whose video has an image-based track in its language or in none.

`ImageTracks` keeps a copy of the one track in the embedded text cache, with a
`CueImageMap` that gives each cue's times, its size, the place of its lines, and the bytes of the copy it is
drawn from. A PGS or a VobSub track the index of an MKV holds is copied while the page waits. Any other
track means a read of the whole video, so `ImageTrackCopier` copies it in the worker that extracts text, by the
choices the tasks make, the step says that the images are being read, and
`MercureTopics::embeddedText($id)` draws it again when they are there.

The pictures of a film take more memory than a page or a worker may use, so a reader keeps what
`CuePictures` says: every gray picture for Tesseract, no picture for the map, which needs only the `CueLook` of
each cue, and for a page the pictures of the cues it asks for. The track itself is held whole while it is mapped, so a
track of more than 64 MB is left to the worker, which runs under the memory limit of a task.

`GET /ui/subtitles/cue-images` draws the images asked for from their own bytes of the copy, and
keeps none. An image that does not come out of its part at the size the map gives is drawn from the whole
track. `CueInk` makes plain ink of the letters from the cue's color table: the color that touches what is
clear most often is the edge or the box, and the ink of a pixel is how far its color lies from there toward the
letters' color. So black letters with a white edge, letters on a box, and letters on a half-clear box come out
as white letters with a black edge do. A PNG carries the ink as its opacity, and the page paints the
text's color through it, so one image serves the light and the dark theme. A cue whose letters have two
colors keeps its own look on a dark ground, because the colors say who speaks, and so does a picture with no
line of text in it. Two colors are two speakers when the letters of one do not touch those of the other.

`subtitle-cue-images` pairs images and cues: a cue keeps the image it was read from wherever a
person moves it, both halves of a split cue have it, and the image of a cue that was merged away goes to the
cue that shows at its time. The capitals of an image are drawn as high as the text's, on one line for each
line of the image, and up to 16% wider or narrower, so the words stand over each other. A line too long for
its column is drawn smaller, image and text alike. The rows are those of `subtitle-step-rows`, and only the
images of the rows in the page are asked for, one request at a time.

### A long list of cues

`subtitle-step-rows` keeps only the rows near the screen in the page, because the time the browser takes
to lay out a table grows with its rows. A list of up to 60 cues is in the page whole. A longer one has the
rows on the screen, those of about a screen above and below, the first and the last row, the row a person
is in, and a row whose boxes hold something not taken yet, so nothing typed is lost when the list scrolls.
One empty row, hidden from a screen reader, stands for each stretch between them and has the height those
rows would have. The table's `aria-rowcount` and each row's `aria-rowindex` count every cue. The browser's
own search finds only the rows in the page, and Find Next searches them all.

A row that was never drawn gets its height from its text: the width of each letter tells how many lines
it wraps to, and the rows drawn so far tell how high a row of that many lines is. Where a row turns out
higher or lower once it is drawn, the list is scrolled by the difference, so the cues on the screen stay
where they are. The browser's own scroll anchoring is off for such a list, because both would correct the
same difference.

A list higher than a browser can draw, which is past 17.9 million pixels in Firefox, has its empty rows
made lower, so its last cue can be reached. Dragging the scroll bar then passes more cues for each pixel,
and the wheel and the keys move as in any list. Subtitles have at most 100,000 cues here
(`SettingsRegistry::SUBTITLE_MAX_CUES`).

A redraw waits while a person holds something, through `afterHold()`: a button, a finger, or a pen on the
list, until it is let go, and letters an input method composes, until they are done. A browser sends a click
only to a row that stayed in its place from the press to the release, and ends a composition when its box
moves, so a redraw in between would lose either.

Nothing but the rows is limited to the screen. The waveform, its boxes, the warnings, Find Next, Replace
All, and the cues the video shows work from the whole list. A cue that did not change is the same object
before and after an edit, so its warnings, its row, and what the video shows of it are worked out again
only for the cues that changed, and code that changes a cue makes a new one. A button or a key that goes
to a cue whose row is not in the page has it drawn first, through `reachRow()`.

### A long comparison

The other lists of the dialog, the preview panel, and the compare of Staged Files and File History draw
their rows through the same `subtitle-step-rows`, once they are longer than `LongList` allows for their
place. `_cue-diff.php` and the table of each step then write the rows as text inside a script element, which the
browser neither lays out nor makes elements of, and `paintListRows()` makes elements of the rows near the
screen. `LongList` writes each run of tags that the rows repeat once and its number after that, because the
tags are ten times as long as the words, and it packs the rows in pieces, so the answer is never in memory
whole twice.

`rowsOf()` gives every row as a `ListRow`, in the page or not: its data, its classes, its words, and whether it
is hidden. The chips, the folds, Surrounding Cues, Keep and Remove, Undo and Redo, the counts, and what Apply
sends work on those, so none of them depends on what is drawn. `data-wide` names the row with the longest value
of each column, which stays in the page, so no column changes its width while the list scrolls. A row in the page
says its place and the number of rows to a screen reader, with `aria-rowindex` in a table and `aria-posinset` in a
comparison. The browser's own search finds only the rows in the page of such a list, and every row of a shorter one.

A list that opens and plays without a pause is written whole, so each constant of `LongList` is the longest list
its place writes as rows. The pauses were measured on 2026-12-20 with the app on a Debian 13 lab guest with 2 cores,
with every cue changed, in milliseconds as the median of three runs, Chrome then Firefox, while other programs used
80 percent of the computer the browsers ran on:

| Place | Whole, 100 rows | Whole, 500 rows | Whole, 1,000 rows | Near the screen, any length | Written whole up to |
|---|---|---|---|---|---|
| Fix | 75, 163 | 364, 580 | 662, 1,243 | 24, 43 | 100 (`DIFF_ROWS`) |
| Clean | 43, 138 | 215, 448 | 402, 842 | 16, 34 | 100 |
| Convert | 30, 120 | 128, 498 | not measured | 21, 28 | 100 |
| Cover Burned-in Subtitles | 71, 233 | 326, 885 | not measured | 23, 41 | 100 |
| Basic Sync | 24, 116 | 120, 314 | 220, 544 | 24, 25 | 100 (`SYNC_ROWS`) |
| Sync to Audio | 23, 60 | 107, 140 | 199, 401 | 9, 20 | 100 |
| Label | 14, 18 | 42, 45 | 86, 90 | 14, 15 | 1,000 (`CUE_ROWS`) |

A video that plays beside a whole comparison of 100 rows waits 21 ms at most in Firefox, and 79 ms beside one of 500.
The compare of Staged Files and File History draws the rows of Fix. The preview panel shares the limit of Label,
because it opens a whole list of 1,000 cues with a pause of 78 ms in Chrome and 62 ms in Firefox, and one of 2,000 with
151 and 139 ms, while near the screen it opens with 14 to 29 ms at any length.

### The video of a step and the subtitles of its file

The place of the video names the video it shows, in `data-step-keep`, so step 2 keeps the player while
the person chooses another subtitle of the same video, in every step that shows one. `keepPlayer()` of
`subtitle-step-player` gives it the other subtitle: it takes the text, the Before or After choice, and
the unsaved edits of the one before off the video at once, reads the other one, and shows it. So the
video keeps its place, its sound, its speed, its quality, and the conversion it plays from, and plays on
if it played. The sound changes only as it does when a video opens, to the language of the subtitle
unless the person picked a track. A subtitle that is passed by before it was read is never shown.

A subtitle too large for the player puts its sentence over the video, which waits paused behind it and
goes on with the next subtitle. A step that has no place for the video, as while a track is read out of
it, keeps the player in the dialog out of sight, through `parkPlayer()`, until a step shows that video
again, and lets go of it when the dialog or the step closes or the step is about another video. The Play
key of a keyboard or a headset reaches such a video too. It stays paused and plays once it shows again.

### A file that is replaced while the dialog is open

A run writes a video again as a new file, and Sonarr or Radarr may bring a better one under another
name, while the dialog shows the old one. `LiveFileFinder` finds the file that took the place by what the
library recorded, never by a name: the events that link a row to the one written in its place, and for an
upgrade the new file of the same media item that came when the old one left. A file that went to the trash,
was split, or was joined into another has no file in its place, and the dialog says that its subtitles are gone.

`SubtitleInventoryService` lists the videos of the request as they are now, and `SubtitleInventory::keyNow()`
gives the new key of each subtitle. A subtitle file keeps its path, and `EmbeddedTrackLineage` pairs the tracks by their
UID, their content, their name, and their place. The answer names the new keys, and `goOnUnderNewKeys()`
of `subtitle-manager.js` gives them to the rows, the choices, the edits, the undo history, and the video. The new
video plays from the moment, at the speed and the volume, and with the sound of the old one, which
`carryVideo()` of `subtitle-step-player` hands on, and an answer about its conversion holds for it too. Nobody is told
that the file changed, because nothing changed for the person, unless an edit no longer fits.

Nothing polls. The dialog learns of the new file with the next request it makes, and a track that has to be
read out of the new video first sends its event when it is ready. A video that plays goes on with the copy in
the trash until then.

Every other page that names a file by its ID goes on in the same way: `CurrentFile` gives the routes of the
file's player, download, MediaInfo, subtitles, command-line view, and Edit Tracks the file that took the place, and
so it does for the Rename, Release Info, Move, Copy, Bulk Rename, and Delete dialogs, their forms included, and for
a run started on the files of a page. `ReplacedFileRoutesTest` sends each of them the ID of a file a run replaced.
The pages that show an old version on purpose, as File History, Compare, and the trash, keep the ID they were
given, and so does a request about a run's own file, such as a row of the task monitor or of Staged Files. The
detail panel asks `CurrentFile` only when the file it read is no longer live, because the panel is a request a person
waits on, so the panel of a live file reads nothing more.

### The waveform of the Edit step

Show Waveform draws the video's sound above the cues, in `subtitle-step-waveform`, and stays off
until a person presses it, because the first time the server reads the whole video for it.
`GET /ui/subtitles/waveform?media_file_id=N&language=L&page=P` answers one byte for each
hundredth of a second, on a scale of decibels from 60 below full scale to full scale, since on a
straight scale the quiet speech of a film draws as a flat line. The strip draws nothing up to 42 dB
below full scale and grows the height by the power 1.7 above it, in `heightAt()`, so speech stands
out over music and a loud scene keeps its shape, and the kept bytes keep the whole 60 dB, so that
look changes with nothing read again. The track is the audio track in
the subtitle's language, else the one marked default, else the first, as `WaveformReader` picks it.
`Waveforms` gives back the copy `WaveformStore` keeps in `runtime.cache_waveforms` while the file
keeps its size and modified time. Otherwise the request records that page `P` waits for the
track in `WaveformReadRequests` and answers 202 with the minutes read so far, and the first page to
wait starts `WaveformReadLauncher`, which runs `bin/waveform-read.php` as a process of its own,
because a three-hour film with lossless sound takes up to a minute and a half on a small machine
and a read inside the request held one of the web server's few workers for all of it. The process
reads under a lock of that track, so pages that ask at once share one FFmpeg, and publishes
`subtitles.waveform.read.progress` and `subtitles.waveform.read.ended` on the video's topic, which
the strip turns into its "It has read N of the video's M minutes." line and into one more request
for the bytes. The read decodes only the core of a DTS track and starts the timeline at 0 as the
speech profiles do, so a cue's time and the waveform's line up. A process that ends on a PHP error
or at the memory limit before the read returns publishes the ended event as failed from a shutdown
function, so the strip shows that the sound could not be read, but a process that is killed runs no
shutdown function, and its pages wait until they ask again.

Each wait has a name of its own, which the strip makes anew each time it starts waiting. Stop, Hide
Waveform, a closed dialog, and a page that is left post `/ui/subtitles/waveform/release` with that
name, by a beacon when the page goes, and the read stops, FFmpeg with it, and keeps nothing once no
page waits for the track, while a read another page still waits for goes on. A released name is
kept for 15 minutes, so a request the page sent before it stopped waiting cannot start the wait
again. Nothing polls: a page that saw no ended event asks again when its Mercure connection opens
again or when the person shows the strip again.
Prune History and Logs drops kept waveforms under the two settings of the speech profiles, in the
same step, and `AudioReadingSpace` holds the waveforms and the speech profiles together to Most
Space for Audio Readings, the least recently used of either first.

The strip shows a box for each cue on one row. A subtitle with a cue that starts before the one on
the first row ends has a second row for such cues, so overlapping cues stay whole. The rows are
counted over the whole subtitle and change only when a box is let go, so the strip keeps its height
while it scrolls and while a box is dragged. A drag past an edge of the strip scrolls it for as long
as the pointer rests there, faster the further out it is, up to four views a second, and the box
keeps to the pointer. A drag writes its times into the cue's row as it
goes and is taken by the Edit step as one change when the box is let go, through the handlers the
step gives `onStrip()`, and a click on a box selects its row through `clickSelection()`. Escape gives
the cue the times it had before the drag and leaves the dialog open, and a step that changes the list
during a drag, such as Ctrl+Z, ends the drag in the same way. The strip
is kept when step 2 is drawn again, as the video is, so its view and the sound it fetched last
while the dialog is open.

`subtitle-step-follow` tells the Edit step the video's time for every frame while the video plays,
from a clock that closes in on the video's own time, because `timeupdate` comes only a few times a
second. The Edit step marks the rows and the boxes of the cues being spoken, with `.is-playing`,
which is apart from the selection and changes colors alone, because a bolder number laid out all
the rows of the table again at each cue, and `subtitle-step-waveform` and `subtitle-step-cue-list` move the
strip and the table. Play and a move of the video start following. A person's scroll of
either, or a click that moves one of them, stops it through `movedByPerson()`, until the next Play or
the next move of the video, while a zoom keeps following around the playhead. The list knows a
person's scroll by the wheel, a pointer held on it, or a key pressed within the last half second, and
it looks for one before each step of its own glide as well, because the browser tells of a scroll only
after the frame that drew over it. It notes any other scroll, such as the one the browser makes to
show the box a person types in, and that one stops nothing. A dragged box and a cursor in a box of a row hold both views still. Auto
Scroll, stored as `subtitle_manager.auto_scroll`, turns off following and the centering of a clicked
cue, and leaves the marks.

Following costs little because the strip moves what it has drawn. The canvas and the boxes reach half
a view past each side and shift under the view, and they are drawn again only when the view leaves
them. Three rules keep the browser from going through every row of the table for each frame: the
table has `contain: paint`, the words that say which time the strip shows have a place and a size of
their own, and the playhead's `hidden` is written only when it changes. On a subtitle of 3,000 cues,
in Chrome on a Windows computer with a 120 Hz screen on 2026-12-19, ten seconds of playback drew about
1,160 frames at the widest zoom, of which 8 came more than 25 ms after the one before, with Auto
Scroll on and off alike. At the closest zoom 15 to 17 did with Auto Scroll on and 10 with it off.

## Label

Label sets a subtitle's language, its role, its flags, and an embedded track's title, and
renames an external file to match.

- The role is Keep, None, Forced, or Default, and the three that change it are exclusive,
  because a player shows a forced subtitle alone and a default one in place of the user's
  choice. SDH, AD, commentary, and original are independent flags, each Keep, On or Off.
- Each row shows its subtitle after the change, and its own controls set that row. A
  changed value carries the modified mark. The bulk controls above the table set the
  selected rows, or every row when none is selected. Rows select with click, Ctrl+click, and
  Shift+click.
- A row's language field and flags are the `lang-field` and `track-flag` components Edit
  Tracks uses, and `app/language-field` runs the language picker for both dialogs.
- A file name holds the language, `forced`, and `sdh`. It keeps a `default` or
  `commentary` tag it already has unless the change turns that off, and never gains one.
  Plex reads neither tag, and a dropped commentary tag would give the file the name of the
  video's main subtitle.
- An MP4 track holds every flag except original.
- Under the rows, `SubtitleLabelCues` lists the number, start, and text of each cue of the row a
  person picked, the first row until one is picked, read as Basic Sync reads a subtitle, so an
  embedded track shows its extracted text and one not extracted yet waits for it. The list is
  read only. A click on a row draws the panel again with that row as `focus`.
- The Flags button is no labeled field, so it stands on the line of the Language box, the Role
  buttons, and the File name box, with no label above it.
- What a change sets that a subtitle cannot hold is left out, and one sentence per kind of
  subtitle beside Apply names it with a count, as "File names can't hold AD (2), so it is
  left out." No control is disabled for it.

`SubtitleStepPresenter::originalsNote()` says beside Apply, for Clean, Fix, Basic Sync, Convert, and
Cover, whether each original stays or is kept in the trash, from the options the tasks run with.
With Finished Output at Always Wait, `StagedOutputNote` says beside Apply, here and in Edit Tracks, that each
new file or video waits in [Staged Files](TASK_ENGINE.md#staged-output). A label change of an MKV
track is made in place, so the note says that it is written right away and that File History can
restore the old values, with `StagedOutputNote::labelCounts()` counting the videos of each kind when a
change covers both. Edit Subtitles opened from a staged row, by Open in Edit
Subtitles, sends the row's ID with each step as `replaces_staged`, and its Apply runs Always Wait
whatever the setting says, so the sentence says the new file takes the place of the output waiting
in Staged Files, and the originals note is left out.

An SRT file that Add SRT Files from Image-Based Subtitles read from pictures waits in Staged
Files beside its video, and Edit Subtitles lists it beside the video with the status Waiting in
Staged Files. `StagedSubtitleFiles` finds those files for the `WaitingSubtitleFiles` port of the
inventory, `SubtitleInventoryService` adds each as a `SubtitleSource` that carries its staged row's
ID, and `EditorAdjustment::forStaged()` opens the editor on the Edit step with the waiting file
chosen by its key. Staged Files offers that as Edit Cues in the row of each such file, which
`EditorAdjustment::opensWaitingFile()` decides, and sends the file's index so that only that file
opens. Apply of the Edit step writes the cues into the waiting temp file itself, with
no trash copy, so the file keeps waiting until a person accepts it, and Edit Subtitle Files declares
it an untracked output, because the library holds no row for it. The run registers none for it
either, because `LiveFileRegistrar` leaves a file in the output temp folder alone, as every scan
does, so the New Subtitles page lists only the file that Accept installs. Check Spelling stands beside
Edit Cues for a file Tesseract read, and sends `step=spelling`, which opens the same file on the Spelling
step. Every other action on a waiting
file is refused with `WaitingSubtitleFile::ONLY_EDIT`, by `SubtitleActionRules` and
`SubtitleApplyRouter` alike, because only the cues those two steps save leave the staged output whole.

A subtitle track a run wrote into a copy of a video that waits in Staged Files, as the report's
`subtitle_outputs` names it, is listed the same way. `StagedVideoTracks` finds those tracks for the
`WaitingVideoTracks` port of the inventory, from the waiting rows of the videos whose report names
such tracks, with the title, language, and flags the copy's probe read, and each becomes a
`SubtitleSource` with the row's ID and the track's place in the copy, whose key starts with `staged:`.
The track's Edit button on Staged Files and in the task monitor's Files menu sends `staged_id` and
`track`, `EditorAdjustment::forStagedTrack()` opens the editor on the video at the Edit step with
that track alone checked, and no `replaces_staged` goes with its steps, because the Apply changes the
copy and no run replaces the row. The Edit step and the preview read the track out of the copy at
once through `SubtitleTrackText`, in the format the run wrote it in, because the embedded text cache
keeps the tracks of library files only. It reads the track on the clock the player shows, as the cache,
the speech profile, and the waveform do: the times the MKV holds, with `-copyts`, and, for an MKV whose
clock starts far from 0 as `SourceFacts::shift()` tells, those times less that start, with
`-start_at_zero`. Edit Subtitle Tracks in Staged Files writes the cues back on the copy's own clock
through `SubtitleCueEditor::onFileClock()`, so a cue the person left keeps the time the copy holds,
and one they moved takes the start back. Compare reads the track and the track it was made from on the
copy's own clock and moves both cue lists by the same whole milliseconds, because an ASS time holds
hundredths of a second and an ASS track read with `-start_at_zero` would sit up to 9 ms from the SRT
track made from it. Apply of the Edit step routes the track to Edit Subtitle Tracks
in Staged Files with a `StagedTrackEditPlan`: it writes the cues into the track's text, writes a new
copy through `EmbeddedTrackRewriter` beside the old one, and `StagedCopyReplacer` puts the new copy
in the row's place with its probe and size and deletes the old one, so the video in the library is
never touched before Accept. Every other action on such a track is refused with
`WaitingVideoTrack::ONLY_EDIT`, by `SubtitleActionRules`, `SubtitleApplyGates`, and
`SubtitleApplyRouter` alike.

The run's targets are the copies' paths, which start with a dot and end in `.tabularr-part` in a `.tmp` folder, so every page that
names the run's files names a copy by its video instead, as "Show - S01E08.mkv in Staged Files".
`StagedCopyVideos` reads the video of each copy from the plan's `video_id` when the page is drawn, so an
older run reads the same, and `StagedCopyNames` gives the words to the Task Dashboard, the task chips,
the task monitor's rows and Scope, and the scan activity card. A chat notification says the same
through the webhook's `stagedCopyVideos`, while the API's `targetPaths`, the webhook's
`targetPathsAfterRun`, and the run's log keep the copy's real path, because a program reads them.

After an Apply, step 1's note names each task that did not start with its reason and counts the
subtitles left out, as `startedNote()` builds it.

## Basic Sync

Basic Sync multiplies every cue time by the speed's factor, then moves it by the offset, so
the offset is in the video's time. `SubtitleSyncChange::cueTimes()` states the rule, and the
task, the cue list, and `app/subtitle-step-sync` all apply it.

| Speed | Factor |
|---|---|
| No Change | 1 |
| A frame rate pair, as 25 to 23.976 | The first rate over the second, with 23.976 as 24000/1001 |
| Custom | `speed_factor`, from 0.5 to 2 |

- `SubtitleRetimer` rewrites the times on an SRT or WebVTT timing line, the timestamps inside a
  WebVTT cue's text, and the Start and End fields of an ASS event, and no other byte. The words, styling, cue settings, encoding,
  byte order mark, and line endings stay. A UTF-16 or UTF-32 text is written back in its own
  encoding.
- A speed also scales the lengths inside an ASS event: `\k`, `\K`, `\kf`, `\ko`, and `\kt`, and the
  times of `\t`, `\move`, `\fad`, and `\fade`. Karaoke lengths round as a running total, so a line
  keeps its length. An offset changes none of them, and an event that stays at zero keeps its
  text.
- A cue that ends at or before zero is removed with its number line, and an SRT file then
  numbers its cues from 1 again. A cue that starts before zero starts at zero, and one that
  ends at zero in the file, as an ASS template comment does, stays there. A removed cue leaves
  the next cue whole when no blank line parts them.
- ASS times are hundredths, so an ASS cue moves by the offset rounded to 10 ms.
- A result that keeps no cue, or less than half the cues of an input over 10, is refused,
  with the bound `CueLossGuard::SMALL_INPUT` names. An embedded track that would keep no cue
  stays as it was instead, and the video's other tracks are synced. The file's result lists it
  under Would lose every cue. A video with no track left to sync fails.
- The cue list and the cleaner's reader, SubFixer, and the sync take the cue time
  `CueTime::PATTERN` names, so they find the same cues. `app/subtitle-step-sync` holds the same
  pattern. `SubtitleVttConverter` and the preview's own parser read times by their own patterns.
- An offset of 0 with No Change is no change. Step 2 offers no Apply for it, and both tasks
  skip a file with "No timing change" before reading it.
- An embedded track syncs through `SubtitlesWorkflow::extractFixEmbed()`, as Fix Embedded
  Subtitles does, so only SRT tracks take part.

### A change in parts

`SubtitleSyncChange` is a list of `SubtitleSyncPart`s, each a list of its lines, a factor, and an
offset, and Basic Sync's offset and speed is the change of one part that covers every line. Lines
are numbered from 1 in file order: each timing line of SRT or WebVTT, and each Dialogue or Comment
event of ASS or SSA. A part lists its lines rather than a first and a last, because an ASS file
stored by style holds the lines of one stretch of the video scattered among the lines of others,
and `SubtitleSyncPart::range()` makes the part of a run of lines. A part that runs through the end
also covers every line after the last it lists, which is how a change of one part covers a file
without knowing its length. The parts keep the order of the stretches of the video they move.
`SubtitleSyncChange::inParts()` refuses a part that lists no line or lists its lines out of file
order, a line in two parts, more than one part through the end or one through the end that
another part's line comes after, and the offset and factor ranges above.

- The speech profile is read on the clock the player shows the video on, which counts from 0, so a
  recording whose own clock starts far from 0 is read from that start, as
  [VIDEO_PREVIEW_PLAYBACK.md](VIDEO_PREVIEW_PLAYBACK.md#a-file-whose-clock-starts-far-from-0) says.
  Runtime step 119 took away the profiles and the settled checks read before that rule of such a
  file, and step 120 those of a video whose MediaInfo gives no track delay, so each is read again on
  this clock when asked for. Retime Embedded Subtitles retimes a
  track of an MKV whose clock starts far from 0 on the same clock and writes it back on the MKV's
  own, because mkvextract and mkvmerge work on the times the MKV holds.
- `SpeechAligner` hands its answer over as such parts, one for each piece of the subtitle that
  moves alike, through `SpeechAlignment::change()`, which Sync to Audio and the method Against the
  Audio of both sync tasks write.
- Every check against the audio, the one whose verdict New Subtitles shows (`SpeechChecks::settle()`)
  and the one a person's task asks for through `SpeechChecks::checkCues()`, whose change Sync to Audio
  writes, lines up only the cues that overlap no other cue in time, which
  `SpeechAligner::overlapping()` finds, because a plain subtitle shows a sign or a song beside the
  dialogue in a cue that overlaps it, and leaves an answer as no change only within
  `SpeechAligner::VERDICT_UNCHANGED_MS`, 250 ms. A subtitle in sync measures up to about 200 ms
  early, because the fine step puts a line on the onset of the speech, and one moved by a quarter of
  a second late or by half a second either way at least about 270 ms, so the check shows the first
  in sync and the second late or early, and Sync to Audio moves every subtitle the row shows early or
  late. A subtitle less than a quarter of a second early measures inside the window, so it reads in
  sync and the sync leaves it as it is, which `SpeechCheckWords::syncLeavesIt()` adds to the green
  check's tooltip. An ASS `Comment:` event, which no player shows (`Cue::$shown`), is no spoken line
  either. The proof on real episodes is in the private
  `verify/session-555-after-0-2-0-task-fixes-2026-12-12` "Item 1".
- A subtitle in which fewer than `SpeechAligner::MIN_SPOKEN_LINES` cues overlap no other is no
  subtitle of signs beside the dialogue but one whose every line shares time with another, such as a
  subtitle in two languages, one that keeps each original line as a Comment event, or one with a
  credit over the whole video. Its lines are read by `SpeechAligner::sharingTimeWithAll()` instead:
  cues with the same start and end are one line, a cue over more than two others is left out without
  setting the rest aside, two cues share time only when it is more than half of the shorter one, and
  each line ends where the next one starts. A subtitle that holds each line on screen until the next,
  across the silences, still reads too unclearly to line up and is left as it is.
- A line that is no spoken line, such as a sign, a song, or a Comment event, takes the part of the
  spoken line nearest it in time (`SpeechSearch::ownersByTime()`), and is taken out only when the
  spoken lines on both sides of it in time are, because an ASS subtitle lists its typeset signs
  apart from its dialogue, and the next spoken line in the file can be minutes away from the sign.
  A subtitle of two discs keeps the order of the file for this, because its times start again.

- A line that no part covers is taken out, unless Keep Every Line placed it as a line of its own
  after the line before it (`SubtitleSyncChange::keeping()`, `isPlaced()`). It starts where the
  line before it ends in the written file, so at most two lines show at once. That is never after
  the line after it, because the retimer ends a line at a join, except where the line before
  itself starts after the next part's first line, and then the placed line still waits for it. `takenOut()` lists the
  numbers a change takes out, and `SubtitleRetiming::$takenOut` the numbers a retime took out,
  which count among its removed cues.
- A line the change would end at or before the start of the video, in milliseconds or in the
  hundredths ASS writes, is taken out too, as Basic Sync takes it out, and
  `SubtitleSyncChange::takenOutOf()` lists it with the lines no part covers. Keep Every Line, or a
  person's Keep, holds it at the start (`keeping()`, `isHeldAtStart()`), so a sync that moves an
  episode's first lines, such as the Comment events that mark its chapters at 0:00 or the signs of
  a cold open, earlier than the video starts takes none of them out. That holds whatever part the
  line is in: a line no part covers, as the signs of a cold open that the check reads as lines of a
  scene the video lacks, is held when the part of the line after it, or of the line before it where
  none follows, would end it at or before the start, while no line before it plays after the start,
  and it keeps a part of its own line in `$placed` that `isPlaced()` does not count. The held lines
  play one after another from 0:00 in the order of the file, each for its own length, and when they
  would run past the start of the first line that stays, they share the time before it in proportion
  to their lengths, but each keeps at least `HELD_LINE_MIN_MS`, 1 second, or its own length when that
  is shorter, so a person can read it, and the held lines that do not fit show over the first lines
  that stay (`heldSlots()`). When that line starts at 0:00, nothing fits before it, and they keep
  their own lengths. A held line makes no join, so no line
  of an earlier part ends where it starts, and an SRT or WebVTT file is written in the order its
  cues start whenever a held line starts before a line above it. The step offers Keep for such a
  line as `can_hold`, whose tooltip says it is kept at the start. Offset and Speed has no Keep Every
  Line, so its offset still removes a cue that would end before the video starts.
- `SpeechJoins::inOrder()` mends the parts `SpeechAligner` answers with: where two neighboring
  parts cross, the few lines of one part on the wrong side of the join move to the other part,
  never across a disc break, and no line is taken out.
- `SpeechAligner` refuses an answer whose mended parts still cross over more than
  `SpeechAligner::MAX_CROSSING_SHARE` of the lines, 1 percent, with `SpeechRefusal::PartsCross`.
  `SpeechJoins::crossingLines()` counts the lines that start before a line of another part listed
  above them, and the check keeps the count as `crossingLines` for the words that say why. Over the
  subtitle sync corpus, answers that cross more were more often wrong than right, and a wrong one
  can leave a subtitle that was nearly in sync far worse, so Tabularr moves no line instead.
  `R111KeptSpeechChecksMeetTheCrossingRule` applies the rule once to the checks kept from before
  it: a check that moves the lines in several parts holds no times of the lines, so it waits to be
  checked again, from the kept speech profile where there is one, and its New Subtitles row is read
  again. It does this in one transaction, because a step that stopped between a check and its row
  would leave the row with the alerts of the old answer, and the step run again takes only the
  kept checks. Many of those checks are of a subtitle file a sync has written since, and
  `SpeechChecks::settle()` takes away a waiting check whose file's size or modified time no longer
  matches its key before it asks for a profile, so no video is read again for a check that nothing
  shows. Read Audio for Subtitle Checks takes batch after batch of `SpeechChecks::RUN_BATCH` checks
  while each batch settles a full one, so such a backlog is checked in one run.
- A check is settled once and kept until its subtitle or its video changes, so a change to how a
  check reads or judges the lines leaves every kept check with the old rule's verdict, such as a
  green check on a subtitle the new rule reads early. Such a change comes with a runtime step that
  sets every kept check to wait again. `R114KeptSpeechChecksMeetTodaysRules` does it for the
  verdict that lines up only the spoken lines within a quarter of a second, for ASS Comment events,
  and for subtitles whose every line shares time with another: every kept check waits with the audio
  track and the speeds it tried, a check of a video that is gone or changed is taken away, and every
  New Subtitles row of a kept check is read again, all in one transaction. A waiting check shows no
  green check, and the rows wait for Read Audio for Subtitle Checks as a new subtitle does.
- `SubtitleRetimer` moves each line by its own part, and an ASS event's override lengths by its
  part's factor. A line of one part that would run past the earliest start of a later part ends
  there, so the written file never overlaps a join. A line that would still start at or before a
  line of an earlier part keeps the time its part gives, and an SRT or WebVTT file is then written
  in the order the cues start, numbered again in SRT, while an ASS or SSA file keeps its event
  order. A change that holds lines Keep Every Line placed is written in start order the same way
  whenever one of its lines starts before a line ahead of it in the file, because a run of placed
  lines can reach past the next part's first line without any part crossing another. Lines that
  overlap inside one part keep their overlap.
- `SpeechKeptLines::chosen()` applies Keep Every Line and a person's Keep and Take Out choices
  to a change, and the step, Retime Subtitle Files and Retime Embedded Subtitles all call it, so
  a line taken out stays out of the written file while Keep Every Line is on.
- `PgsCutter::retime()` takes parts where each display set that shows a picture starts a line. It
  refuses a change that takes out a picture a kept set of the same epoch leans on.
- `VobSubCutter::retime()` takes parts where each picture of a language is a line, so an index of
  several languages takes only one part over every picture. A factor changes both when a picture
  shows and how long, so the delay of each control sequence inside the picture's bytes is scaled by
  it too, also where those bytes run on into a later pack.
- `VobSubCutter::shownAlready()` brings those delays forward by as long as a picture had been shown, so a
  picture that runs across an exact cut of its video is cleared in the part after it when it was due.
- The panel draws its own controls, and their values are the run options `offset_ms`,
  `speed`, and `speed_factor`, so a preset and Save As work as in the other panels. Each cue
  row carries its source times. Sync to Audio shows each line's new times from the written file,
  and `SubtitleSpeechSyncStep::newTimes()` gives each line the written cue that starts where its
  part puts it, because the file lists crossed lines in the order they start. An answer that moves
  no line, as a refused one, writes its new times as unchanged rather than in the color of a change. While a value changes, the browser retimes the rows and the
  video, and when the change ends it asks for step 2 again. The video shows the text the
  server drew while the values match it. The options are set as a value changes, so an Apply
  before that redraw sends what the list shows.
- With one subtitle file or extracted text track checked, `SubtitleSyncStep` asks
  `SubtitleComparisonService` about it, under a request key of its own that names the file's
  stamp, so the step compares any subtitle the way New Subtitles compares a row. The panel's
  `comparison` holds `syncNote()` and, for a found answer, the offset and speed of
  `basicSync()`. `app/subtitle-step-sync` fills them in once, and only while the drawn values are
  still the defaults, so it never overwrites what a person typed or a row's alert filled in. A
  waiting note carries the video's `embeddedText` topic, and the step is drawn again when the
  extraction ends. An unsure answer, too few lines, and no reference draw no note.

## Sync to Audio

Sync to Audio is the step of Edit Subtitles that lines a text subtitle up with the audio of its
video, with no speech recognition. `SubtitleAction::SpeechSync` names it `speech`, and both
`SubtitleManagerController::step()` and `SubtitleApplyController` run it as Basic Sync's tasks
with the run option `sync_method` set to `speech`, so Retime Subtitle Files and Retime Embedded
Subtitles do the writing, through `SubtitleRetimer`, and nothing is written before Sync.

- `SubtitleSpeechSyncStep` draws the panel from the kept check of the subtitle, which
  `SpeechChecks` keeps in `runtime.cache_speech_checks`. `SpeechChecks::forPerson()` gives the
  step the kept check when it answers the chosen audio track and speeds. A check that waits from
  an ask the setting made becomes the person's, so a read the setting would drop is kept, and
  any other subtitle asks for one as a person. The panel waits on the video's `speechChecks` topic, which
  `SpeechCheckFollowUp` publishes `SPEECH_CHECKED` on, so the step is drawn again when the check
  ends. `app/subtitle-diff` takes the event from the waiting state's `data-pending-event`.
  While Read Audio for Subtitle Checks reads the video's audio, the task publishes
  `SPEECH_READ_PROGRESS` on the same topic with the whole minutes read and the minutes the track
  plays, from the values FFmpeg has written so far and the stream's duration, when a whole minute
  more is read and at most every `SPEECH_PROFILE_READ_PROGRESS_SECONDS`. `app/subtitle-diff` writes
  it into the waiting state's `[data-speech-read-progress]`, as "It has read 12 of the video's 43
  minutes.", and draws nothing else.
- The panel holds what the check found, the facts behind it, the speech strip, the parts, and the
  cues. The sentence of what it found counts the lines the sync writes, from the rows the panel
  shows, so it leaves out a line taken out and counts a line Keep Every Line keeps with no place in
  the video, which it names apart (`SubtitleSpeechSyncStep::found()`). The strip has three lanes over the length of the video, the speech, the cues now, and the
  cues after the sync, with each join of a change in parts drawn across the last. The speech lane
  draws the stretches louder than the median of the kept profile, where 255 is the loudest.
  Tabularr keeps one profile a video, so `SubtitleSpeechSyncStep::speechLane()` leaves the lane
  out when the kept profile is of another audio track than the check listened to, or when no
  profile is kept, since an empty lane would read as a video in which nobody speaks.
- The panel carries the audio track the check listened to in `data-audio-index`, and the step's
  player starts on that track. A part's Check button and a click on the strip switch the player
  to it before they play, unless the person picked a track in the player's Audio menu, which
  stays (`subtitle-step-player.js` `listenTo()`).
- The parts table lists each part's lines, where it starts, how far it moves, its speed, and its
  Best Place, how much better the part's lines fit the speech at its shift than at the next best
  place. Its Check button plays the video from 5 seconds before
  the part's first line, `CHECK_LEAD_MS`, with the times after the sync.
- The cue table shows the times the retimer writes, read back from its own output, so a line that
  ends at a join shows the shorter end, and a line at a join is marked. A line no part covers is
  taken out, and the panel lists the taken out lines by their numbers, which count from 1 in file
  order as `SubtitleSyncChange` numbers lines, never by the SRT cue number.
- A check that lines up only part of the video says so in a note, and the sync still writes.
- A refusal says why with its facts and offers Basic Sync, Ask Bazarr to Sync when the subtitle
  came from Bazarr, and, when the video holds another audio track, a button named for that track,
  such as Use the Spanish Audio Track, which sets the run option `speech_audio_track` and checks
  again. A video with only a dub is refused with that button.
- The panel's own controls choose what the video shows, Now or After the Sync, the audio track,
  and Speeds to Try, the run option `speech_speeds`, which `SubtitleSyncTaskOption::speedsOf()`
  turns into the speeds `SpeechAligner::align()` tries. The speeds the check tried are listed
  under them. Sync stays off until the check has an answer that changes something, as
  `SubtitleSpeechSyncStep::footer()` says.

`SpeechProfile` keeps the bytes as Read Audio for Subtitle Checks reads them, where 255 is the loudest, and
`SpeechAligner` reads them the other way up, where 0 is the loudest, so `SpeechChecks` hands the
aligner `SpeechProfile::forAligner()`. A test that keeps a profile stores
`SpeechProgram::keptProfile()`, so it goes through the same turn.

## Subtitle checks

### What New Subtitles is for

New Subtitles is where a person checks the subtitles that arrive from outside Tabularr, as the
settings of its section say: a file or a video a library scan finds, a subtitle Bazarr downloads, a
file a person uploads or imports, a file a person's own script task brings, a file a run reaches
before any scan has found it, and what a person lists with List Existing Subtitles.

Nothing that Tabularr's own work writes or changes ever joins the page, whatever the settings say.
That is a subtitle or a track of a part Split Multi-Episode Files cut, a track a task added to a
video, a subtitle a task extracted, converted, or read from pictures, and the tracks of a joined,
trimmed, or converted video. A library scan that finds such a file later does not list it either.
Staged Files and Edit Subtitles are where a person checks Tabularr's own work, and New Subtitles is
not a staging area, so a new task never lists its output there to have it looked at.

What the page holds keeps its state through Tabularr's own work. A subtitle that waits still waits
after Tabularr splits, cuts, joins, retimes, fixes, or embeds it, because nobody has checked it yet,
one a person checked stays checked, and an ignored one stays ignored. Only a person marks a subtitle
as checked, so a carried check is always one a person made. Only a change from outside Tabularr puts
a checked subtitle back, with Video changed or File replaced. A restore is the one exception, because
it brings back another content or another video than the one a person may have checked: the subtitle
it restores is checked only where a check stands on that content and that video.

| Where | How it holds the rule |
|---|---|
| `SubtitleChecks::subtitleArrived()`, `trackArrived()`, `trackFound()`, `listLibrary()` | The only calls that add a row, each for a subtitle from outside |
| `SubtitleChecks::subtitleRewritten()`, `subtitleMadeFrom()`, `subtitlesJoined()`, `subtitleFollowed()`, `subtitleRestored()`, `fileSplit()`, `videoRewritten()`, `trackRewritten()`, `trackJoined()` | Carry the row of a subtitle Tabularr worked on, and add none for one the page did not hold |
| `TaskSubtitleTiming::isScript()` | Tells a person's script task, whose files arrive, from Tabularr's own tasks |
| `TabularrsOwnWorkListsNothingTest` | Runs every built-in task that writes files through every kind of change, and fails when one adds a row or changes a state |

### How a check is kept

A subtitle check records that a person checked a subtitle for sync on its video, so the New
Subtitles page can list the subtitles nobody has checked yet.
`App\MediaProcessing\Subtitles\Checks\SubtitleChecks` is the one service every source calls,
and only it writes the two tables, through `SubtitleCheckRepository`.

A check belongs to a subtitle's exact content and the video it was checked on, because being in
sync belongs to the pair. `media_subtitle_checks` therefore keys it by the xxh128 of the subtitle
file's whole content, which also reads the middle of a subtitle larger than the 128 KB the edge
hash covers, and by the edge hash and size of the video, so a rename or a move of either file
keeps the check without anyone carrying it. The check of a track keeps in `track_number` the number the
track has in that video too, because the same content holds the same track at a number, whatever key
the track had when it was checked. A subtitle file has a line of versions of its own,
which names the line of its video, as [MEDIA_IDENTITY.md](MEDIA_IDENTITY.md) "A side file has a
line of its own" describes, so the video of a subtitle file is a live video of that line, the
subtitle's line read as `COALESCE(video_item_id, id)`, and a check and a row of the page stay on
the video's line. A subtitle whose line names no video, as one whose name starts with neither copy
of an episode, keeps them on its own line. A row of `media_new_subtitles` is one subtitle on the page, and it follows its subtitle file
to each new `media_files` row. A subtitle track inside
a video is a row that names the video's `media_files` row and the track's `track_number`, and its
hash is the key the caller gives the track's content.

| When | Call | What it does |
|---|---|---|
| A scan finds a subtitle file, or an upload, an import, a person's script task, or Bazarr brings one | `subtitleArrived($mediaFileId, $source, $earlierFileId)` | Follows a row the page holds through a rename, a move, or the same content written again. A caller that knows the row the file had before, as a scan knows it for a renamed or moved file, passes it as `$earlierFileId`, and the row is then found by that file, so a subtitle moved to another library or title folder, which gives it another media item, keeps its row and its check. The check moves to the new item when the new item's video holds the content it was made on, or is copied there when another row still names it, so a later rewrite of the video does not reopen the row. New content at the path of a checked row replaced it from outside, so the row waits again. A file whose bytes an earlier row of its media item held is an existing subtitle under a new name, which stays off the page, unless it was checked on this video before: the page held it until another file took its row with its name, so it is listed as checked again. A file whose bytes the version before it at its own path held too, and whose version the page did not list, stays off as well, even where the page still holds an older subtitle that left the path, because a task wrote it there and only its date changed. Anything else is listed, and it arrives checked when its content was checked on this video before. |
| A run registers a subtitle file no scan has found yet | `subtitleArrived($mediaFileId, $source)`, through `TaskSubtitleCheckFollower::inputRegistered()` | Lists the file as the run reaches it, before the task rewrites it, because a file Tabularr registers for the first time is new to it. The run's options carry the job's trigger source, so a run Bazarr's hook started lists Bazarr's download with the Bazarr source, and any other run lists its file with the Scan source. |
| A Library Scan that a Bazarr trigger started finds a subtitle file | `subtitleArrived($mediaFileId, NewSubtitleSource::Bazarr, $earlierFileId)`, because `LibraryScanSystemTask` calls `LibraryScanner::listNewSubtitlesAs()` before the walk and sets the scan's own source back after it | Bazarr 1.5 names only the video's folder when it calls its webhook, so the subtitle it downloaded is first found by the folder scan its trigger runs after the settle wait, and that scan lists it as Bazarr's, which raises Bazarr's toast. A row a scan lists as its own is read from the subtitle manager's history too, so it names Bazarr when the history holds its subtitle, but it raises no toast. |
| Bazarr writes a subtitle, at a new path or over a file Tabularr already holds | `subtitleArrived($mediaFileId, NewSubtitleSource::Bazarr)`, through `BazarrSubtitleArrivals::written()` from the Bazarr hook | The hook collapses `..` and repeated separators in the path first, and it leaves alone a path whose extension is no subtitle's or that `LibraryPathGuard::isInsideLibrary()` places outside every library, with a notice that does not name the path. It registers a subtitle Tabularr does not hold yet through `LiveFileRegistrar` and reports it as soon as Bazarr calls, whatever task the trigger runs, because a trigger whose task runs on the video registers only the video, and no run registers a file that has its `media_files` row, as an upgrade's does. A trigger whose task runs on the subtitle then finds it registered, so its run lists it no second time. New content at the path of a checked subtitle waits again. |
| A scan reads a subtitle track inside a video, or a person's script task makes a video that holds one | `trackArrived($videoFileId, $trackNumber, $trackHash, $source, $language)` | Lists the track once, and checked when its key was checked on this video before. A track in a language the settings leave out gets no row. |
| A scan finds a video with subtitle tracks | `trackFound($videoFileId, $trackNumber, $trackHash, $source, $language)` | Moves the row of the track at the same number on the media item's latest video that is gone, and a checked one waits again with the reason `VideoChanged`, while an ignored one stays ignored. Any other track arrives as `trackArrived()` lists it. |
| Tabularr makes a new video from one whose tracks the page holds | `trackRewritten($oldVideoId, $oldNumber, $newVideoId, $newNumber, $trackHash, $how, $isPart)` | Moves the row with its state and saves its check on the new video. `TrackRewrite::Kept` keeps its key, and `Changed`, a retime, a cut, a split, or a join, gives it the new key, so its alerts are read again. With `$isPart` each part of a split gets a row of its own, and the original's row stays with the original for a Restore. `VideoChanged`, a video a person's script made, puts a checked row back on the list. A track the page did not hold is left to the caller. |
| Join Video Parts joins a later part into the video of the first | `trackJoined($partId, $partNumber, $joinedId, $joinedNumber, $trackHash)` | Has the joined track wait when the track of any part waits, and otherwise keeps the state of the parts before. |
| A scan finds a renamed or moved video | `tracksFollowed($oldVideoId, $newVideoId)` | Moves the rows of the video's tracks with their keys and their state, and to the new video's media item when the move changed it. |
| A scan finds a video whose date changed | `tracksFollowedUnchanged($oldVideoId, $newVideoId)` | Does the same when the new row has the size and the edge hash of the old one, and answers whether it did, because a new date alone gives a file a new row while its tracks are the same. |
| Split Multi-Episode Files installs a part's subtitle, cut from a subtitle file beside the original, or a task writes a subtitle again as another file and sends the first to the trash | `subtitleMadeFrom([$fromFileId], $newFileId)`, through `TaskSubtitleCheckFollower` from the `IndependentAdded` fact that names the file it was cut from, and through `fileSplit()` | Gives the new subtitle the row of the one it was made from, with its state and the check a person made. A subtitle the page never held stays off it. |
| Join Video Parts writes a joined subtitle | `subtitlesJoined($joinedVideoId, $partFileIds, $joinedFileIds)` | Finds the subtitle of each part with the same name behind its video's name, such as `.en.srt`, and gives the joined one the row of the first that waits, or else of the first the page holds. `JoinedVideo` reads the parts from the facts of the batch. |
| Tabularr moves a subtitle file, or a move brings one back into the library | `subtitleFollowed($newId, $oldId)` | Moves the row the page holds, also while List New Subtitles is off, and adds none. |
| A person marks rows on the page, or chooses Still Fits the Video | `markChecked($ids, $kind)` | Reads each subtitle file again and records the check on the video it belongs to now, so the check holds the content the person looked at. |
| A task writes a new version of a subtitle file | `subtitleRewritten($oldId, $newId, $how)` | `SubtitleRewrite::ByTabularr`, such as a cleaning, Retime Subtitle Files, Basic Sync and Sync to Audio in Edit Subtitles, or a sync Tabularr asked Bazarr for, carries the row with its state, and a check a person made is saved for the new content. `ByScript`, a person's script task, puts a checked subtitle back with the reason `SubtitleReplaced`. The row takes the hash of the new content either way, so the page reads the subtitle's alerts again as it is after the change. A subtitle the page did not hold stays off it. |
| A task makes a new video from another | `videoRewritten($oldId, $newId, $how)` | `VideoRewrite::TimingKept`, such as Edit Tracks, a remux, or a conversion that keeps the frame rate, carries every check on the old video to the new one. `Cut`, a task that cuts, splits, or joins, saves the check of each checked subtitle on the new video too, and lists each subtitle of the cut video again at the time of the cut with the state it has (`NewSubtitleRow::readAgain()`), except an ignored one, so Read New Subtitles reads it under the cut video. A media item with several versions has only the subtitles named after the cut version followed, which are the files in its folder whose names start with its name. `ByScript` puts the checked subtitles back as `videoArrived()` does. |
| A scan finds a video for a media item, or a person restores an earlier version of one | `videoArrived($videoFileId)` | Puts every checked subtitle of the item back on the list whose check is not on this video's content, with the reason `VideoChanged`, which offers Still Fits the Video. When the item has several live videos, such as two versions of a film, only the subtitles named after the arrived video are put back, so a second version leaves the checked subtitles of the first alone. A subtitle of the video that still waits, and that nobody ignored, keeps its reason and is listed again at the time of the scan (`NewSubtitleRow::listedAgain()`), so the alerts kept from the old video no longer hold and Read New Subtitles reads it, and asks for its check against the audio, under the new video. |
| A person restores the version a task had replaced | `subtitleRestored($supersededId, $restoredId)`, and `EmbeddedTrackChecks::videoRestored()` with `trackRestored()` for the tracks of a video | The restored subtitle or track takes its row back from the version that replaced it, and one the page never held adds no row. It is checked where a check stands on its own content and its video, a check Tabularr carried there among them, with the time of that check, and it waits otherwise. The restore saves no check. An ignored one stays ignored. The check a person made on the later version stays, so restoring that version finds it. A subtitle put back with its video has a row of its own, and `RestoredSidecars::renameBack()` has the row of a subtitle follow the name a restore gives back, and both are held to the same rule. A subtitle file that stays beside the restored video under its own name is held to the same rule: `FileRestoreService::finishRestore()` calls `videoArrived()` for the restored video, so a checked one with no check on that video waits with the reason `VideoChanged`. A restore that writes only track properties back into the file leaves it as it is, because the picture and the sound are the same. A track with no UID, as in an MP4, whose row an earlier video than the restored one listed is found by the number its check keeps in the restored video, so it is checked again after a retime or a cut is undone. It waits where the check keeps no number, which a check made before v377 of the database can lack, because its key alone does not prove which track was checked. |
| A video is back after it was gone, as when a scan finds it again or a person restores it | `videoCameBack($videoFileId)` | Marks every subtitle of the video's line as checked again that waits with the reason `VideoChanged` and was checked on this very video, with the time of that check, because the video and the subtitle are the ones a person checked. A subtitle that waits for another reason, or that was never checked on this video, keeps waiting. |
| Tabularr embeds a subtitle file into a video | `subtitleEmbedded($subtitleFileId, $newVideoFileId, $trackNumber, $trackHash)` | Moves the subtitle's row and its check into the new track. |
| Tabularr embeds a subtitle file it knows by content | `contentEmbedded($subtitleHash, $newVideoFileId, $trackNumber, $trackHash)` | Finds the media item's file row with that content and calls `subtitleEmbedded()`. A content the page holds no file of is an existing subtitle the page never listed, so nothing is listed. |
| The top bar | `waitingCount()` | Counts the rows the settings keep that wait and name a live file. An ignored row never counts. |

A task calls `videoRewritten()` or `subtitleRewritten()` where it installs its output, before a
scan can find the new file, because `videoArrived()` keeps only the checks already made on the
new video, and a check carried after it finds the subtitle already back on the list. Each call
returns a `Result` its caller logs, and the arrivals return a `SubtitleArrival`, whose `waits()`
says whether the subtitle waits for a check, which is when the Bazarr source raises its toast.
New content that a source writes over a row that already waits keeps the row's reason, because
nobody has checked it since, and gives the row that source and the time it wrote, because the
page names a row's source with its time, as in "Bazarr downloaded it 3 minutes ago". An arrival
that leaves a waiting row as it was answers `changed` false, so `raisesToast()` is false and a
second call from Bazarr about the same unchanged download raises no second toast.

A VobSub subtitle is an `.idx` and a `.sub` of pictures, and `VobSubPair` finds the other file of
a pair on disk. The page holds the pair as one row on the `.idx`. An arrival of the `.sub` is
reported as its `.idx`, the Bazarr hook maps a `.sub` path to its `.idx`, and listing a library
skips a `.sub` with an `.idx` beside it. `SubtitleContentHash` hashes the `.idx` and then its
`.sub`, so new pictures under the same index are new content and put a checked row back on the
list. A `.sub` with no `.idx` beside it is a MicroDVD text subtitle and a row of its own.

The schema step creates both tables empty, and `subtitleArrived()` leaves off a file whose bytes
an earlier row held, so an existing library lists only the subtitles that arrive after the update.

### The three states

A row is in one of the three states `NewSubtitleStatus` names, and `media_new_subtitles` holds
them in two columns. A row is Ignored while `ignored_at` is set, Checked while `checked_at` is
set, and Waiting when neither is, so Ignored wins over the other two.

- An ignored subtitle stays ignored when its file or its video changes, because every rule above
  that puts a checked row back on the list clears its check and keeps `ignored_at`. An arrival of
  an ignored row answers `Followed`, so Bazarr raises no toast for it.
- A checked subtitle whose video or file changes from outside Tabularr waits again, as the rules
  above say.
- `ignore($selection)` sets `ignored_at` and clears the row's check, so `stopIgnoring($selection)`,
  which clears `ignored_at`, puts the row on Waiting, as Stop Ignoring's tooltip promises.
- `markChecked()` and `markSelectionChecked()` end the ignoring of a row they check, because the
  person's latest choice wins.

### Rows an earlier version listed

Version 0.2.0-beta listed what some tasks wrote, so an install could hold rows that waited only because
Tabularr's own work put them there. `V377StoredFigures` deletes each one the database can tell apart,
and `R130AlertsOfDeletedNewSubtitles` its kept alerts, so no read of the page asks for them:

| A row that waits | What the step does |
|---|---|
| From Extract Subtitles, unless its video was replaced from outside after a person checked it | Deletes it, by its source |
| A track with the source `task`, a cut or an added one, listed after the video it was first listed in came | Deletes it, by its source, its key, and the time its video came |
| A track of a cut video in a title that also holds a track from outside in a video a task made, or a subtitle file a run was the first to see | Keeps it, because it can be a later part of that one |
| A subtitle file with the source `task` at a path where a task made a file, which an `added` event in `media_file_events` with `made_from` says, listed as that file came | Deletes it, by the event |
| A subtitle file with the source `task` and no such event | Keeps it, because a run that was the first to see a file gave it the same source, and so did a task's file that was renamed since |
| A track with the source `task` that a task retimed after a person checked it, and a track of a video a script task made | Keeps it |
| Any row from a scan, Bazarr, an upload, or a listing, whatever a task did to it since | Keeps it |

A row a person checked or ignored is always kept. The reasons `video_cut` and `timing_changed`, which
a task gave a checked subtitle then, name no case of `NewSubtitleReason` now and read as `New`, and
`NewSubtitleAlertRepository` has such a row read once more, because its kept kinds say Video Changed.

### What the settings keep

The New Subtitles section of the Scanning settings page holds the settings, each read through
`SubtitleChecks::settings()`, which returns a `NewSubtitleSettings`:

| Setting | Key | Default |
|---|---|---|
| List New Subtitles | `SubtitleChecks::ENABLED_SETTING` | On |
| Languages to List | `SubtitleChecks::LANGUAGES_SETTING`, two-letter codes joined by commas | `en` |
| List Subtitles with No Language | `SubtitleChecks::LIST_NO_LANGUAGE_SETTING` | On |
| List Embedded Subtitles | `SubtitleChecks::LIST_EMBEDDED_SETTING` | Off |

While List Embedded Subtitles is off, a subtitle track that arrives inside a video counts as
checked and stays off the list, because the tracks of a downloaded video nearly always match it,
while the subtitle files downloaded from subtitle sites are the ones that need a check. The switch
decides which tracks arrive and takes no row off the page.

A row records its subtitle's language in `language`, as an uppercase two-letter code, or NULL
when it names none. A subtitle file's language is the one `SubtitleLanguageFromName` reads from
its name, and a track's is the one MediaInfo normalized, which `EmbeddedTrackChecks` passes to
`trackArrived()` and `trackFound()`. A row listed before schema step 255 stored no language, so
step 258 gives each such row the language the same two readers give a new row, and leaves NULL on
a row when neither its file name nor its track says a language. `SubtitleLanguageFromName` and `SubtitleNameParser` skip the
one list of sub-labels in `App\Core\Utils\SubtitleNameLabels`, so a name reads as the same
language on this page and in Edit Subtitles. A VobSub `.idx` with several languages goes by the codes
in the file instead, which `VobSubLanguages` reads for both dialogs, because a name has room for one
language. Its row stays one row with one check, and `language` holds the codes joined by commas, such
as `EN,FR`. `SubtitleLanguageList` reads and compares that text, so the settings, the filter, and
its counts find the row by any of its languages. An `.idx` with one language goes by its name. Rows
listed before step 339 are marked in `owes_languages`, and Read New Subtitles reads their files and
clears the marks, because a schema step must not wait for a disk that may be away. A file that cannot
be opened gets another mark, 2, which starts no run by itself, so a drive that stays away does not
start one run after another. Every later run tries such a file again, and its closing sentence says
how many it could not open. Until then the row shows the language of the file name. Step 264 writes again the language of each file
row whose name reads differently behind a label, such as `Movie.en.commentary.srt`, and no other
row. The settings keep a row on the page when one of its languages is in
Languages to List, or it has none while List Subtitles with No Language is on.
`subtitleArrived()` and `trackArrived()` leave off a new subtitle the settings would not keep,
with the answer `LeftOut`, and every read of the page applies the same rule, so a language taken
out of Languages to List leaves the page and the top bar's count at once, and its rows come back
with their states when the language is added again.

### The page's reads and actions

The New Subtitles page names its rows with a `NewSubtitleFilter`, which `fromInput()` reads from
the query keys `status`, `show`, `origin`, `languages[]`, `alert`, and `q`, and an action takes a
`NewSubtitleSelection`, either the IDs a person checked or every row a filter matches on every
page, which Select All Shown makes and which is read again when the action runs. Select All Shown
names the rows that wait whatever status the list shows, because only a row that waits has a box,
so on All it leaves the checked and ignored rows alone, and on Checked or Ignored it holds nothing.

| Method | For |
|---|---|
| `listings($filter, $limit, $offset, $order)` and `count($filter)` | One page of rows, grouped by title and season, with the titles in the `NewSubtitleOrder` the `sort` key names, and the pager's total. Newest orders the titles by the newest row of each that the filter matches |
| `statusCounts($filter)` | The counts in the status menu, whatever status the filter names |
| `languageCounts($filter)` | The languages of the list, most rows first, whatever languages the filter names |
| `alertCounts($filter)` | How many rows show each `NewSubtitleAlertKind`, and `all` for every row, whatever kind the filter names, which the Alerts menu lists |
| `selectionCounts($selection)` | How many files and tracks the bar of a selection names |
| `markSelectionChecked($selection, $kind, $progress)`, `ignore($selection)`, `stopIgnoring($selection)` | Mark as Checked, Ignore, and Stop Ignoring. With `$progress`, as Mark New Subtitles as Checked passes it, the rows are marked a thousand at a time, each thousand in its own transaction, and the callback can stop the marking between two of them |
| `trashFileIds($selection)` | The `media_files` IDs of the subtitle files of a selection, never a track, which the page hands to Tabularr's own Delete dialog |
| `listLibrary($libraryId)` | List Existing Subtitles, which reads the files in chunks of 2,000 and lists those the settings keep, each by its edge hash and size, or by the hash of its content when it has no edge hash, and the tracks the settings keep while List Embedded Subtitles is on, and returns an `ExistingSubtitlesListed`, whose `sentence()` is the line under the button |
| `listEveryLibrary()` | List Existing Subtitles with All Libraries chosen, which lists each library in turn and adds up what each listed and left out with `ExistingSubtitlesListed::ofEveryLibrary()` |

Both tables cascade from `media_items` and `media_files`, so only the purge a person confirms
removes them, and the purge's dialog says so.

### How open pages follow the list

`NewSubtitlesNotifier::changed()` publishes `subtitles.new.changed` with the waiting count on the
tasks topic, which every page subscribes to, once after the changes of one request or one task's
batch. A task's batch publishes it only when `SubtitleChecks::holdsAnyOf()` finds a row for one of
the files it changed or for their media item, so a move of thousands of videos the page holds
nothing of sends no notice per file. mercure.js raises it as `new-subtitles-changed` on the page's body. The top bar's alerts,
where New Subtitles is an alert page of `AppDestination`, fetch their counts again on that event,
and an open New Subtitles page draws the page it shows again when the event carries a count, on
any status, with no row checked and no row just crossed out, because drawing it again would lose them.
It keeps the keyboard focus on the control of the same row, or of the row that took that row's
place, because the swap removes the focused button, and it keeps the line an action wrote above
the list. A row drawn again on its own, out of band, as a live update and a row's own buttons
draw it, keeps the focus the same way through `keepRowFocus()` and `restoreRowFocus()`, and the
strip of Edit Subtitles, which a live update and its own buttons draw again whole, keeps it on the
control in the same place through `keepStripFocus()` and `restoreStripFocus()`, because HTMX
puts the focus back only on a control with an ID, which none of these buttons has, and neither
scrolls the page. It waits while an action of the page itself is on its way, because the hub's event for
that action can arrive before the action's answer, and a redraw sent then would land after the
answer and wipe the rows and the line it drew. A row a mark of this tab crossed out carries
`data-just-marked`, because every row of Checked is drawn crossed out as well.

A mark names the rows it marked as checked in the event's `checked`, which
`NewSubtitlesPage::mark()` passes to the notifier, and Ignore names the rows it ignored in
`ignored`, which `NewSubtitlesPage::ignore()` passes. Checked and Ignore in the strip of Edit
Subtitles raise the same event in their own tab through `HX-Trigger`, with `checked` or
`ignored` and no count. A page that shows one of those rows asks
`GET /partials/new-subtitles/rows` for them, which draws each one in its place as just checked or
just ignored, crossed out, with the Checked or the Ignored badge, reads no subtitle, and leaves the
line above the list alone, so the row changes at once in this tab and in every other tab, even
while the list holds a selection, and the list is not drawn again. A row already drawn crossed
out is asked for no more, and an event whose rows the page does not show draws the page again as
before.
The page element sends that request, never the toolbar's form, because the answer replaces the
toolbar and HTMX drops a request that waits on an element that has left the page. A change that
arrives while the list is being drawn is remembered, and the list is drawn once more when the
drawing ends, so every download of a burst shows. A list that holds Select All Shown is not drawn
again, and its line and its bar take the new count of the subtitles that wait instead.
A list that is not drawn again because it holds a selection, a row just crossed out, or an action
on its way says how many subtitles arrived meanwhile in `#new-subtitles-arrivals` above it, with
a Show Them button that draws it again and puts the check marks and Select All Shown back. The
list carries the time it was drawn in `data-drawn-at`, which `NewSubtitlesPage::page()` takes
before it reads the rows, and the counts request sends it as `since` with the rows the page shows
as `shown[]`, so its answer adds `arrived`, the subtitles that wait and match the filters, were
listed at that time or later, and are not on the page, which
`SubtitleCheckRepository::waitingListedSince()` counts. A subtitle listed in the second of the
drawing counts, because `listed_at` holds whole seconds. Checked and Ignored count none. The
request also sends the list's `page`, and the answer adds `arrivedHere`, how many of those
subtitles land on that page now, which `NewSubtitlesPage::arrivedOnPage()` counts from the rows a
drawing of the page would show. A list of more than one page, whose `data-pages` says so, uses it
to say how many of them land on the page that is shown, and offers no Show Them when none does,
because Show Them draws only that page. Show Them then says in `#new-subtitles-notice` how many
checked rows moved off the page, because a row it no longer shows loses its check. The read of
unread rows, `POST /ui/new-subtitles/facts`, answers the rows alone and leaves that line as it is.
The end of a scan or of Mark New Subtitles as Checked asks for the same count when the list is held.
The status menu's counts come from `POST /ui/new-subtitles/counts` with the toolbar's filters,
after that event and after each action of the page itself, because the event's number is the
count of every subtitle that waits and names neither the filters nor Checked and Ignored. A scan never calls the notifier, because the alerts and the page also follow
the `scan-state-changed` event a finished scan raises, so a scan that lists a thousand subtitles
sends no event for each.

### Reading the rows in the background

Read New Subtitles, a system task, reads every row whose alerts are not known, so the page draws
each row's alerts before a person opens it and the Alerts filter finds every row by them. A row's
alerts are known when `runtime.cache_new_subtitle_alerts`, runtime step R104, keeps a row of its
`new_subtitle_id` with the row's `subtitle_hash` and `listed_at` and the current rules key of
`SubtitleFactsRules::key()`. The kept row holds `alert_kinds`, a bit mask of
`NewSubtitleAlertKind`, which `NewSubtitleAlertKind::maskOf()` works out from the same
`SubtitleRowFacts` the row draws. A row listed again, such as a checked subtitle that waits again,
changes its `listed_at`, and a subtitle rewritten in place changes its hash, so its kept kinds no
longer count, and an update that changes the rules key reads every row again.
`R113NewSubtitlesReadAgainForTheirAudioCheck` takes every kept row away once, so every row is
read again under the rule that a row the audio has not checked is Audio Not Checked, with a
comparison that uses only a reference the audio found in sync, and while Check New Subtitles
Against the Audio is For Every New Subtitle the read asks for the row's own check.

`ReadNewSubtitlesDuty`, a duty of the background runner, starts the task, whatever listed the
subtitle: a scan, the folder watcher, a subtitle manager, a task, or List Existing Subtitles. Every
5 seconds it reads the newest `listed_at` of the rows that are not checked, which
`idx_media_new_subtitles_waiting` answers at once, and asks `NewSubtitleAlertRepository::anyOwed()`,
which reads every row of the page when none is owed, only when that time, the rules key, or the
settings that decide which rows the page shows changed, or 5 minutes after its last look. It
starts nothing while New Subtitles is off, while a run is unfinished, or while a library scan runs
or waits. A run that leaves rows owed with nothing listed since, such as tracks whose video cannot
be read, makes the next run wait a minute, then twice as long each time up to an hour. A run it
starts in the first five minutes after the background runner first started waits until then, as
TASK_ENGINE ["The startup wait"](TASK_ENGINE.md#the-startup-wait) describes.

The task reads the rows that wait first and then the checked and the ignored ones, each newest
first, `SettingsRegistry::NEW_SUBTITLES_READ_BATCH` rows, 10, at a time. Each batch is read from
the database by keyset when its turn comes, `NewSubtitleAlertRepository::owedIds()` with
`n.id < :before`, so a run holds one batch whatever the number of rows, which
`ReadNewSubtitlesMemoryTest` holds. The batch goes through `NewSubtitleReads`, a port of the
domain that `NewSubtitleRows` implements, so the task and the page's own request read a row the
same way, and `NewSubtitleRows::readMissing()` keeps the kinds of every row it read, the page's
request included. A row whose video's tracks are being extracted, for its own cues or for the
comparison with a track inside it, is read only in part, and so is a row whose comparison has no
answer because a read failed, such as one of a drive that did not answer. Such a row keeps the kinds
it shows, Not Read among them, so the Alerts filter finds it under each, but with
`NewSubtitleAlertRow::$owed`, which puts `owed:` before its rules key, so every look for owed rows
still finds it. `readRows()` reads a batch of any size in parts of `COMPARE_LIMIT` rows. The task waits for
those extractions at its end and reads each row as its extraction ends, looking every 5 seconds,
for as long as one ends at least every `NEW_SUBTITLES_READ_EXTRACTION_WAIT_SECONDS`, 300, because
the first rows of a library can wait on hundreds of videos, which took about four seconds each to
extract over NFS on a lab guest. A row still waiting then stays owed, and the duty's wait between
runs keeps it from starting run after run for it. It tracks at most 1,000 waiting rows, and the
next run reads the rest. The extractions themselves run in the extraction workers, as background
requests that wait while a library scan runs or waits, so a scan does not share the disk with
them. Before each batch the
task ends if a library scan runs or waits, as Read Detailed MediaInfo does, and the duty starts it
again after the scan. It runs beside every task, as `TaskRegistry::keysBesideEveryTask()` names it,
and on a server with little memory it waits for the other runs, see TASK_ENGINE.md "Background tasks
on a server with little memory".

After each batch `NewSubtitlesNotifier::subtitlesRead($ids)` publishes `subtitles.new.read` with
the rows it read. `SpeechCheckFollowUp` publishes it too when checks against the speech end, with
every row of the checked videos and `checked` true, because a track a check found in sync becomes
the reference of the video's other subtitles and their timing comparisons are made again, so the
page draws every row the event names again, those it read itself included, and no other. mercure.js raises `new-subtitles-read`, and the page asks for the rows of the
event that it shows again, as it does for `subtitles.downloads.read`, so an open page draws each
row's alerts with no request of its own. The page's own read of unread rows stays for the rows the
task has not reached yet. The top bar's count is the count of rows that wait, which the alerts do
not change, so a run changes nothing there.

### The Alerts filter

The Alerts menu of the toolbar narrows the list to one `NewSubtitleAlertKind`, which
`NewSubtitleFilter::$alert` holds and the query key `alert` carries, so it goes in the page's
address but not in the remembered view. `SubtitleCheckRepository` filters it in the database with
`(ALERT_KINDS & :filter_alert) <> 0`, where `NewSubtitleAlertRepository::ALERT_KINDS` reads the
kept mask of the row and gives a row with none kept Not Read, plus Video Changed when its
`reason_kind` is `video_changed` or `subtitle_replaced`, because the reason is known without a read. The list, its count, the
status counts, Select All Shown, Move to Trash, and the arrivals line all go through `where()`, so
they all follow the kind. `NewSubtitlesPage::alertMenu()` lists All with every row's count, then
every kind with its count, and the partial draws a kind whose count is 0 muted with
`combobox-option--muted`, still a choice, as the Subtitle Manager's kind chips draw theirs, so no
check seems to be gone while no row holds its kind. A failed count offers All and the chosen kind
alone, because counts of 0 would say no row holds a kind when nobody knows. The menu names the
address of its counts in `data-counts-url`, and each time it opens, on the combobox's
`combobox-open`, `app/new-subtitles` reads it again and puts the counts in the open menu, because a
live update or a row action changes the rows' alerts after the menu was drawn.

| Kind | Facts |
|---|---|
| `reads_as` | The `language` fact as a warning |
| `ads` | The `clean` fact as a warning |
| `text_errors`, `long_lines` | The `check:` fact of that check as a warning |
| `timing` | The `compare` fact, or a `SubtitleTimingKind`, as a warning |
| `may_be_forced` | The `may_be_forced` fact, a subtitle that may be forced |
| `lines_missing` | The `lines_missing` fact, a stretch without lines |
| `no_language_tag` | The `language` fact as a note |
| `video_changed` | A `reason_kind` of `video_changed` or `subtitle_replaced` |
| `not_read` | A pending fact, `not_read`, `no_cues`, `unreadable`, or `no_video_length`, and a row whose kinds are not kept |
| `audio_not_checked` | A row with no check against the audio, which draws Audio not checked in the muted color with why in its tooltip and offers Check Against Audio, or whose check waits |
| `not_all_checked` | A `not_all_checked` fact of `SubtitleRowFacts`: the cleaner did not run, as on a track whose text is not read yet, an image subtitle, or a WebVTT file, or the language verdict is Undetermined, Unchecked, or Blank, drawn muted as Not all checked, Language unclear, Language not checked, or Blank subtitle |
| `no_alerts` | A row of `NewSubtitleAlerts::isQuiet()`, the green check, which says that every check ran and found nothing, so a row the audio has not checked, or whose check waits, is not, and neither is one of `not_all_checked` |

### Mark as Checked of a large selection

Mark as Checked marks inside its request up to
`SettingsRegistry::NEW_SUBTITLES_MARK_IN_A_TASK_ABOVE` subtitles, 2,000, which take about 0.2
seconds and 40 MB as tracks, while each subtitle file is also read from its drive. A Select All
Shown above that starts the system task Mark New Subtitles as Checked through
`NewSubtitlesMarkTask`, with the page's filters as a query string in its `filter` option, and
answers at once with a line that names the run in `data-new-subtitles-job`. The page follows the
run with `followJob()` from `restore-job.js` and its task events, keeps the run's line in a list
drawn again meanwhile, and draws the list again when the run ends, with the run's closing sentence,
which uses the words of the page's own line. The task resolves the selection when it starts,
marks a thousand rows at a time, and calls `NewSubtitlesNotifier::changed()` once at its end.

### The toast of a Bazarr download

`NewSubtitlesNotifier::bazarrDownloaded($newSubtitleId)` publishes `subtitle.arrived` on the same
topic after an arrival with the Bazarr source that waits for a check, from
`BazarrSubtitleArrivals::written()` and from `TaskSubtitleCheckFollower::inputRegistered()`. The
event carries an ID of its own, the sentence `BazarrArrivalSentence` writes, such as "Bazarr
downloaded English subtitles for Copper Valley (2019), Season 2, Episode 3.", the row's review
address, and the page's address, which `NewSubtitleLinks` builds in the delivery layer. A
subtitle that arrives checked, ignored, or left out raises none.

`app/subtitle-arrival-toast` gathers the arrivals that come within 2.5 seconds of the first one
into one toast, because Bazarr writes a season's subtitles a second or two apart. One arrival's
toast says its sentence, and its Review opens `/new-subtitles?review=<id>`, where the page opens
Edit Subtitles on the row and drops `review` from the address. A burst's toast counts the
subtitles, and its Review opens the page. The toast remembers each ID, so a page that hears the
same event again when its subscriber reconnects raises no second toast, and it accepts only
addresses on Tabularr itself.

### Checked subtitle tracks

`EmbeddedTrackChecks` puts the subtitle tracks inside videos on the page, and it writes only
through `SubtitleChecks`. A track's number is its stream order, which is how Edit Subtitles opens
a track, and its key is `track:`, the ID of the video it was first listed in, and the track's
UID, or its stream order when it has none. The key stays while the track's content does, so a
check of a track belongs to the track and its video as a file's check does.

| When | Call | What it does |
|---|---|---|
| A scan has read the MediaInfo of a video it found new or changed | `videoFound($videoFileId, $tracks)` | Lists each track through `trackFound()`, so a track of a video that replaced another from outside keeps its row |
| A scan or a task renames or moves a video | `videoMoved($oldId, $newId)` | Calls `tracksFollowed()` |
| A scan gives a changed video a new row | `videoUnchanged($oldId, $newId)` | Calls `tracksFollowedUnchanged()`, and the scan lists the video's tracks only when it answers no |
| A task's batch has read the MediaInfo of a video it made | `videoRewritten($oldId, $newId, $change, $before, $after, $facts)` | Carries each track's row as `EmbeddedTrackCarry` decides |

The scan reaches it from `ScannedFilePipeline`, which notes each new or changed video in
`ScanState` past its library path's first scan and moves the rows of a renamed one at once, and
from `ScanEnrichmentRunner`, which lists a noted video's tracks once MediaInfo has read them.
MediaInfo is read for them only while `listsArrivingTracks()` is true. A noted video whose read
failed has no MediaInfo record when its chunk ends, and the note lives only as long as the scan,
so `EmbeddedTrackChecks::oweListing()` keeps it as a `subtitle-track-listing` row of the owed work
ledger `scan_owed_work_items`. A
later scan's gap fill reads only the live files with no MediaInfo, and the chunk that reads an
owed video takes it with `takeOwedListings()` and lists its tracks, so no scan reads a video
again for this. A forced MediaInfo pass takes every owed video except one in the trash, whose listing stays
owed until its copy leaves the trash or its record is purged, and a restore, which reads the MediaInfo of the
video itself, lists its tracks. `owedListingFollows()` moves an owed
listing to the new file when a task writes the video again, to each part of a split, to a joined or
renamed video, and to the original a person restores, and `listOwed()` lists the new file's tracks once
the batch has read its MediaInfo. The tracks a task added did not arrive with the video, so they stay
out: `EmbeddedTrackFacts` records where each mux put them, `StagedFile` keeps it for a video that waits
in Staged Files, and the owed row's `detail` keeps it for a video whose read failed. A task reaches it from
`TaskTrackCheckFollower`, which `BatchItemProcessor` calls after `repopulateMediaInfo()`, with the
old video's tracks from its MediaInfo History snapshot, because the batch purges the old video's
MediaInfo, and with `TaskSubtitleTiming` to say whether the task cut the video or is a person's
script. Without a snapshot, which is when MediaInfo History keeps none, the old tracks are unknown.
A video written again under another name, such as an MP4 file whose subtitles were embedded into an
MKV file, is told from a plain rename by its snapshot or by what the task recorded.

`EmbeddedTrackLineage` pairs each new track with the old track it holds: by UID, then by the same
content in the same language, then by the same name, then by the same content in another language,
because Edit Tracks may relabel a track, then by the same language at the same place. Two
translations of one subtitle often have the same number of lines, so the content in another
language comes after the name. Line counts and
durations are compared only when both tracks hold a line count, because ffmpeg writes no count
into a Matroska track and measures a duration from the start of the file, while mkvmerge writes
the count and measures from the first cue. `EmbeddedTrackCarry` then gives each new track its
carry from how the video changed, `VideoChange::KeptTiming`, `Cut`, or `Outside`, and from what
the task recorded in `EmbeddedTrackFacts` on the file's item data:

- A track a task kept keeps its row and its check.
- A track whose timing a task changed, and every track of a video a task cut, split, or joined, keeps
  its state and takes a new key, whether a task run or a sync in Edit Subtitles changed it, and stays
  off the page when the page did not hold it. Sync Embedded Subtitles and Fix Embedded Subtitles
  record the tracks they retime. Each part of a split takes the rows of the original.
- A checked track of a video a person's script task made waits again, and its other tracks arrive as
  those of a video a scan finds do.
- A new track that no old track explains holds a file Embed Subtitles recorded. The new tracks stand
  in the order the files were embedded, so each is matched by its place when there are as many of
  them as embedded subtitles, and otherwise by its language when only one fits. A picture file
  never fits a text track. The file's row and its check move into the track, which is how a checked file stays checked once it is
  embedded. The check of a VobSub file with several languages moves into each of its tracks, because
  the person checked the whole file.
- A track no new track holds leaves the page with its video, because a row whose file is gone is
  not shown.
- Without the old video's tracks, which is after every split, because the original leaves with
  no later version, and while MediaInfo History keeps nothing, the carry is decided from the
  rows the page holds on the old video, which `SubtitleChecks::trackKeysOf()` reads. A row
  follows the new track with the UID its key names, so the check of a removed track never passes
  to the track that took its number, and a row whose key names no UID follows the track at its
  number. A file Embed Subtitles embedded is looked for among the last tracks, as many of them as it
  embedded, because the tools add those after the tracks the video keeps.

While List Embedded Subtitles is off, which is its default, a track that arrives inside a video
gets no row, because subtitles inside a downloaded video were nearly always checked by the
uploader or come from the streaming service the video came from. Such a track counts as checked.
A file Tabularr embeds keeps its row whichever way the switch is set. While the switch is on, a track
in a new video is listed, and a track a task added or cut is not, as "What New Subtitles is for" says.
While List New Subtitles is off, nothing joins the page, and the rows it holds still follow their
tracks.

`SubtitleChecks::listLibrary()` lists every subtitle track MediaInfo read inside the library's
videos too while List Embedded Subtitles is on, through `SubtitleCheckRepository::listLibraryTracks()`,
with the same key a scan gives the track. The page draws a track's row from `listings()` and
`listingsByIds()`, whose `NewSubtitleListing` holds the track's `trackNumber` and what MediaInfo
read of it: `trackTitle`, `trackLanguage`, `trackServiceKind`, which holds `HI` for a hearing
impaired track, `trackDefault`, `trackForced`, and `trackUniqueId`. A track's row opens in Edit
Subtitles with `sourceKey()` in `opened_keys[]`, which is the key Edit Subtitles gives the track,
`embedded:<video id>:uid:<UID>`, or `embedded:<video id>:order:<number>` for a track with no UID.

### What a row says about its subtitle

A row says how its subtitle's cues measure against the video's length, how many cues the
cleaner would remove, and what each content check found. `App\MediaProcessing\Subtitles\Facts` works them out once for each content
and keeps them in `runtime.cache_subtitle_content_facts`, keyed by the row's subtitle hash, so the
page never opens a subtitle file while it draws. The facts are the cues' count, the first start,
the last end, the cleaner's counts, and
the `LanguageDetection` of the cues' text, which `TextLanguageDetector` reads from the text
`LanguageTagChecker::cueText()` joins, the same text Check Actual Subtitle Language reads. An image
track keeps no language, because its cues hold no text.

The facts also keep a list of `SubtitleContentFinding`, one for each `SubtitleContentCheck` that
found something, in `findings_json`, runtime step R80. A finding holds the check, the count of
cues, and the text of one cue as an example, cut to 80 characters. The cleaner runs twice, for
every language and without the file's name, because the facts belong to the content alone. The
first run takes the Fix tasks' cleaning defaults with Advertisements on, which keep credits, so
`Ads` counts the advertisements a Fix with Subtitle Cleaning on would remove, with its first removed cue. The second takes Clean Subtitle
Files' defaults, and `Credits` counts the cues only it removes, which Clean removes and Fix keeps,
so a subtitle from a disc or a streaming service whose one removable cue is a captioning credit
raises no `Ads`. The row's sentence for the cleaner names the advertisements and then the credits,
and the strip's Clean removes both. The example of a check of `SubtitleFixChecks` is the first of
its cues that the cleaner keeps, because `Ads` already shows a removed one. `LongLines` and `TextErrors` come from
`SubtitleFixChecks::findings()`, which runs the fixer's preview once on an SRT file's text with
every option of Fix Subtitles off except the ones of its `OPTIONS`, and counts the cues of each
changed group once for each check that the group's `FixReason`s map to in `REASONS`. Wrap Long
Lines runs with Keep Line Breaks, so `LongLines` counts only a line longer than the wrap length as
the fixer measures it, which leaves brackets, parentheses, quotation marks, slashes, and music
notes out of a line's length, reads `<br>` as a line break, and leaves out the spaces at the end of
a line, which draw nothing, so a plain count of the characters on a line can differ from it.
Repair Text Errors runs, and so does the clean first with its ad checks off, so the cleaner makes
only its text corrections, and `TextErrors` counts a cue that either changes. A subtitle from a
disc or a streaming service raises no `TextErrors`, because both repair only what no correct
subtitle holds. The fixer repairs letters that a scan of English text misread, such as a lone
lowercase i, `yOu`, or `Dont`, from the list of `OcrMisreadings`, which the tasks that read
image-based subtitles repair what Tesseract read with too, so `TextErrors` counts every
misreading the OCR task repairs and the two never repair differently. A repair joins that list
only when it changes no line of 400,000 typed subtitle lines of its language, whole or wrapped
into two lines, and one that changes typed lines stays in `OcrRepairs`, which only the OCR task
makes. An l read for the I that opens an English word, as in lwant or lnspector, is told from a name
by the two word lists of `EnglishWordsReadWithL`, which are cut from the SCOWL list to the words the
typed lines hold. `OcrMisreadings::of()` holds a list for English, French, Swedish, and Spanish, keyed by the
ISO 639-2 code Tesseract's models use, and the fixer takes the list of the language
`RepairLanguageRule` decides: the language `TextLanguageDetector` reads the cues' text as when
`isReliable()` says it is sure, whatever the name claims, and otherwise the language the name
claims, with `.enm` read as English. A subtitle neither names gets no list, so a French repair
never reaches English text, and a correct subtitle in Italian or Polish, which write "i" as a
word, is never given the English list. The facts are kept by the content and know no name, so
`SubtitleContentFactsReader` counts a text the detector reads surely once, with its language, and
any other text once for each name a list depends on, the four languages of `OcrMisreadings` and a
name that claims none, through `SubtitleFixChecks::findings()`. A finding the same for every name
is kept once, and any other carries in `findings_json` the `OcrMisreadings::listLanguage()` of the
names it holds for. `NewSubtitleRows` reads the row's file name, or for a track the name Fix
Embedded Subtitles gives its copy, with `RepairLanguageFromName`, the class the fixer reads names
with, and keeps only the findings that hold for it through `SubtitleContentFacts::forName()`, so
`TextErrors` and Fix agree on every subtitle. In a subtitle that gets those
repairs, the fixer also writes back as music notes the question marks that a code page with no
music note, such as Windows-1252, left in their place, as in `?if it told that i love`, which
`LostMusicNotes` decides once for the whole subtitle. It reads the cues as they were before the
clean that runs first, which `FixPreview` and Fix Subtitle Files pass to `SubFixerRunner`, because
that clean turns a lyric between `#` signs into one between notes, and a subtitle may write some
lyrics between `#` signs and lose the notes of others. It decides so when at least three lines open
with a question mark before a word, no cue holds a music note in any form a repair turns into one,
and no question mark stands between two letters, as a lost apostrophe leaves one in `don?t`. It
then turns into notes a question mark that opens a word, one with a space before it and a space,
a tag, or the line's end after it, and a line of two or more question marks alone, and it keeps a
line of a single question mark and a question mark beside another or an exclamation mark, as in
`?!`. Only English gets the repair, because a question mark at the start of a line in Spanish is
as likely a lost `¿`, and in French a lost capital with an accent, as in `?a` for `Ça`, and French
writes a space before its question marks. A new check is a case of
`SubtitleContentCheck`, the options that turn its rule on, and its reason in `REASONS`, and the
row, the strip, and the label rule's test then show it without another change. The checks run
where the facts are read, on arrival or in the request that follows the page, and never while
the page draws. The fixer's run is most of what a reading costs: on 150 SRT files from fans and
from OCR, of 935 cues on average, a reading takes 194 ms a file, where it took 137 ms before
Repair Text Errors ran in the check, so the request that reads 20 unread rows after the page
draws takes up to about 4 seconds. A
kept row carries a rules key, the facts' version and the hash of the cleaner's shipped patterns,
so an update that changes either reads every subtitle again. `SubtitleFactsRules` owns the key, so
`ReadNewSubtitlesDuty` reads it without building the reader, which the runner would otherwise hold
for its whole life. runtime.db may lose the table, and a
lost row is read again.

| Call | What it does |
|---|---|
| `SubtitleContentFactsService::known($hashes)` | The kept facts of each hash, which the page reads in one query per 500 rows while it draws. A hash without current facts is absent. |
| `SubtitleContentFactsService::readMissing($pathsByHash)` | Reads at most 40 files of the hashes without facts, in a request of the page's own after it drew, and answers the facts of every hash it now knows. A file whose content no longer has the row's hash changed since it was listed, so nothing is kept for it. A row listed from a whole library carries the edge key until a mark reads its content, so its facts are kept under the edge key and the content hash. A file another program rewrote in place carries a version key of its listed hash and its size and time, and storing a new version removes the facts and the timing comparisons of the file's other versions, so a subtitle rewritten again and again keeps one version's rows. |
| `SubtitleContentFactsService::remember($hash, $bytes, $extension)` | Works out and keeps the facts of bytes a caller already holds. |
| `SubtitleContentFactsService::keep($hash, $facts)` | Keeps facts a caller read itself, such as the cues of a track inside a video, under the row's subtitle hash. |
| `SubtitleRowFacts::describe($facts, $videoMs, $videoFps, $wholeVideo, $comparison, $language)->facts()` | The row's facts in the order it shows them, from kept facts and the video's MediaInfo. `$wholeVideo` is false for a subtitle of some lines, as `SubtitleLineCoverage` reads it. `$language` is the `SubtitleTextLanguage` that `NewSubtitleRows` makes with `LanguageTagChecker::checkDetection()` from the kept detection and the row's language, so the page judges the tag with the same certainty rule as Check Actual Subtitle Language. A `Mislabeled` verdict becomes the warning "Reads as French", an `Untagged` verdict becomes the note "French, no tag", which asks for no look and never wears the label of the rows Reads as Another Language holds, and the other verdicts say nothing, so the page says something of every subtitle the task lists. |

Each fact has a `label`, a few words the row shows, such as "Ends 41 min late" or
"Ads found", and a `sentence`, the whole sentence with its count and an example, which the
label's tooltip shows on the row and in Edit Subtitles' strip. A label follows CODING_STANDARDS
"Alert labels", which `NewSubtitleAlertLabelRuleTest` holds, and `DurationFormatter::alertLabel()` writes the spans
short enough for it. `warns` asks for a look, which the page draws in the warning
color, and `pending` says Tabularr has not measured it yet, which the page draws muted. `kind` is
`not_read`, `clean`, `check:` with a `SubtitleContentCheck` value, `compare`, `language`, or a `SubtitleTimingKind` value, and `speed` is the Basic Sync speed a frame
rate fact names, such as `23.976_25`, for the button beside it. A row whose facts are not kept
yet has the one fact "Not read yet", and a subtitle whose cues cannot be read has no cleaner fact,
because the timing fact already says why.

A track inside a video is measured from what MediaInfo read of it, which
`NewSubtitleDetailsRepository::trackReadings()` reads for the page's videos: its cue count, the
`element_count` or the `frame_count`, and its length, which MediaInfo counts from the first cue
to the end of the last. A track MediaInfo counted no cue in says "No cues". A text track
measured this way has had neither the cleaner, nor the checks of `SubtitleFixChecks`, nor the
language check, so its row shows the muted Not all checked of `NewSubtitleRows::TRACK_NOT_CLEANED`
in place of the green check until its text is read. `readMissing()` reads the text of every text
track from a video the cache has extracted already, with `EmbeddedTrackCueFacts::read()` and
`$startsExtraction` off, so it never starts a read of the video for this, and the check against
the audio of the track extracts it: `SpeechCheckFollowUp` reads the row again when the check
ends, which then finds the text. A track whose read of its text failed, an
`EmbeddedTrackCueRead::failed()` while its comparison has not ended with no line read, is measured
from MediaInfo too, and `trackFacts()` carries the failure into its facts with `readFailed`, so its
Not all checked says `NewSubtitleRows::TRACK_READ_FAILED`: the read failed, and New Subtitles reads
it again once `EMBEDDED_TEXT_FAILURE_RETRY_SECONDS` have passed since the failure, because
`EmbeddedTextCache::lookup()` reports the failure until then and New Subtitles starts the read again
after that time, for a first failure, when it lists a track whose cues it reads. Edit Subtitles reads
it again then too. Each fact that would say Not read yet, the row's only fact for a track whose
length MediaInfo does not know and the count of its lines beside Not all checked for one whose length
it knows, says Read failed with `NewSubtitleRows::TRACK_READ_FAILED_AGAIN` in its place
(`SubtitleRowFacts::describe()` with `readFailed`), and the track stays one Read New Subtitles reads.
A read that fails twice is lasting, and
its comparison then ends with no line read, so the row says `TRACK_UNREADABLE` instead. An image track holds no text, so its row says why with
`IMAGE_NOT_CHECKED` and never shows the green check. MediaInfo reads no time for the first cue, so a length that is short can
mean a first cue that comes late as well as cues that stop early. A track whose length is under
half the video's, or that has no length, therefore has its own cues read before its row says
where they stop, as `NewSubtitleRows::readsTrackCues()` decides:

- The page draws such a track as "Not read yet" until its cues are kept, and the request that
  follows the page, `NewSubtitleRows::readMissing()`, reads them through
  `EmbeddedTrackCueFacts`, which reads the embedded text cache that Edit Subtitles' preview
  reads, and keeps them with `keep()` under the row's subtitle hash. A text track's file goes
  through `SubtitleContentFactsReader::read()`, as a subtitle file's bytes do, so the cleaner,
  the text checks, and the language check run on it in the same read.
- The cache answers at once for a video it extracted before. Otherwise it starts one extraction
  of the video in a detached worker and answers pending, and the row names the subscribe
  address of `MercureTopics::embeddedText()` in `data-facts-wait`, so the page asks for the row
  again when `embedded.text.extracted` names the video.
- A video or a track the cache cannot read is measured from MediaInfo, as a longer track is.

The page sends that request, `POST /ui/new-subtitles/facts`, for at most five rows at a time and
never while an earlier one is on its way, so the reads of a long list hold one web worker for
about a second at a time and a redraw starts no second request. Only a drawing that settles
inside the list starts one, so a dialog that opens over the page starts none, and the list itself
sends it, so a dialog the body loads does not wait behind it in HTMX's queue. The page sends it only
while no other request of its own is on its way, because HTMX drops a waiting request that a later one
replaces, and the end of that other request asks again. The rows asked for longest ago go first, so
rows that cannot be read yet never hold back the rows below them. After an answer such as 500 or 503,
or none, the page waits 5 seconds before it asks again, twice as long each time up to 5 minutes. The
request lets go
of the session before it reads a file, because it is a POST, which the kernel's release for GET
and HEAD does not cover. It asks no subtitle manager, as
[SUBTITLE_MANAGER_CONNECTIONS.md](SUBTITLE_MANAGER_CONNECTIONS.md#what-tabularr-keeps-of-a-download)
says.

A subtitle of some lines, a forced subtitle or a track titled as signs, songs, or forced, may stop
long before the video does, so `SubtitleLineCoverage::runsTheWholeVideo()` is false for it and its
early end is `ends_early_by_subtitle`, which asks for no look. A subtitle file's name is not read
for such a word, because a film may be called "Signs".

A forced subtitle that neither its flag, its file name, nor its title marks is told by how few
spoken lines it has, which `SubtitleLineCoverage::mayBeForced()` judges from the
`SubtitleLineCounts` the timing comparison kept: when a text track inside the video in its
language, itself not marked as one of some lines, has at least `TRACK_RATIO`, 3, times its
spoken lines, whatever the check of that track against the speech found, because the rule counts
lines and reads no times, and when there is no such track at hand, when it has fewer than `LINES_PER_MINUTE`, 2,
spoken lines a minute of the video. Each text counts once, because an ASS subtitle of an anime
release draws a sign again on every frame, and counted cue by cue a full subtitle of such a
release held 18,949 lines beside an official one of 393. Such a subtitle gets the fact
`may_be_forced`, labeled May be forced, whose sentence says the count it was judged by and that
Label in Edit Subtitles marks a subtitle as forced, and its timing is measured as a subtitle of some
lines, so it says `ends_early_by_subtitle` in place of `ends_early`. Its row shows no `compare`
fact for a comparison that did not run because of too few lines, and no Audio Sync alert for a check
against the audio that found no change, because May be forced already says that the subtitle has
few lines. The thresholds were set on
the subtitle sync corpus, whose 18,066 text tracks name
their forced flags: the rule finds 686 of the 717 tracks marked forced, and flags none of its
17,256 full tracks, whose spoken lines were at most 2.4 times fewer than another full track's in
their language and never fewer than 3.6 a minute.

A subtitle that runs the whole video and is not judged forced gets the fact `lines_missing`,
labeled by how long the stretches last together, such as Lines missing 4 min, for each stretch
`SubtitleLineGaps::find()` returns: a minute or more without a spoken line, from the end of one
line to the start of the next or from the start of the video, in which the track the
comparison found it lined up with, in its language, has at least 20 spoken lines
two seconds inside each end. The stretch after the last line is never one, because credits and a
closing song run there. The track's lines are moved onto the subtitle's time by the
comparison's offset and speed first. On the corpus's 666 files whose truth track has another track
in its language that is in sync with the audio, with the corrections of 2026-12-10 checked by ear,
the rule as built flags 2 right subtitles, 0.3%, finds the one that leaves out dialogue, and finds 81% of the
copies with two minutes of lines taken out and 88% of those with three minutes taken out. Both
right subtitles it flags are copies of one film whose subtitle for the hearing impaired writes 35
cues of a lone music note where nobody talks, which `DialogueCues` counts as spoken lines. Counting
only lines with words that are not a song would flag none, but it made some of the sync's figures on
the corpus worse, such as the speed cases of real downloads, and found fewer copies with lines taken
out, so the count stays as it is. A check of the speech of the video for such stretches was measured
too and not built, because it flagged 0.6% to 1.5% of the right subtitles depending on which half of
the corpus set its threshold, above the limit of 1 in 100.

`SubtitleTimingFit` compares only where the cues start and stop with the video's length, so a
subtitle two seconds late passes it, and no label or sentence says the subtitle is in sync.

| Kind | Label | When |
|---|---|---|
| `fits` | Ends with video | The last cue ends before the video does, or at most 10 seconds after it |
| `ends_after` | Ends 41 min late | The last cue ends more than 10 seconds after the video |
| `ends_after` with a speed | Speed 23.976 to 25 | The video's frame rate is the pair's target, and the overrun is at least 1% of the video and shrinks inside it at the pair's speed. 23.976 and 24 overrun a 25 frames per second video 0.1% apart, so 23.976 to 25 is named for both |
| `starts_after` | Starts after video | The first cue starts more than 10 seconds after the video ends |
| `ends_early` | Stops at 31% | The last cue ends before 80% of the video, for a subtitle that should run the whole video |
| `ends_early_by_subtitle` | Ends early | The last cue ends before 80% of the video, for a forced subtitle or one of signs and songs. It asks for no look, so only the check's tooltip and Edit Subtitles' strip say it |
| `no_cues` | No cues | The subtitle holds no cue |
| `no_video_length` | Video not measured | MediaInfo has no length for the video |
| `unreadable` | Cues unreadable | The parser could not read the cues, with its reason in the sentence |

### Comparing the timing with a track inside the video

`App\MediaProcessing\Subtitles\Timing\SubtitleTimingComparison::compare($subject, $reference)`
answers the Basic Sync offset and speed that best line up one subtitle's spoken lines with
another's. Each side is a list of `DialogueCues::of()` lines, whose `text` is the hash of the
visible words lowercased with their white space collapsed, the same key Edit Tracks' analysis
keeps in `EmbeddedSubtitleAnalysis::dialogue`, so a track already analyzed is compared without
reading the video again. Sound descriptions and lyrics have no key, and a side with fewer than 20
keyed lines gets `SubtitleTimingMatch::tooFewLines()`. Events of one text that follow each other
within 50 ms are joined into one line first, because an ASS subtitle draws a moving sign as one
event a frame: a lab episode held 33,511 events of 100 texts, which took 81 seconds to compare
before the join and 70 ms after it.

The comparison works in two steps for each speed Basic Sync offers:

1. Every pair of lines votes for the offset that would put them together, in bins of 100 ms over
   `MAX_OFFSET_MS`, ten minutes, each way. `SubtitleTimingMethod::Text` votes with the lines whose texts match and
   skips a text said more than four times. `SubtitleTimingMethod::Timing` votes with every pair of
   starts, and runs only when the text method finds no answer, such as for two languages.
2. The three best windows of a second are scored exactly. A text pair agrees when its start and
   its end both fall within `TOLERANCE_MS`, Edit Tracks' dialogue tolerance of 500 ms, of the
   same text, one to one. A timing pair counts the starts and the ends that a greedy walk pairs
   within the tolerance, which ignores the lines one side has and the other lacks. The offset is
   then refined to the median difference of its pairs.

The best candidate's speed is read again from the least squares slope of its pairs and snapped to
the nearest speed, because a fixed preference for No Change took a 24 to 23.976 shift for an
offset in one random case in thirty. The best candidate's pairs are then fitted again at every
speed, and each fit joins the candidates, because a subtitle that is further off than the ten
minutes the vote covers still agrees at a wrong speed whose drift brings part of it into reach,
and without the true speed among the candidates that wrong speed had no rival. An answer whose
offset is beyond the ten minutes is never found, whatever its score, because the vote that would
have named its rivals did not reach that far. The ten minutes cover a subtitle made for a release with
a recap or a cold open of several minutes. On 504 real pairs a comparison takes 24 ms at the
median and 758 ms at most, and a made-up side of 33,511 events takes 289 ms in two languages. The answer is found only with at least 20 agreeing lines,
30% of the shorter side, and twice the score of the best rival whose mapping differs by more than
two seconds at either end of the subject. Its confidence is the coverage times one less the
rival's share, which the page does not show. `SubtitleTimingComparisonTest` holds the comparison
to a slow search over every offset and speed on made-up shifts, stretches, dropped lines, and
added credits, and to 40 random cases it must never answer wrongly.

`App\MediaProcessing\Subtitles\Facts\SubtitleComparisonService` chooses what a row is compared
with and keeps the answer in `runtime.cache_subtitle_timing_comparisons`, keyed by the row's
subtitle key and the video, with the video's size and modification time, so a replaced video is
compared again. The reference is always a `SubtitleReferenceTrack`, a text track inside the video.
A subtitle file beside the video never judges another subtitle, whatever a check or a person found
of it, because nobody knows whether the other file is any good. The service reads the tracks with
`SubtitleInventoryService::tracksOf()`, from the stored MediaInfo, so it never lists the folder, and
`SubtitleReferenceTrack::of()`, the only way to make a reference, answers null for a file, a
commentary, and an image track. `SubtitleFilesJudgeNoSubtitleTest` holds both.

A track is a reference only once a check against the speech found it in sync,
`SpeechCheckKind::InSync`, because two subtitles off by the same amount line up with each other:
`inSync()` reads the kept checks, and while the setting is For Every New Subtitle asks for the check
of a track that has none, which is passed over meanwhile. Without one the answer is `NoReference`,
and the subtitle's own check decides. The tracks whose analysis is kept come first, and only when
none of them gives a sure answer does `EmbeddedTextCache::lookup()` start the worker for the others
and answer `Waiting`. Within each of the two, a track in the row's language comes first, then one
neither forced nor for the hearing impaired, then the one with the most cues. A track with so few
lines beside the row that `SubtitleLineCoverage::mayBeForced()` holds counts only when the row lines
up with it: it answers when the comparison found the row's shift, and otherwise the next track is
tried without it counting toward the three tried, because a forced subtitle holds only signs and
dialogue in another language, so too few lines in common with it says nothing about the row.

Only settled answers are kept, and they do not run out with time. An answer ends when the subtitle or
the video changes, and when a check against the speech of any subtitle of the video ends, because
`SpeechCheckFollowUp` then deletes the video's answers. `compare()` reads the checks once more after
it saved an answer, so a check that ended while it compared is never missed. A read that failed, such
as one of a drive that did not answer, is not kept as an answer, and its row stays owed to Read New
Subtitles, whose waits between runs grow while nothing else changes. When the tracks in sync change
at each look, `compare()` stops after three tries, keeps nothing, and leaves the row owed.

A video whose tracks no tool can extract is told apart from such a drive. The extraction counts in its
`failure.json` how many times in a row it read the same version of the video and got no subtitles,
leaving out a video that went away while it was read and a tool that is not installed. From
`EmbeddedTextCache::LASTING_ATTEMPTS`, 2, on, `EmbeddedTextLookup::$lasting` is true, and a caller
that passes `retriesLasting: false`, as New Subtitles and a check that no person asked for do, never
has the video read again. `compare()` then settles the row with `NoReference`, with no lines counted
when the row is a track of that video. `SubtitleComparison::readNoLines()` tells such a track, whose
row says that its text could not be read and that it cannot be checked against the audio, and for
which no check is asked. Opening the track in Edit Subtitles or asking for its check tries again, and
an extraction that then succeeds deletes the video's answers, so its rows are read anew.

Each settled answer also keeps the `SubtitleLineCounts` of the row, from what the comparison has at
hand and reading no video: the row's spoken lines, the most of a track in its language whose analysis
is kept, whether or not that track is in sync, and the stretches without lines against the reference
it found, when that one is in its language. A track not extracted yet is not extracted for the count,
so until it is read the row is judged by its lines a minute.

A row with no kept answer says what is still to come, which `unanswered()` reads from the database:
"Timing check waiting" when the video holds a track in sync, and otherwise "Not read yet", because
its lines are to be counted for May be forced and no timing check is coming.

The subtitle itself is kept by the content hash its row holds, which a scan writes, so a subtitle
file another program rewrote in place, such as a sync, would keep the facts and the answer of its
old text until the next scan. `NewSubtitleRows::contentKey()` therefore compares the file's size
and modification time with what `media_files` holds for it, one look at each file a page draws,
and when they differ it keeps the row's facts and its answer by
`SubtitleContentFactsService::versionKey()`, the hash joined to the file's stamp now, so the row
says "Not read yet" and its facts request reads the text the file holds now.
`SubtitleContentFactsService::readMissing()` keeps the facts under that key and under the content
hash, as it does for an edge key. A track, a file the library holds no time for, and a file that
cannot be looked at keep the row's hash. A scan that later writes the new hash makes the row use
it again.

| Call | What it does |
|---|---|
| `SubtitleComparisonService::known($requests)` | The kept answers of the page's rows, which the page reads while it draws. |
| `SubtitleComparisonService::unanswered($requests)` | What a row without a kept answer says, "Timing check waiting" or "Not read yet". The row is marked `data-unread`. |
| `SubtitleComparisonService::compare($request, $now)` | Compares one row, in the page's facts request, which compares at most `COMPARE_LIMIT` rows. A waiting row names `MercureTopics::embeddedText()` of its video in `data-facts-wait`. |
| `SubtitleComparison::label()` and `sentence()` | The row's words. The label is short, such as "Runs 1.4 s late", "Too few lines", or "Timing unclear", and the sentence always names the reference, such as "This subtitle is about 1.4 seconds late against the English subtitle inside the video", and never says the subtitle is in sync. |
| `SubtitleComparison::basicSync()` | The offset and speed Basic Sync opens with, for an answer whose offset is at least `NOTICEABLE_OFFSET_MS`, 300 ms, or whose speed is not No Change. |
| `SubtitleComparison::syncNote()` | The note of Basic Sync's step: the found sentence, the sentence that Tabularr is extracting the reference, or nothing for an unsure answer, too few lines, or no reference. |

A found answer replaces the length check's frame rate button, because it names the speed with
the offset. `Unsure` and too few lines are notes: Neutral alerts that keep the green check, and
only until the subtitle is checked against the audio. `NewSubtitleRows` passes `audioChecked` to
`SubtitleRowFacts::describe()` when the row's `SpeechCheckRow` holds a check that ran, whatever it
found, and `facts()` then leaves out a comparison whose `isNote()` is true, so the row's notes,
every alert's tooltip, the Alerts filter, and a live update all say nothing of it, because the
audio answers what the comparison left open. While the check waits or has not been asked for, as
with Check New Subtitles Against the Audio at When Asked, the note stays, and a comparison that
found an offset or a change of speed stays either way. The row is drawn again when the check ends,
as `SpeechCheckFollowUp` asks with `new-subtitles-read`, and so is the strip of an open Edit
Subtitles whose row, or a row of whose walk, the event names, through `followRead()` in
`app/new-subtitle-walk`.
`NoReference` is kept like any answer, so the video is not looked at again on every request, but
`SubtitleComparison::shows()` is false for it and the row shows no timing fact, because only a
comparison that ran has something to say. The row's Basic Sync button opens Edit Subtitles with `speed` and `offset` in the
address, which `SubtitleManagerController::dialog()` passes as `data-open-offset`, and the strip
holds a Basic Sync button that fills them in again. A found answer that needs no change is no alert
of its own, so `NewSubtitleAlerts` adds its sentence to the tooltip of the row's first alert that
asks for a look, as the green check that holds it otherwise is not drawn beside an alert.
`SubtitleComparisonRepository::prune()`, a step of Prune History and Logs, deletes the answers
older than `KEEP_DAYS`, 30 days, except those of subtitles New Subtitles still lists.

### The strip of Edit Subtitles

Opened from a row, Edit Subtitles draws `partials/new-subtitles-strip.php` as its step 1 footer, in
`.sm-foot-strip`, with the dialog's note on a line above the strip's buttons and no Close button,
because the X at the top closes the dialog. While a task the dialog started runs, `showRefresh()`
moves the note, which says which task runs and that the list updates when it finishes, with
Refresh at its end, into the strip's info callout, which takes `callout--centered` meanwhile, and
the note returns to its line when the task ends. A strip with no callout, and the footer of a
dialog opened anywhere else, draw the running note as a small info callout of its own. The strip shows only what asks for a look, in a small
callout: the sentence of why a row waits again, as `NewSubtitleRowText::reasonSentence()` gives it,
and then the alerts of `NewSubtitleAlerts::asking()` as the labels the row shows, each with its whole
sentence in its tooltip. A strip that nothing asks a look for has no callout. After an action, and
for a row that is checked or ignored, the callout says that in place of the alerts.

The buttons take a row of their own below the callout, `.ns-strip-actions`: Back to New Subtitles
at the far left, and in `.ns-strip-end` at the far right Basic Sync, the requests to Bazarr, Ignore,
and last Checked, or Still Fits the Video for a row whose video changed. The strip has no Clean
button, because the action bar above the list has Clean and the subtitle the dialog opened on is
checked. The strip is
drawn when the dialog opens and again each time the tree refreshes, after the jobs of an applied step
end or on Refresh. `refreshTree()` first loads the preview column of the focused subtitle again,
whose key `focusedPreviewKey()` reads from the new tree, so the cue list and the player's subtitle
show the file as the step left it, and the player, which the column keeps for the same video, stays
at its play position. It then clears the note and asks `GET /partials/new-subtitles/strip/{id}` for
the row its `data-new-subtitle-id` names, which reads the facts of a subtitle version nothing has
read yet, so after Clean the strip no longer says Ads found or offers a Basic Sync that is done.

### From an alert to its step

Each `NewSubtitleAlert` names the step of Edit Subtitles that fixes what it found, a
`SubtitleAction` that `NewSubtitleAlerts::stepOf()` picks by the fact's kind, or null when no step
fixes it. `NewSubtitleAlertsTest` holds the step of every alert the page shows.

| Alert | Step |
|---|---|
| Ads found (`clean`) | Clean |
| Long lines, Text errors (`check:long_lines`, `check:text_errors`) | Fix |
| Reads as French as a warning, or French, no tag as a note (`language`) | Label |
| May be forced (`may_be_forced`) | Label |
| Ends late, Starts after video, Stops early, a timing comparison that found a change, Video changed | Basic Sync |
| Not read yet, No cues, Cues unreadable, Video not measured, a comparison that waits or is not sure, File replaced, Lines missing | None |

Every alert of the row and of the strip is an alert chip, which `AlertChip` draws and
`badge.css` sizes as tall as the buttons beside it, so a wrapped Alerts cell lines up its
lines. An alert with a step draws as a button in its tone, `AlertChip::action()`, whose tooltip ends with
`NewSubtitleAlert::stepSentence()`. On the row it opens `NewSubtitlePageRow::reviewUrl()` with
`step` added, and the speed and the offset of a timing alert, and `SubtitleManagerController::dialog()`
passes the step as `data-open-step`, which `subtitles.mount` opens once the tree has checked the
subtitle, as it opens Basic Sync for `data-open-speed`. In the strip it runs `subtitles.open-step`
on the subtitle the dialog already checked.

Four alerts open their step with values of their own, and every other way into a step keeps what
it starts with today. Text errors opens Fix with `SubtitleFixChecks::fixOptionsFor()`, Repair Text
Errors and the text corrections of Subtitle Cleaning on and every option that retimes, merges,
splits, wraps, moves, restyles, or removes anything else off, and Long lines opens it with Wrap
Long Lines and Keep Line Breaks on and every other option off: the row's address names
`check=text_errors` or `check=long_lines`, the dialog passes the options as `data-open-options`, and the strip's chip
carries them as `data-step-options`. A language alert opens Label with its row's language set to
the language the text reads as, and May be forced with its row's role set to Forced: the address
names `label_language` or `label_role`, the dialog passes them as `data-open-label-values`, and
the strip's chip carries them as `data-label-values`. `labelRowsOf()` of `subtitle-manager.js`
finds the row by the strip's subtitle, which the walk names by its tree row. Nothing is written
until Apply, and a person can still change each value.

`NewSubtitleAlerts::steps()` is every step that fixes one of the row's alerts, the alert of why it
waits again with them, in the bar's order, and `NewSubtitleStrip::fields()` passes it as `steps`,
which the strip writes in `data-alert-steps`. `markAlertSteps()` of `new-subtitle-walk.js` puts
`is-alert-step` on those steps of the bar, and on More when Basic Sync, which sits in its menu, is
one of them, and starts each marked step's tooltip with the alerts it answers. It runs when the
dialog mounts and after each drawing of the strip, so the next subtitle of the walk marks its own
steps. `buttons.css` and `menu.css` draw the mark in the `--accent-highlight` edge and wash, with no
glow.

### The walk of Checked

Review opens Edit Subtitles on a walk through the subtitles of the dialog that wait on New
Subtitles, which `NewSubtitleWalk` orders and `NewSubtitleStrip::walk()` builds from the rows of
the tree's files, `SubtitleCheckRepository::listingsOfFiles()`. A tree row is matched to its row by
the subtitle file's `media_files` row, `SubtitleTreeTrack::$subtitleFileId`, or by the track's
`SubtitleSource::key()`. The walk holds every subtitle of the tree that waits, in the tree's order,
starting at the row Review was pressed on, or at the first selected row in the tree's order for a
Review of a selection, and it comes back round to the subtitles before that one. A checked row is
no step. The dialog selects every subtitle Review named and no other, through
`NewSubtitleWalk::selectedSources()` and `SubtitleTree::withOpenedIds()`, with the walk's first
subtitle first, which the preview opens on, so a step acts on all of them. Its footer holds the
walk as `data-new-subtitle-walk`, with the tree row of each step and of each checked row, and the
Checked badge in `<template data-checked-label>`. The strip names in `data-walk-alerts` the steps
that fix the alerts of each subtitle of the walk that waits, and `markAlertSteps()` marks in the
bar the steps of every selected subtitle, each time the strip is drawn and each time
`subtitles:selection` says the selection changed.

The strip names the steps in `data-walk`, and Checked and Ignore send them as `walk[]`. Each
answers with the strip of the next step that still waits, by `NewSubtitleStrip::next()`, and
raises `new-subtitles-walk` with the row it marked and the next one, or 0 when none is left.
`new-subtitle-walk.js` then puts the Checked label in the status cell of the tree row Checked
marked, and shows the next subtitle with `showSource()` of `subtitle-tree.js`, which opens its file
row and loads its preview without changing the selection, because the selection is the person's,
or closes the dialog through its X. A strip drawn again after a step sends the walk too, so
`.ns-strip-left` keeps counting how many steps still wait, such as "2 of 5 still wait", which the
strip shows while the walk holds more than one step. A
`new-subtitles-changed` that names a count, which another tab, a task, or Bazarr raised, draws the
strip again through `drawStrip()`, so the count follows a subtitle of the walk checked elsewhere,
while the strip's own Checked and Ignore answer with the strip and name no count. The X closes the
dialog at any point and leaves the rest waiting.

A Review of a selection, `new-subtitles.review-selection` in the bar, sends the video of each
checked row of the page shown once in `file_ids[]`, the folder of a subtitle file with no video in
`folder_paths[]`, and the rows in `new_subtitles[]`, at most `REVIEW_MOST`, 100, which is one page of
the list, so the dialog loads at most 100 videos. With Select All Shown on, it takes the rows of the
page shown.

A selected row the tree does not hold, such as a subtitle file that is not on disk, is no step,
and `NewSubtitleWalk::$missing` names it, the first selected row included, so the walk starts at
the first selected row the tree holds. The strip then says in a warning above its callout how many
of the selected subtitles are not in Edit Subtitles and that the New Subtitles page reviews them.
It keeps that number in `data-missing`, which Checked and Ignore send as `missing` and a strip drawn
again sends through `walkParams()`, so every step of the walk says it. A Review of one row opens on
that row whether the tree holds it or not, so it names no row as missing.

### A row follows its file to the episode

`media_new_subtitles.media_item_id` is the line of the video the row's file goes with, which is
`COALESCE(video_item_id, id)` of the file's own line. A subtitle that a subtitle manager reports
before a scan has registered its video gets a line of its own that names no video, because a
companion may find an episode and never create one. Until its video is registered, the
group of a series row with no episode says "Episode not matched", and
`NewSubtitleRowText::groupSub()` says Movie only for a title whose kind is movie.

Registering a video is a scan's work, as LIBRARY_SCAN_CONTRACT.md says, so
`BazarrSubtitleArrivals::written()` asks for a scan when `SubtitleChecks::holdsVideoOf()` finds no
live video on the subtitle's item. It queues a plain scan of the title's folder through
`ChangeScanQueue`, as the folder watcher queues one, so a scan that already waits takes the folder
in, and a library whose first scan has not started reads the folder then. That scan registers the
video, and its `CompanionItemReclaimer` gives the subtitle's line the video's line.

The row follows its file through the trigger `media_new_subtitles_follow_file`, which
`CurrentSchema::newSubtitlesFollowFileTrigger()` declares on `media_files`, and through the triggers
of `CurrentSchema::sideFileLineTriggers()`, which move the rows when a subtitle's line takes or leaves
a video. Whenever a file gets another line, or its line another video, its rows take the line of the
video it goes with, so the page shows the season and the episode and a
request to Bazarr names the episode. They are triggers because several statements write
`media_files.media_item_id` or `media_items.video_item_id`: `placeSideFile()` for the reclaimer,
`UnparsedNameRereader`, `FilmExtraItemMover`, and the revive after a purge, and the statements that
renumber a part and fold two titles into one. The check the row names moves with it when it was
made on the earlier line, so a later rewrite of the video still carries it, and when the new line
already holds the same check the row names that one. A file that loses its line keeps its row where
it was. Schema step
276 adds the trigger and moves the rows an earlier version left on the item of a series.

## Routes

| Route | Returns |
|---|---|
| `GET /partials/subtitles` | The modal for `file_ids[]` or one title-scope `folder_path`, opened on the subtitle files in `opened_ids[]` |
| `GET /partials/subtitles/tree` | The whole tree, for a caller that changed the files |
| `GET /partials/subtitles/video` | One file's block, with its text read, for rows in view |
| `POST /ui/subtitles/view` | Saves the remembered filters, columns, rail, and video sizes in `app_settings`, so they follow the user across browsers |
| `GET /partials/subtitles/preview` | The preview column for one source key |
| `GET /partials/subtitles/preview/raw` | The raw text view |
| `GET /ui/subtitles/source-file` | A source's text or PGS stream, for a player, or with `download=1` the file as it is on disk. An external file that is a link to a file outside every library answers `403`, and a text file larger than 16 MB answers `413` with a sentence, which the video of a step 2 panel shows in its place |
| `GET /ui/subtitles/cues` | An embedded track's cues, or a pending state |
| `GET /ui/subtitles/cue-images` | The images of up to 60 cues of an image-based track, as PNGs in base64. `media_file_id` names the video, `track` the track's place among its subtitle tracks, and `cues` the cues, counted from 0. A cue or a track that does not exist answers `404`, and a track whose copy is gone `409` |
| `POST /ui/subtitles/received`, `PUT …/received/{id}`, `POST …/received/{id}/analyze`, `DELETE …/received/{id}`, `POST …/received/discard` | Receiving, analyzing, and discarding a dropped file |
| `POST /partials/subtitles/step/{action}` | Step 2 for the posted subtitles, as three `data-step-part` parts: header, body, and footer. A previewed action also takes `options`, `preset`, and `focus`. An external file that is a link to a file outside every library previews no text |
| `POST /ui/subtitles/apply/{action}/check` | The routing and every refusal, without launching |
| `POST /ui/subtitles/apply/{action}` | Launches one task per file kind. `action` is `name`, `clean`, `fix`, `sync`, `convert`, `cover`, `upload`, `extract`, `embed`, or `trash` |

## Front end

The server renders the tree, the step 2 panels, and the diff as partials. A module owns only
what cannot be a partial.

| Module | Owns |
|---|---|
| `subtitle-manager.js` | Opening the modal, the step switch and Back, and the launch |
| `subtitle-tree.js` | Selection, the chip and checkbox link, the `+N` menu, columns, expand and collapse, and opening on a subtitle file |
| `subtitle-filters.js` | Which rows the filters hide, and everything the modal says about it, in the words of `hidden-line.js` |
| `received-subtitles.js` | Dropped files, their transfer and analysis |
| `subtitle-preview.js` | The player mount, the cue table, sorting, Follow video, which a person's scroll of the cue list turns off, and the Timing switch |
| `subtitle-step-table.js` | Step 2's rows, row selection with modifier keys, the bulk controls, and the list of cues Edit and Spelling share, with its undo history |
| `subtitle-step-spelling.js` | The Spelling step: each cue's image over its text, the text edited in place, and the keys |
| `subtitle-cue-images.js` | Which image belongs to which cue, where its lines stand, and the requests for the images near the screen |
| `subtitle-word-places.js` | Where Find Next and Replace All find a text, with Whole Words on only where it is no part of a longer word |
| `diff-view.js` | Every diff's folds and their reveals, Surrounding cues, Changes only, and the kind chips, kept apart per scope |
| `subtitle-diff.js` | Keep and Remove, the Only with changes switch, and the analysis of every selected subtitle in Clean, Fix, and Cover |
| `subtitle-step-options.js` | Step 2's options panel, the More Options count of changed options, the preset menu, and Save As |
| `subtitle-step-layout.js` | Step 2's video size, the Auto Scroll switch of the Edit step, and the list that folds to a rail |
| `subtitle-step-follow.js` | Whether the Edit step follows its playing video, and the video's time for every frame |
| `subtitle-step-rows.js` | Which rows of a long list are in the page, the height of the ones that are not, and the redraw that waits while a person holds something |
| `subtitle-step-lost.js` | The edits that no longer fit a subtitle, with the buttons to copy and to discard them |
| `subtitle-step-cue-list.js` | How the Edit step's table scrolls to a row and along with the video, and a person's own scroll of it |
| `narrow-window.js` | Whether the window is Narrow, where the preview and step 2's list open folded |
| `subtitle-step-player.js` | Step 2's optional video, which stays while another subtitle of the same file is chosen |
| `subtitle-audio.js` | The audio track menu below both players, which starts on a track the person picked, else in Sync to Audio on the track the check listened to, else on the audio in the subtitle's language, which a received file has from its row in the Upload step, else on the stream playback chose, and keeps a person's pick for each video until the dialog opens again |
| `subtitle-step-sync.js` | Basic Sync's offset, step size, and speed, and the cue list and video it retimes while a value changes |
| `subtitle-step-convert.js` | Convert's target format, and its Before and After switch |
| `subtitle-step-cover.js` | Cover's Position strip, the box drag on the video, its Before and After switch, and Jump to Cue |
| `subtitle-fonts.js` | The bundled face of each font an ASS preview names, with Liberation Sans for Arial and for a font the app lacks |

### Narrow windows

Below 960 px the preview column is a rail that opens over the list from its end, and step 2's list
is one that opens over the panel from its start. Both open folded there, and a fold made there is
not remembered. Step 2's options open over the cues. The panel's title leaves, because the
dialog's header says it, and its description takes the line above the preset and the video size.

### Room for the cues

Where a step 2 panel has room for fewer than four cues, its counts take one line that scrolls, and
the video opens Hidden until the person picks a size. Cover keeps its video, because its box is
dragged on it. `subtitle-step-layout.js` measures the panel at each draw and at each resize.

The action's own options open under its name, as Fix Options, and the footer's Run Options hold
what the run does besides: the rescan, the rename, and skipping files in use.

### Filters and hidden subtitles

The filters hide rows in the page and refetch nothing. They are the External, Embedded, and
Image-based toggles, the language, and the search. An image-based subtitle is also External or
Embedded, so the toggles read "External 1, Embedded 6, including Image-based 6", with the number
of the window's subtitles each covers. A toggle that covers none is `chip--muted`.

- While a filter hides a subtitle, the filter bar counts the hidden ones and names each filter
  that hides any. A file row's status reads "1 of 7 subtitles".
- A file whose subtitles are all hidden lists the reasons in place of its rows. A file leaves the
  list only when the search finds neither it nor any of its subtitles.
- Show All turns the three kinds on, sets All Languages, and empties the search, for this window
  alone. `subtitles.toggle-kind` and `subtitles.language` are the only writers of the saved
  filters. A refresh of the tree keeps the window's filters, and a new window starts from the
  saved ones.
- A dimmed chip, or its `+N` entry, shows its row and checks nothing. What hides that row is turned
  on for this window, its file row opens, and the row scrolls into view and takes the preview.
- A check mark whose row is hidden is kept, so clearing a search brings it back, and it is left out of
  every action. `selectedRows()` returns the checked rows that show, and the status, the action
  counts, the file checkboxes, and Select All follow it. The status also counts the check marks it
  leaves out. Step 2 takes its keys from `selectedRows()` as it opens, so a later change of the
  filters or a refresh of the tree changes nothing in it.
- A closed file row hides nothing from an action, because its chips show its check marks.

The modal opens on the subtitle files a person chose. The tree names their rows in `data-opened`,
matched by path, and a VobSub `.sub` names its `.idx`. They are checked, what hides them is turned
on for this window, their file rows open, and the first takes the preview and the focus. A file
two videos share is checked under the first. A file no video claims is marked and scrolled to. The
scope a refresh sends carries no opened file, so a refresh checks nothing.

### Step 2's frame

Two switches of step 2 hide rows that its action still covers, and each says so. A kind of the
diff that is off counts the cues it hides, whose changes still apply, and a diff whose changes
are all hidden says it in their place. *Only with changes* counts the unchanged subtitles it
hides. They keep their check marks, and the box over the list covers the ones that show.

Clean, Fix, Edit, Basic Sync, Convert, and Cover draw one frame, `.sm-vl`, around their video. The
size switch ends the title row, in a cell of its own, so it stays in one place at every size.

| Size | Video | Controls | Options |
|---|---|---|---|
| Hidden | None | Over the cues | A 320 px column at the right |
| Small | Fills a 320 px column at the right | Under the video | Under the controls, in the same column |
| Large | 520 px wide, over the cues at the left | Beside the video | A 320 px column at the right |

- A video with more than one audio track has the Audio menu on a row of its own below it, in the
  colors of the panel and the size of the small buttons. The row takes its height from the video's
  place rather than from the cues, so the place, `.sm-vl-slot`, keeps its size, and the black box in it,
  `.sm-step-screen`, holds the player alone. A video with one audio track has no row, and its box
  fills the place.
- The text of a subtitle follows the width of the player, as
  [VIDEO_PREVIEW_PLAYBACK.md](VIDEO_PREVIEW_PLAYBACK.md#the-size-of-the-subtitles-text) says, so a line
  of 42 characters stays on one line in the Small video too.
- The sizes are fixed, and the cues take the room a wider or taller window adds. A panel under
  900 px wide puts a 240 px or 320 px video over the cues, and one under 520 px tall shows Large
  at 360 px.
- Edit has no options, and its controls are its buttons, so the cues and the waveform get the
  height the buttons would take over them. Beside a Large video the waveform takes the height the
  buttons leave. It stays over the cues at Small and Hidden.
- Clean, Fix, Edit, Basic Sync, and Convert share the size stored as `subtitle_manager.video_size`.
  Cover keeps `subtitle_manager.cover_video_size`, because its box is dragged on the picture. An
  empty value is the action's own size: Small for Fix and Convert, Large for Cover, and Hidden
  for Clean and Basic Sync.
- Convert shows its sample cue in the video's place until Play is pressed, so opening it mounts
  no player.
- The list on the left opens folded when it holds one subtitle and none that cannot be
  processed. A fold the user makes holds across the redraws of one step 2.

## Measurements

Measured on 2026-09-28 on a Debian 13 lab guest running the `.deb` in FrankenPHP worker
mode, reading its library over NFS from a ZFS pool, with Plex, Jellyfin, and Emby on a second
guest. The library held 2,127 files: 1,173 episodes in 18 series, one series remuxed to MP4,
and 935 anime films.

| Operation | Time |
|---|---|
| Open step 1 on one video | 6 to 36 ms |
| Open step 1 on a 243-episode title, 612 KB | 23 to 37 ms |
| Preview column of a sidecar, first read then again | 709 ms, then 26 ms |
| Preview column of an embedded track | 8 ms to answer pending |
| Extraction of a 1 GB episode's two text tracks | 12.5 s |
| Extraction of a 20.2 GB Blu-ray film's two text tracks | 131.5 s |
| Clean preview of a 661-cue sidecar | 37 ms |
| Fix preview of a 734-cue sidecar | 137 ms |
| [Fix Embedded Subtitles](../site/content/manual/subtitle-tasks/fix-embedded-subtitles.md) on the 20.2 GB film, one track | 10.24 min: 131 s to demux the track, 8 min 2 s to remux and verify, 1.3 s to install |
| Fix Embedded Subtitles on a 1 GB MP4 episode, one track | 45.9 s |

Read New Subtitles was measured on 2026-12-07 on a Debian 13 lab guest with 2 cores and 4 GB, running
the `.deb` in FrankenPHP worker mode, reading the lab's TV shows and anime films over NFS, 2,130
files, with Bazarr 1.6.2 and Sonarr on a second guest. The episodes carry text tracks, so most rows
wait for their video's tracks to be extracted for the timing comparison, two extractions at a time.

| Case | Time until every row's alerts are known |
|---|---|
| A season of 24 subtitles Bazarr wrote, listed by the folder scan its hook starts | The run started 0.03 seconds after the scan listed them, and the last alert was known 97.5 seconds after the listing |
| 2,418 subtitles one library scan listed at once, from cold, with no facts, comparisons, or extracted tracks kept | 6 minutes 48 seconds |

| Measure | Value |
|---|---|
| Peak memory of the run's worker process, VmHWM, the FrankenPHP runtime included | 161 MB for the season and 181 MB for the 2,418 rows |
| The run's own PHP memory, in `ReadNewSubtitlesMemoryTest` | 21,400 bytes for 2,000 rows and for 30,000 rows |
| The web worker's answer to the New Subtitles list | A median of 10 ms with no run and 11 ms with a run, 21 ms at the 95th percentile |
| A library scan that starts while a run reads | It starts at once and never waits for the run. The run ends 2 seconds later, between two batches, and the next run starts 5 seconds after the scan |

On a copy of a large library's database, with every subtitle in New Subtitles, the page with the Alerts
menu takes 1.65 seconds, of which the menu's counts take 0.37 seconds, and a filtered page takes
1.7 to 2.4 seconds, the most for No Alerts, which matches half the rows.

A filter change was measured on 2026-11-24 on a Windows machine under `php -S`, in a 1400 px
window, on a season of 24 files with 41 subtitles each. Each figure is the median of ten, layout
included.

| Change | Before the filters said what they hide | After |
|---|---|---|
| Image-based toggle | 107 ms | 110 ms |
| Embedded toggle | 100 ms | 87 ms |
| Search | 96 ms | 88 ms |
| A pass that changes no row | 21 ms | 13 ms |

The long lists of Edit Subtitles were measured on 2026-12-20 on a Debian 13 lab guest with 2 cores, against the
version before them, on one subtitle in which every cue changes. Each figure is the longest pause in milliseconds
while the step opens, the median of three runs up to 1,000 cues and one run above, with other programs using 80
percent of the computer the browsers ran on. A step with no answer in 45 seconds had run out of memory on the
server or never finished drawing.

| Step | Cues | Chrome before | Chrome now | Firefox before | Firefox now |
|---|---|---|---|---|---|
| Fix | 30 | 42 | 19 | 46 | 33 |
| Fix | 1,000 | 742 | 25 | 751 | 32 |
| Fix | 10,000 | 7,298 | 115 | 8,160 | 129 |
| Fix | 30,000 | no answer in 45 s | 218 | no answer in 45 s | 178 |
| Clean | 30 | 17 | 10 | 35 | 33 |
| Clean | 1,000 | 278 | 20 | 619 | 26 |
| Clean | 10,000 | 2,991 | 111 | 6,880 | 63 |
| Clean | 30,000 | no answer in 45 s | 288 | no answer in 45 s | 146 |
| Cover Burned-in Subtitles | 30 | 47 | 18 | 72 | 35 |
| Cover Burned-in Subtitles | 1,000 | 937 | 32 | 1,280 | 33 |
| Cover Burned-in Subtitles | 10,000 | no answer in 45 s | 105 | no answer in 45 s | 94 |
| Cover Burned-in Subtitles | 30,000 | no answer in 45 s | 219 | no answer in 45 s | 203 |
| Convert | 30 | 13 | 17 | 32 | 21 |
| Convert | 1,000 | 274 | 28 | 596 | 27 |
| Convert | 10,000 | 2,863 | 78 | 6,543 | 61 |
| Convert | 30,000 | no answer in 45 s | 176 | no answer in 45 s | 131 |
| Basic Sync | 30 | 13 | 11 | 21 | 29 |
| Basic Sync | 1,000 | 273 | 22 | 336 | 28 |
| Basic Sync | 10,000 | 3,526 | 71 | 3,179 | 70 |
| Basic Sync | 30,000 | 8,906 | 174 | 9,263 | 140 |
| Sync to Audio | 30 | 22 | 11 | 26 | 20 |
| Sync to Audio | 1,000 | 361 | 13 | 222 | 16 |
| Sync to Audio | 10,000 | 3,296 | 27 | 2,388 | 50 |
| Sync to Audio | 30,000 | 10,279 | 66 | 7,181 | 90 |
| Label | 30 | 9 | 7 | 4 | 4 |
| Label | 1,000 | 120 | 64 | 50 | 51 |
| Label | 10,000 | 1,263 | 35 | 544 | 28 |
| Label | 30,000 | 6,008 | 63 | 1,657 | 66 |

While a video plays beside the list for 4 seconds, the longest pause is now 15 ms in every step at every length,
where it was up to 2,253 ms in Fix at 10,000 cues and 1,751 ms in Sync to Audio at 30,000. A warm open of a
subtitle of 30 cues in the Edit step took a median of 36 ms in Chrome and 47 ms in Firefox over 50 opens, where it
took 39 and 53 ms before.

## Limits

- The Matroska SDH flag reads from MediaInfo's `ServiceKind: HI`, which MediaInfo reports
  for MKV from 26.05. An older MediaInfo shows SDH from the track title alone.
- An MKV's text tracks that `EmbeddedSubtitleReader` does not read by the index are extracted with
  mkvextract, which opens Matroska alone and keeps the header, styles, notes, identifiers, and
  settings of a WebVTT track, except a `D_WEBVTT/SUBTITLES` track, which mkvextract refuses. ffmpeg
  extracts that one and every other container's tracks.
- An MP4 drops the original flag when ffmpeg copies it, and ffmpeg marks one subtitle track
  default when the copy leaves none. Measured on 2026-10-05 with ffmpeg 2026-07.
- A subtitle that cannot be read is a failure of its file with the system's reason, through
  `SubtitleBytes`, and never an empty subtitle. Windows answers a read of a locked file with an empty
  string, so the read is compared with the size of the open file. Every file call of these tasks
  suppresses its warning, because the worker ends on one.
- A blank placeholder goes into an extracted SRT track that is empty, and never into one that cannot
  be read. A temp file that cannot be deleted is a warning in the log.
- mkvmerge drops a cue with no duration when it writes a Matroska track, so such a cue in a
  preview's After text is absent from the applied track. It is never on screen.
- `Subs/` and `Subtitles/` folders are not listed.
- A development machine that reads a Linux library path as a rooted path on its current
  drive loses `is_file()` from 256 characters. A Windows install stores drive-letter paths,
  which have no such limit.
