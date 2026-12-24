---
covers:
  - src/Tasks/TrackEdit
  - src/Web/Controllers/TrackPresetController.php
  - src/Web/Services/TrackEditor
  - src/Web/Views/partials/track-preset-builder
  - src/MediaProcessing/Pipeline/Services/Mp4TrackDefaults.php
  - src/MediaProcessing/Pipeline/Services/Mp4TrackTitles.php
  - src/MediaInfo/Display/ServiceKind.php
  - web/assets/js/app/track-editor-drafts.js
  - web/assets/js/app/track-editor-presets.js
  - web/assets/js/app/track-preset-builder.js
  - web/assets/js/app/track-preset-templates.js
  - web/assets/js/app/removes-tracks.js
  - web/assets/js/app/track-preset-rank.js
  - web/assets/js/app/track-preset-template.js
  - web/assets/js/app/track-preset-tokens.js
  - task:c89a360c
---

# Track Presets

A track preset is a set of settings per track type plus a list of custom rules. The Edit
Tracks task applies one or more presets to each file in one fixed order, and the result
panel of the Tracks Preset Builder compiles the same recipe with the same compiler the launch
uses. This document is the contract: the stored shape, the order the settings run in, which
setting wins, how tracks are recognized, and what Skip the File does. A reader can predict a
preset's result on a file from it alone.

The code is `App\Tasks\TrackEdit`: `Recipe\V2\TrackRecipeV2Parser` reads the stored shape,
`Compiler\TrackRecipeV2Compiler` evaluates it, and `TrackEditApplier` writes the plan. The
recipe stores the settings themselves rather than a program of rule steps, so the form, the
stored shape, and the compiler name the same things.

## Stored shape

A preset is a `task_presets` row of the `edit-tracks` task. Its `options_json` holds the
recipe under `track_recipe`. The empty recipe is `{"version": 2}`, and a missing setting reads
as Leave as Is.

```json
{
  "version": 2,
  "audio": {
    "keep": {
      "mode": "only",
      "languages": ["tl", "en", "ja"],
      "remove_commentary": true,
      "remove_no_language": false,
      "one_per_language": false,
      "if_none_match": "keep_all"
    },
    "order": {
      "mode": "sort",
      "rules": [
        {"by": "language", "values": ["tl", "en", "original", "ja"]},
        {"by": "channels", "direction": "descending"}
      ]
    },
    "default": {"mode": "position", "position": 1},
    "missing_language": {"mode": "leave"},
    "names": {"mode": "template", "template": "{language_name} {channels}"}
  },
  "text": {
    "keep": {
      "mode": "only",
      "languages": ["tl", "en"],
      "keep_forced": true,
      "remove_sdh": true,
      "remove_no_language": false,
      "one_per_language": false,
      "if_none_match": "remove"
    },
    "order": {"mode": "sort", "rules": [{"by": "forced", "direction": "first"}, {"by": "language", "values": ["tl", "en"]}]},
    "default": {"mode": "position", "position": 1},
    "forced": {"mode": "leave"},
    "sdh": {"mode": "from_title"},
    "missing_language": {"mode": "leave"},
    "names": {"mode": "leave"}
  },
  "video": {
    "default": {"mode": "leave"},
    "missing_language": {"mode": "leave"},
    "names": {"mode": "leave"}
  },
  "custom_rules": [
    {
      "id": "6f3b2a1c-4d5e-4f60-8a7b-9c0d1e2f3a4b",
      "enabled": true,
      "timing": "before",
      "match": {"kind": "group", "combinator": "all", "negated": false, "children": [
        {"kind": "group", "combinator": "all", "negated": false, "children": [
          {"kind": "condition", "field": "stream_kind", "operator": "equals", "value": "audio"},
          {"kind": "condition", "field": "format", "operator": "equals", "value": "TrueHD"},
          {"kind": "condition", "field": "channels", "operator": "greater_or_equal", "value": 8}
        ]}
      ]},
      "edits": {"disposition": "remove", "language": {"operation": "leave"}, "base_title": {"operation": "leave"}, "title_transforms": [], "flags": {}}
    }
  ]
}
```

The type keys are `audio`, `text` for subtitles, and `video`. The builder names them Audio,
Subtitles, and Video. Video has no Tracks to Keep and no Order, because a file with more than
one video track is rare and a custom rule covers it.

| Setting | Builder label | Modes | Types |
|---|---|---|---|
| `keep` | Tracks to Keep | `leave`, `only`, `except`, `none` | Audio and subtitles, `none` for subtitles only |
| `order` | Order | `leave`, `sort` | Audio and subtitles |
| `default` | Default Track | `leave`, `position`, `language`, `original_language`, `none` | `original_language` for audio, video offers `leave` and `position` |
| `missing_language` | Missing Languages | `leave`, `original_language`, `language` | All three |
| `names` | Track Names | `leave`, `language_name`, `template`, `clear` | All three, `language_name` for audio and subtitles |
| `forced` | Forced Flag | `leave`, `from_title`, `clear` | Subtitles |
| `sdh` | SDH Flag | `leave`, `from_title`, `clear` | Subtitles |

| `keep` field | Builder label | Meaning |
|---|---|---|
| `languages` | the language list | ISO 639-1 codes, `enm` for Middle English, and `original` for the title's original language |
| `remove_commentary` | Also Remove All Commentary Tracks | Audio |
| `remove_sdh` | Also Remove All SDH Tracks | Subtitles |
| `remove_no_language` | Also Remove Tracks with No Language | Audio and subtitles |
| `one_per_language` | Also Remove Extra Tracks of One Language | Audio and subtitles |
| `keep_forced` | Keep Forced Tracks in Any Language | Subtitles |
| `if_none_match` | If None Match | `keep_all` or `skip_file`, plus `remove` for subtitles |

Under `template`, `names` may hold `exceptions`, a list of objects with a `role` and a
`template`. The roles are `forced`, `hearing_impaired`, `visual_impaired`, `commentary`, and
`original`, each used once, for audio and subtitles. Video takes no exceptions.

```json
"names": {"mode": "template", "template": "Dialogue {properties}", "exceptions": [
  {"role": "forced", "template": "Signs"},
  {"role": "hearing_impaired", "template": "{language_name} CC"}
]}
```

A sort rule names a criterion in `by`. Audio sorts by `language`, `channels`, `format`,
`bitrate`, `commentary`, and `audio_description`. Subtitles sort by `forced`, `language`,
`format`, `sdh`, and `commentary`. A `language` or `format` rule ranks the names in `values`. A
`channels` or `bitrate` rule has a `direction` of `descending` or `ascending`, and a
`commentary`, `audio_description`, `forced`, or `sdh` rule has `first` or `last`.

The parser refuses an unknown key, a mode the type does not offer, a language that does not
normalize, a template token that does not exist, and a repeated language, format, or sort
criterion, each with the path of the value. It allows 100 languages, 50 format names, 100
custom rules, and 1,024 bytes per template. A version 1 recipe is refused with the parser's
message. The parser's canonical form is what a save stores.

The limits of `PresetLimits` hold for a track preset too. A save, an import, and a settings bundle
take a name of 100 characters and 512 KB, and a name loses the characters that do not show.

### Removes Tracks

`TrackRecipeRemoval::removesTracks()` says whether a recipe can remove a track, from its stored
shape. Tracks to Keep and a custom rule are the only ways.

| Part | Can remove a track |
|---|---|
| Only These Languages | With a language in its list, or with Keep Forced Tracks |
| All Except These | With a language in its list, or with any Also Remove option |
| None | Always |
| A custom rule | When it is enabled, runs before the standard rules, and removes its tracks |

The badge shows wherever a preset or a template is listed: the pickers and chips of Edit Tracks, the
builder, its templates, Run Task, Task Presets, schedules, and triggers. A chip of an unsaved version
shows what that version does. `TrackRecipeRemovalTest` compiles recipes and holds the answer to the
compiler's.

### Export and import

Export in the builder's preset menu shows the preset as the form holds it, unsaved edits
included, and Copy to Clipboard and Download take it. Download names the file
`tracks-preset-<name>.json`, with the name reduced to lowercase ASCII and hyphens. The export
wraps the recipe with its name and its description.

```json
{"version": 1, "preset_type": "tracks", "name": "Anime Dual Audio", "description": "Forced subtitles such as Signs come first.", "config": {"version": 2}}
```

Import reads a pasted or loaded export whose `preset_type` is `tracks`. The parser checks
`config` first, so a refused file never replaces the open preset. The builder then opens it
as a new preset that is not saved, with the file's description, and each custom rule gets a new
ID, as Duplicate Preset gives it. A file without a description opens with none.

### Name and description

The builder's header holds the preset's Name and its Description, which every preset menu shows
under the name, the Edit Tracks preset picker among them. The Name field is as wide as the name it
holds, and never narrower than the Name field of the Column, Filter, and Style Preset Builders, so a
long name shows whole where the header has room. The Preset list beside it is as wide as the other
builders' Preset lists, and the Description field takes a row of its own below them, as wide as the
header. Save posts both, as `preset_name` and
`preset_description`, and the description loses what does not show, as a name does. A save that
posts no `preset_description` keeps the stored description, and Rename Preset keeps it too.
`PresetLimits::DESCRIPTION_LENGTH`, 400 characters, is the most a description holds, which the
field's limit and the column, filter, style, and rename presets share, and a longer one is refused
with the reason. It is above the presets website's 300 characters, because the shipped template
descriptions run to 379 and Customize must open each one, and Share refuses a longer one in its
dialog. Customize
opens a template with the template's description, Duplicate Preset copies the description, and a
reload of Edit Tracks brings the field back as it stood. The settings bundle and Copy JSON in Task
Presets carry the description with the preset. A file or a pasted text past 2 MB, `ImportLimit::MOST_BYTES`, is refused by its size
before it is read or sent, and the import endpoint refuses a larger body by its size before it
reads a field, because reading one decodes the whole body.

## Languages

Every language comparison is between lowercase ISO 639-1 codes. `TrackLanguageNormalizer`
turns a track's tag, a list item, and the title's original language into a code, so `jpn`,
`ja`, `JA`, and `Japanese` are equal. A language with no ISO 639-1 code that `LanguageUtils`
names, `enm` for Middle English, keeps its ISO 639-2 code, so an `enm` track matches `enm` and
never `en`. Some release writers tag English tracks `enm`, so every shipped template that keeps or
orders English lists `enm` beside `en`. `original` stands for the title's original language,
which Sonarr, Radarr, or Plex store as a name such as `Japanese`.

- A track whose tag is blank or `und` has no language. A Tracks to Keep list keeps it, and
  only Also Remove Tracks with No Language removes it. In an Order list it matches the item
  `und`, which the builder names Undetermined, and no other item.
- A tag that names no language, such as `zxx` or `mul`, keeps its tag and is not missing.
- Extra tracks of one language compare the whole tag, script and region included, so Portuguese
  of Brazil and of Portugal both stay, and so do Traditional and Simplified Chinese, and Mandarin
  and Cantonese. `jpn` and `ja` are one tag. Every list reads the language alone.
- A custom rule whose language has a region or a script compares the whole tag, as "Custom rules"
  describes. One without reads the language alone, so it matches every region of it.
- Norwegian is written as Bokmål or Nynorsk, and files are mostly tagged with the form. `no` in a
  list or a rule names `nb` and `nn` as well, and `nb` and `nn` name themselves alone. The title's
  original language matches a track in either direction.
- A title with no original language makes `original` match nothing. Default Track and
  Missing Languages set to Original Language then leave that file's type as it is. So does
  Tracks to Keep whose list holds `original`, its Also Remove options and If None Match
  included, because the tracks it would remove may be the original ones. The result panel,
  Edit Tracks, and the launch say so.
- Every language edit writes the two-letter code into a Matroska file, the three-letter code
  into an MP4 or M4V file, because ffmpeg drops any other language in an MP4, and the code of
  QuickTime's own table into a MOV, such as `ger` for German, because ffmpeg's MOV muxer drops any
  other code, as `QuickTimeLanguages` says.

## Evaluation order

The compiler runs these steps on each file, on a snapshot of its tracks read from MediaInfo.
The settings of every type are evaluated before the next step starts.

| Step | What runs | What it reads |
|---|---|---|
| 1 | Before rules of every preset, in preset order and rule order | Source values |
| 2 | Missing Languages | Tracks with no language that no custom rule gave one |
| 3 | Tracks to Keep | Languages after step 2, flags, and titles |
| 4 | If None Match | Whether step 3 left no track of the type, or commentary alone under Keep All Tracks and Skip the File |
| 5 | One video and one audio track remain | The kept tracks |
| 6 | Order | The kept tracks of each type |
| 7 | Extra tracks of one language and kind | The order after step 6, flags, and titles |
| 8 | Forced Flag, then SDH Flag | The kept subtitles |
| 9 | Default Track | The final order and the forced flags after step 8 |
| 10 | Track Names | The kept tracks, their final language and position, and the flags after step 8 |
| 11 | After rules of every preset, in preset order and rule order | The kept tracks as steps 2 to 10 left them |

Each step reads what an earlier one decided.

- Tracks to Keep runs after Missing Languages, so a list matches the language a track was
  just given.
- The extra tracks of one language and kind are known only once Order has run, so the first
  after Order is the one kept.
- Forced Flag runs before Default Track, because a forced subtitle is never the default.
- Default Track picks from the final order, so Track Number counts the tracks the file
  writes.
- Step 5 runs before Order so a track it keeps is ordered, made default, and named like the
  others.

Only a custom rule can empty the audio or video of a file, or leave its audio with commentary
alone, because audio has no None and If None Match restores what Tracks to Keep removed. Subtitles have no minimum, because If None
Match decides per preset what an empty result means.

After step 11, an MP4, M4V, or MOV file whose kept tracks of one type are all known not to be the
default is skipped, as "Skip the File" describes. An MP4 requires a default track of each
type it keeps, so a plan that clears every default of a type cannot be written there. A MOV is
skipped as well when the presets set a language that QuickTime's own table does not hold, or turn
on a Forced, Hearing Impaired, Visually Impaired, or Commentary flag, none of which a MOV holds, and
an MP4, an M4V, or a MOV is skipped when the presets turn on the Original flag, which none of them
holds, as `MovTrackLimits` says. With Convert Unsupported Videos to MKV on, each such file becomes
an MKV with the edit instead.

The result panel compiles the posted form of one preset on one file with this compiler. The
launch compiles every preset on every file with it. [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) compiles its chosen presets
for its preview with it. The three agree, and `TrackRecipeV2CompilerAgreementTest` holds them
to one result.

## Each setting

| Setting and mode | Result |
|---|---|
| Tracks to Keep, Only These Languages | Keeps the tracks whose language is in the list. A track with no language stays unless Also Remove Tracks with No Language is on. |
| Tracks to Keep, Only These Languages with an empty list | Keeps every track of the type, with a note. The Also Remove options and If None Match do not apply. With Keep Forced Tracks, an empty list of subtitles keeps the forced ones and those with no language. |
| Tracks to Keep, All Except These | Removes the tracks whose language is in the list. A track with no language stays unless Also Remove Tracks with No Language is on. |
| Tracks to Keep, Original Language in the list | Leaves the type as it is when the title has no original language on record. A custom rule still removes its tracks, and the other settings still apply. |
| Tracks to Keep, None | Removes every subtitle. It reads no other field, so Keep Forced Tracks and the Also Remove options do not apply, and neither does If None Match. A save stores the mode alone. |
| Keep Forced Tracks in Any Language | Keeps a forced subtitle the list would remove, under Only These Languages and All Except These. |
| Also remove options | Remove matching tracks even when the list keeps them, forced tracks included. |
| If None Match | Applies when Tracks to Keep removed a track of the type and left none. Keep All Tracks and Skip the File apply too when it left commentary alone, because they bring back or protect the better tracks. A commentary track that a custom rule keeps is no match for them either. |
| If None Match, Keep All Tracks | Keeps every track the setting removed, and the other settings still apply. |
| If None Match, Skip the File | Leaves the file out of the run. See "Skip the File". |
| If None Match, Remove Them | Removes every subtitle of the file. A commentary that Tracks to Keep keeps is a match here, so it stays. |
| Order | Sorts the kept tracks by the first rule. A rule decides only between tracks every rule above it ties on. Tracks still tied keep their source order. |
| Order, ranked list | A track that matches no item sorts after every listed one. A language list may rank `und`, Undetermined, which places the tracks with no language. |
| Order, channels, or bitrate | A track with no value sorts last in either direction. |
| Order, commentary, audio description, forced, or SDH | Places the tracks with the role before or after the rest. The roles are those of "Recognizing tracks". Default Track on Track Number 1 takes the first track after Order, so a rule with `last` keeps a role from the default wherever the file has another track. |
| Also Remove Extra Tracks of One Language | Keeps the first track of each language and kind after Order. The kinds of audio are main, commentary, and audio description. The kinds of subtitles are full, forced, SDH, and commentary. A forced subtitle titled only as signs and one titled only as songs are kinds of their own. A track of two kinds, such as forced and SDH, is one too. Tracks with no language never group, and a type is never emptied. A subtitle MediaInfo counts no line in is not the one kept while another of its language and kind has lines. |
| Default Track, any mode | A forced subtitle never becomes the default, so a subtitle is never both forced and the default. A forced subtitle that was the default loses the flag. Forced audio and video can be the default, because the rule covers subtitles alone. |
| Default Track, Track Number | `position` counts the kept tracks of the type from 1 after Order, from 1 to 99. The track at that number becomes the default and every other kept track of the type loses the flag. A forced subtitle passes the default to the next one that is not forced, so number 1 is the first subtitle that is not forced. A file with fewer tracks, or with only forced subtitles from that number on, has no default track of the type, and the result panel says so. |
| Default Track, A Language, or Original Language | The first kept track in that language becomes the default, and a forced subtitle is passed over. With no such track no track of the type is the default, and the result panel says so. |
| Default Track, None | No track of the type is the default. |
| Default Track, Leave as Is | Flags stay as they are. When Tracks to Keep removes the default track, the type has no default. |
| Forced Flag, Leave as Is | Flags stay as they are. Order, Default Track, and Track Names still treat a subtitle whose title marks it forced as forced, so a subtitle renamed `Signs` can keep no forced flag. The builder warns when Track Names takes such a title away. |
| Forced Flag, From Title | Sets the forced flag on each subtitle whose title marks it forced. A flag already set stays. |
| Forced Flag, Clear | Removes the forced flag from every kept subtitle. The builder warns beside Keep Forced Tracks or an Order by forced, because a second run does not find those subtitles by their flag. |
| SDH Flag, Leave as Is | Flags stay as they are. Tracks to Keep, Order, and Track Names still treat a subtitle whose title marks it SDH as SDH. |
| SDH Flag, From Title | Sets the hearing impaired flag on each subtitle whose title has an SDH word. A flag already set stays. |
| SDH Flag, Clear | Removes the hearing impaired flag from every kept subtitle. |
| Missing Languages | Gives every track with no language the chosen language. |
| Track Names, Language Name | Writes the language's name, such as `English`. A track with no language is named `Undefined`. |
| Track Names, Template | Writes the template with its tokens filled in. `{channels}` writes `2.0`, `5.1`, or `7.1`. |
| Track Names, exceptions | A track takes the template of the first exception whose role it has, in list order, and every other track takes the setting's template. Forced, SDH, and commentary are the roles of "Recognizing tracks", read after Forced Flag and SDH Flag. Audio description and original read the flag alone. |
| Track Names, Clear | Removes every title of the type. |
| Track Names, every mode but Leave as Is | Sets the commentary flag, the hearing impaired flag of a subtitle, or the visual impaired flag of audio on a track that had the role by its title alone and loses that title. A flag a custom rule or SDH Flag decided stays, and the forced flag is never set here, because it changes what a player shows. Nor is a flag that an enabled rule removes tracks by, because the next run would remove the track for it. |

The template tokens are those of `TitleFormat\TrackTitleTokens`: `{language_name}`,
`{language_code}`, `{language_code_upper}`, `{properties}`, `{codec}`, and `{position}` for
every type, `{codec_full}`, `{channels}`, `{channel_mode}`, `{channel_layout}`, `{bitrate}`,
and `{sample_rate}` for audio, `{bit_depth}` for audio and video, and `{resolution}` and
`{hdr}` for video. `{source_title}` is the track's title before the preset. The last run may have
written that title, so the builder warns about a template that adds to it.
`{language_name}` reads `LanguageUtils::trackTitleNameMap()`, so `mul` gives "Multiple
languages", `zxx` "No linguistic content", `und` nothing, and a regional tag its name with its
region, as the Edit Tracks language picker names it, such as "Portuguese (Brazil)" for pt-BR.
The name is looked up by the track's whole tag first, which a file keeps apart from its language,
and by the language alone when the map has no name for the tag, so Track Names on Language Name
writes the same name. Only Track Names on Language Name writes `Undefined`.

## Precedence

The first rule or setting to set a property of a track wins it, until the After rules run.

- Before rules run first, so a Before rule wins over every setting. Between two rules, the
  rule above wins, and every rule of an earlier preset is above every rule of a later one.
- After rules run last and overwrite what the settings and the Before rules set. Between two
  After rules, the rule above wins.
- A custom rule that keeps or removes a track takes it out of Tracks to Keep, If None Match
  and the extra tracks of one language. A track a custom rule keeps still counts as the
  first of its language and kind.
- With several presets, for each setting of each type the first preset whose setting is not
  Leave as Is wins that setting whole. Half of one Order is never merged with half of
  another, because a merged sort has no result a reader can predict.

The properties are the keep or remove decision, the language, the base title, and each flag
on its own. Title transforms are not a property. Every matching rule adds its transforms, in
rule order, and they rewrite the title after the base title that a rule or Track Names set,
so a rule that appends `(Commentary)` and Track Names on Language Name write
`English (Commentary)`.

## Custom rules

A custom rule is IF a condition tree THEN a list of edits. Its `timing` is `before`, the
default, or `after`, which the builder shows as Before Standard Rules and After Standard
Rules. The rule above wins, so the builder reorders rules with the drag handle and with Alt
and an arrow key, as it reorders sort rules.

| Timing | Runs | Reads | May change |
|---|---|---|---|
| `before` | Step 1, before every setting | Source values | Every property |
| `after` | Step 11, after Track Names, on the kept tracks | The language, title, and flags the earlier steps left, and source values for every other field | Titles, title transforms, and every flag but default and forced |

An After rule may not keep or remove a track, set its language, or set the default or forced
flag, because Tracks to Keep, Default Track, and Track Names have already used them. The parser
refuses such a rule with the path of the edit, and the builder warns on the rule and leaves
those actions out of its list. Every After rule reads the same state, so one After rule never
matches on another's edit.

| Condition field | Type | Builder label |
|---|---|---|
| `language` | text, with `equals_field` against the original language | Language |
| `title` | text | Title |
| `format` | text | Format |
| `channels` | whole number | Channels |
| `default`, `forced`, `commentary` | flag | Default Flag, Forced Flag, Commentary Flag |
| `file_original_language` | text | File, Original Language |

A source of Audio, Subtitles, or Video wraps the condition in a group with
`stream_kind equals <type>`. AND binds before OR. A `format` condition matches when the
MediaInfo format, the commercial name, or the codec a title shows matches, so `TrueHD`, `MLP
FBA`, and `Dolby TrueHD` all name a TrueHD track. The parser accepts the other fields of
`TrackConditionEvaluator` too, and the builder shows a rule that uses one as a card it keeps
whole.

A rule that reads `stream_order` or `stream_kind_order`, which only an imported recipe sets, picks
a track by its position in the file. A schedule and a trigger allow such a rule. One that removes
every subtitle track after the fourth settles after one run, because the next run finds no fifth
track. One that removes the second subtitle track would remove another track at every run,
because the tracks after a removed track move up one position, and "A preset that never settles"
below stops it after its first run.

A rule that removes or keeps a track by another value runs on a schedule and a trigger too when
the recipe gives that value to a track by the track's position, although each run then gives it
to the track that has moved into the position, and the next run would remove or keep that track.
The values are the Default, Forced, SDH, Audio Description, Commentary, and Original flags, the
title, and the language. A value moves by position when a custom rule that sets it matches by
`stream_order` or `stream_kind_order`, when Default Track picks the track by its number, its
language, or the original language, each of which takes the first of the tracks that are left,
and when a rule or setting derives it from a value that moves, such as Forced Flag from a title
that moves. "A preset that never settles" below stops such a preset after its first run, because
the second compile finds the track the next run would take. `TrackEditRepeatGuardTest` holds it
to the compiler: it runs each of many presets five times over files of several shapes, once as a
person runs them and once as a schedule does, and no file changes at every scheduled run, while
more than forty of the presets change a file at every run a person starts.

The edits are keep or remove, set the language, a base title of a literal, the language name,
or a template, title transforms that add or replace text, and the flags. A replacement is
inserted as typed, so a space stays, and a token in it is text. A pattern that cannot run on a
title changes nothing, and a condition on one leaves the track as it is and warns.

`is the original` matches no track of a title with no original language on record. `is not the
original`, and a File, Original Language that is `≠` a language, would match every one of them, so
they leave the tracks as they are and warn, as a test of an unknown flag does. A rule that keeps its
tracks matches them, because leaving them to the settings could remove them.

A Language that has a region or a script, such as `pt-BR` or `zh-Hant`, compares the whole tag. The
builder offers languages alone, so such a rule comes from an import. A track's tag can say less than
the rule or more without contradicting it, as `pt` and `zh-Hant-TW` do. A rule about every other
language, `≠`, not one of, or a negated group, then leaves the track as it is and warns, as a test of an
unknown flag does. No removal takes a track for another region because its tag names none.

| Edit of the rule | `= pt-BR`, track `pt` | `≠ pt-BR`, track `pt` | `≠ pt-BR`, track `pt-PT` |
|---|---|---|---|
| Remove | Stays. Before, it was removed. | Stays, with the warning | Removed. Before, it stayed. |
| Keep | The settings decide. Before, the rule kept it. | The settings decide, with the warning | The rule keeps it. Before, the settings decided. |
| Set the default, another flag, the language, or the title | No edit. Before, it was edited. | No edit, with the warning | Edited. Before, it was not. |
| Order | Order has no custom rule, and its list reads the language alone. | The same | The same |

A File, Original Language with a region compares the language alone, because a title's original
language is stored without one. `contains` and a pattern read the language code alone.

`contains` and `does not contain` need a value, because every title contains nothing. A rule with
no condition applies to every track.

## Recognizing tracks

`TrackRoleDetector` holds these rules. The compiler, the result panel, and the builder's tips
all read it. Matching ignores case, and a word matches when no letter touches it.

| Role | A track has it when |
|---|---|
| Commentary | It carries the commentary flag, or its title contains `commentary` anywhere. The flag alone finds few: in a library measured on 2026-10-02, 20 audio tracks carried it and 3,762 named commentary in the title. |
| SDH | It carries the hearing impaired flag, or its title has the word `SDH`, `CC`, or `HoH`. |
| Forced | It carries the forced flag, or its title has the word `Forced`, or the word `Signs` or `Sign` without a word of a full track. A subtitle's title also marks it with `Songs`, `Song`, or `S&S`, without a word of a full track, `With`, `Without`, `No`, or `W`, and without `commentary`. |
| Audio description | It carries the visual impaired flag, or its title has `Audio Description`, `Descriptive Audio`, `Described Audio`, or `AD`. Order, the extra tracks of one language, and Track Names read the title. |

The words of a full track are `Full`, `Dialogue`, `Dialogues`, `Dialog`, and `Dialogs`. So
`Signs & Songs` and `Songs [Group]` are forced, and `Dialogue & Songs`, `Full [with songs]`,
and `With Song Lyrics` are full. `Lyrics` and `Karaoke` mark no track.

[Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md)' selector reads the same Commentary and SDH rules, so its SDH chip and Other menu
find what a preset finds.

### Flag sources

The hearing impaired, visually impaired, commentary, and original flags come from the
`ServiceKind` abbreviations `HI`, `VI`, `C`, and `O` of the stored MediaInfo record. A flag is
off only when the record's MediaInfo reports these flags, as
`ServiceKind::reportsTrackFlags()` decides, and unknown otherwise.

| Record | A missing abbreviation reads as |
|---|---|
| MP4, M4V, or MOV, any MediaInfo version | Off |
| Matroska, MediaInfo 26.05 or later | Off |
| Matroska, MediaInfo before 26.05 | Unknown |
| Written by ffprobe, or with no version | Unknown |

A Matroska file scanned with an older MediaInfo shows its real flags after a MediaInfo
refresh with 26.05 or later. A custom rule that tests an unknown flag leaves the track as it
is and warns. The title rules above still find SDH and commentary tracks.

## Skip the File

The compiler skips a file in two cases, and returns its tracks unchanged with the reason and a
note whose code names the case, `file_skipped` or `mp4_without_default`, with the type of track.

| Case | Reason shown before a run | Reason on the run's row |
|---|---|---|
| Tracks to Keep of a type with If None Match on Skip the File left no track of that type, or commentary alone | "No audio track matches Tracks to Keep, so the file is skipped." With commentary left, "No audio track but commentary matches Tracks to Keep, so the file is skipped." | "No audio track other than a commentary track matches Tracks to Keep, and the preset skips such a file, because its If None Match setting is Skip the File" |
| An MP4 or M4V file's kept tracks of one type would all lose the default flag | "An MP4 cannot hold this edit, because it needs a Default subtitle track. Turn on Convert Unsupported Videos to MKV to edit it." | The same, without the closing period |
| A MOV file's edit sets a language or turns on a flag a MOV cannot hold | "A MOV file cannot hold this edit, because it cannot hold the language Zulu. Turn on Convert Unsupported Videos to MKV to edit it." | The same, without the closing period |
| An MP4, M4V, or MOV file's edit turns on the Original flag, which none of them holds | "An MP4 file cannot hold this edit, because it cannot hold the Original flag. Turn on Convert Unsupported Videos to MKV to edit it.", with "An M4V file" or "A MOV file" for those | The same, without the closing period |

A skip shows before a run rather than in a log after it, so a preset that leaves files out
says so where the user chooses it.

| Where | What happens |
|---|---|
| Result panel | Shows the reason and the file's tracks unchanged. |
| Launch from the task picker, the API, a webhook, or a schedule | The file stays in the plan with the case and the type of track under `preset_skip`, so the run lists it as skipped with the reason on its row in the task monitor. The launch result names the skipped files too. A launch a person starts that skips every file is refused with the reason, while a schedule's, a trigger's, or an API call's runs and lists each file as skipped, because nobody waits for its answer and Sonarr or Radarr reads a refused call as a failed one. |
| [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) | The reason shows above the file. The launch leaves the file out of its plan unless a track of it was changed by hand. A launch that would skip every file stops. An MP4 that needs a Default track is no skip there, because Apply asks to convert it. |

Nothing is written to a skipped file: Edit Tracks checks it against its plan, as it does every
file, and skips it with the reason before the applier sees it.

A launch also counts the files Tracks to Keep leaves as they are because their titles have no
original language on record, and lists them. Those files stay in the plan for the other
settings.

## A preset that never settles

A preset settles after one run when its second run finds nothing to change. Some presets never do: Default
Track set to None beside a rule that marks each audio track without the Default mark as the
default moves the mark between two tracks at every run, a regular expression title change that
matches its own result, such as `$` replaced by `x`, adds a letter at every run, and a rule that
removes the second subtitle track removes another one at every run. A schedule and a trigger run
the same presets over the same files again, so each such run would change the file again, and a
remux would put another copy in the trash. No reading of a preset's shape tells every such
preset from one that settles, so the launch looks at what the plan does instead.

`TrackEditLaunchPlanner::compile()` takes `repeats` for a launch that
`TaskExecutionContext::runsAgainOverTheSameFiles()` says runs again over the same files: a
schedule's, from Run Now too, a trigger's, an API call's, and one Tabularr starts itself. It asks
`TrackEditRepeatGuard::look()` of each file whose plan changes it, which predicts the
file as the plan leaves it with
`TrackEditSecondRun::fileAfter()`, compiles the presets again on that file, and asks
`TrackEditSecondRun::changesFile()` whether the second plan still changes it. One run ahead is the
whole look, so a preset that stops changing a file only after several runs is checked as one that
never settles: a rule that removes the second subtitle track takes another track at each run until
one subtitle track is left, so it changes the file once, and once more only at a run whose next plan
finds nothing to change. When the second plan still changes the file, the launch looks up the key of the file's tracks, `TrackEditSecondRun::stateKey()`,
among the keys earlier runs of the same presets left, in `runtime.task_track_edit_left_states`:

| The file's tracks | What the launch does |
|---|---|
| A key the presets left before | Keeps the file in the plan with the preset names under `unsettled_presets`, and Edit Tracks skips it with "The tracks are as one run of the preset "Name" leaves them, and every further run would change them again, because the edits of the preset undo or repeat one another. Change the preset so that a second run leaves the file as it is" |
| Any other key | Remembers the key of the file as the plan leaves it, as the next run reads it, and the run changes the file once |

So a file is changed once by a preset that never settles, and each later run skips it with the
reason on its row. A file with other tracks, such as the new file an upgrade brings, is changed
once too. The presets are keyed by their recipes in order, so a renamed preset keeps its rows and
an edited one starts again. A run a person starts in Tabularr or at the CLI is not checked,
because the person chose that run.

The key holds each track's type, language, title, flags, format, and channels in their order, and
the title's original language, which are the values a plan writes or keeps, and not the UID or the
bit rate, which a remux can change. The prediction keeps every value the plan does not write, so
the key of the predicted file is the key of the file MediaInfo reads after the run. A flag
MediaInfo does not report reads after the run as it read before, whatever the plan writes: the
SDH, Audio Description, Commentary, and Original flags of a Matroska file read before MediaInfo
26.05 read as unknown, and the Enabled flag of every track reads as on. So the remembered key,
`TrackEditSecondRun::stateKeyAsRead()`, keeps each such flag as the source file was read, and the
next run finds it. The second compile still runs on the file with the plan's value of the flag,
so a plan that writes such a flag and otherwise settles is not caught here, because the second
plan finds the flag set. A file read before a MediaInfo upgrade that reports the flag is read
again after the run with the new MediaInfo, so its key is found only from the run after that,
which costs one more change of the file.

Every preset-only launch plans a file from its MediaInfo as the index holds it, and
`MediaInfoService::bringStoredUpToDate()` reads the file again first when its size or modification
time differs from the stored row, as a task's own read does. So the new file another app put in
place just before it called a trigger, as Sonarr does at an upgrade, is planned from its own
tracks. A named file in a library that no scan has found yet, such as the one Sonarr imports at a
new path when the quality in the file's name changes, is added to the index first through
`LiveFileRegistrar::register()`, as a run's own file scan adds it, and its MediaInfo is then read
because the new row has none. A refresh that fails, such as one of a file another program holds without sharing reads,
leaves the stored row, and a file replaced after the launch read it, or one whose refresh failed,
is checked against its plan before any skip, as before every edit, so a file whose tracks differ
fails with the reason any file that no longer matches its plan gets, rather than being skipped. A
new MKV file carries new track UIDs, so the check tells it from the old file even when its tracks
look the same. An MP4 file carries none, so a new MP4 file whose tracks are the same as the old
one's in every value the plan reads is skipped.

A row costs nothing to lose, because a lost row costs one more change of a file, after which the
row is there again, so the table is in runtime.db. Rows are written only for presets that never
settle. A row belongs to a way of leaving tracks, not to a file, so a removed file or an edited
preset leaves its rows behind. `wasLeft()` sets a row's `left_at` to the time of each run that
finds it, and Prune History and Logs deletes the rows no run has found for `tasks.prune.age_days`,
the age after which it deletes a run's data.

## Writing the file

The worker executes the plan the launch stored and never reads a recipe. `TrackEditApplier`
chooses the writer from the container and the plan.

| Container | Plan | Writer |
|---|---|---|
| MKV | Same tracks in the same order, other properties changed | mkvpropedit in place |
| MKV | A track removed or the order changed | mkvmerge remux |
| MP4, M4V, MOV | Anything changed | ffmpeg remux |

mkvpropedit names a track by its UID, as `track:=<uid>`, and a track with no UID, which an old
or unusual muxer can write, by its position in the file, as `track:N`. One mkvpropedit command
tells its tracks apart by their UIDs and applies the edits of two tracks without one to the same
track, so while an edited track has no UID, each track's edits run in a command of their own.
mkvpropedit gives every track of the file a UID when it edits one, and the position stays.

The plan names a flag only where a setting or rule set it. mkvpropedit and mkvmerge write
each named flag. ffmpeg writes each named disposition relative to the source, as
`-disposition:1 +default-forced`, so a flag the plan leaves keeps its value in an MP4
whatever it is. MediaInfo lists no track for an MP4's cover art, so no plan names it, and the
writer maps it after the tracks.

ffmpeg 7 reads no track title from an MP4, M4V, or MOV file, so a stream copy would clear every
one. `Mp4TrackTitles` reads them with MediaInfo and writes each again, with an empty handler name,
which MediaInfo would join to the title. Every task that copies streams with ffmpeg goes through it.

An M4V is always written by ffmpeg's MP4 muxer, which `ToolOutputFormats` names, because the one
ffmpeg chooses for the name refuses H.265. A Dolby Vision MOV is written by the MP4 muxer too, because
the MOV muxer writes no Dolby Vision record. `Mp4DolbyVision` leaves a MOV with a track the MP4 muxer
would lose or change, such as PCM sound, to the MOV muxer, and `MovCopyFinisher` then writes the
source's record, and the tag `dvh1` where the source has it, into the working file. Where that fails,
the copy stays as ffmpeg wrote it, and the file's row says that the record was lost.

A MOV copied into a MOV keeps the tags of its phone or camera, whose names start with `com.`, such as
`com.apple.quicktime.model`, because `Mp4DolbyVision` adds `-movflags use_metadata_tags` for a source
that has them. With that option ffmpeg writes the title, the artist, and the movie's other texts as
tags of its own, where MediaInfo and QuickTime do not look for them, so `MovCopyFinisher` writes them
again as QuickTime texts. It also gives a track ffmpeg knows no codec for, such as a phone's sensors,
the source's description of its samples, which ffmpeg leaves out. MediaInfo lists such a track, and a
timecode, as no video, audio, or text, so no plan names it, and the writer maps a MOV's after the rest.

A timecode track says where an editing program places the picture. ffmpeg's MOV muxer copies its number and leaves
out the flag that says that numbers are dropped, as at 29.97 frames a second, so `MovCopyFinisher` gives the track the
source's own description, the name of the reel in it too. The MP4 muxer refuses to copy the track, and makes one from a
tag of the video, so `Mp4Timecode` leaves the track out of every copy into an MP4 or M4V and gives the video that tag. It
writes no name of a reel. An MKV has no such track.

A copy that needs any of this is written over once more by Tabularr when its index stands at the start
of the file, because the picture and the sound move by as much as the index grows.

A flag, title, or language the file already has is no change, and a plan of none writes
nothing. MediaInfo reports no forced flag in an MP4, so an edit of one is written on every run,
and so is a default flag an MP4's MediaInfo leaves out.

MediaInfo reports no enabled flag in any file, and before 26.05 none of the hearing impaired,
visually impaired, commentary, and original flags of a Matroska track, so the record leaves them
unknown. An edit of a Matroska file in place that writes one of them reads the file's own
properties first, through `TrackPropertyRecorder::read()`, which asks mkvmerge, and writes only
the flags that differ, in a dry run too. So a schedule or a trigger changes such a file once and
then reports "The tracks already match the edit". A file mkvmerge cannot read is not edited. The
compiler still reads the record alone, so a custom rule that tests an unknown flag matches
nothing, as "Flag sources" says.

The applier checks the plan against the file again before it writes, because the file may
have changed since the launch.

- A video whose container cannot hold its edit is converted with the edit while `convert_to_mkv` is
  on, as "Converting a video with its edit" says, and is skipped with a reason that names the option
  while it is off. A file that is no video is skipped with "Convert to MKV first."
- A truncated source, a stream the file no longer has, a changed kind, or a changed UID
  fails the file.
- A plan lists every track of the file it was made from. A file with more or fewer tracks fails,
  since a track the plan does not know would be dropped. An MP4 track has no UID, so one whose
  codec, channel count, language, or title is another fails too, unless it is what the plan itself
  sets there. A codec or a channel count one side does not know is not compared.
- A plan that lists no source tracks is refused by `TrackEditPlan::fromArray()`, at the launch, the
  retry, and the run. One queued by an earlier version can be such a plan, and nothing tells a track
  its file gained from one it removes.
- A file keeps at least one video and one audio track, and a plan that would leave fewer
  fails with the [Extract Audio](../site/content/manual/audio-tasks/extract-audio.md) or [Extract Video](../site/content/manual/convert-tasks/extract-video.md) task to run instead.
- The MP4 default check of "Skip the File" runs again on the stored plan.
- A plan that changes nothing completes without writing.

## Converting a video with its edit

`convert_to_mkv`, Convert Unsupported Videos to MKV, is an option of Edit Tracks and off by default.
`TrackEditConversion` owns its key, its name, and which files it takes: the videos
`VideoContainers` says Tabularr converts, and an MP4 or M4V whose edit would leave a type of track
with no default. Audio, subtitle files, and any path under a `BDMV` or `VIDEO_TS` folder are never
taken, and neither is a WMV, an ASF, a WMX, or a DV file, because mkvmerge reads no track of one.
`VideoContainers::NOT_CONVERTIBLE` lists those, and such a video is refused with a reason that says
so rather than one that names the option.

- `TrackEditConverter` runs one mkvmerge command that converts and edits, through `MkvConversion`,
  the service Convert to MKV uses. So the same rules hold: nothing is encoded, the duration
  and the frames of an MP4, M4V, or MOV are checked, a track mkvmerge left out holds the output in Staged Files, and on any failure the
  original is where it was.
- The edit is judged against the MKV the file would become, `TrackFileSnapshot::asMkv()`, because a
  flag an AVI cannot state gets a value there. A video the edit leaves as that MKV would be is not
  converted.
- While the option is on, `EditTracks::prepareDiscovery()` adds the containers it converts to the
  run's extensions, unless a person changed them. A saved list that holds the default counts as
  unchanged.
- The plan marks each entry it converts with `converts`, so the launch and the run count them, and
  the run leaves out those whose last output waits in Staged Files, its own or another task's.
- Schedules and triggers hold no options, so a preset carries the option beside its recipe, as
  `convert_to_mkv` in its stored options. One converting preset turns it on for the run, unless the
  launch posts the option itself. Export and Copy JSON hold the recipe alone and leave it out.
- The Tracks Preset Builder shows it under Advanced, below the settings of whichever track type is
  open, because it is for the whole preset.
- The Run Task dialog always posts the option, so its switch follows the chosen presets however the
  dialog opens. `syncPresetConversion()` keeps apart what a preset turned on from what a person did:
  leaving the preset out turns off only the first, and only the second is remembered for the next
  run. Edit Options opens with the value its dry run had.
- The Edit Tracks dialog always posts the option. Its question before a conversion is
  `askToConvert()` in `app/convert-to-mkv.js`, which Edit Subtitles asks too, so both say the same.

## The builder

The Tracks Preset Builder is server rendered and driven by HTMX. It opens from [Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md)
and in place of the preset dialog wherever an Edit Tracks preset is created or edited, and
`TrackPresetController` serves it under
`/partials/ctx-dialog/edit-tracks/preset-builder`.

- It is a dialog of its own. Opened from Edit Tracks, it takes that dialog's place. Edit Tracks
  stays in the page unseen and inert, so its edits, its selection, and its scroll position stay.
  Back, the close button, Escape, and Save & Close return to it, and unsaved changes of the
  builder stay until they are saved or dropped. Opened anywhere else, leaving asks about them.
  Opened from Edit Presets in Run Task, which stays open under it, its footer carries Back,
  which closes it as Close does and puts the cursor on Edit Presets again.
- A reload of the tab brings both back. `app/track-editor-reload` keeps the open dialog in
  session storage as the page leaves, and opens it again on the same files. The builder's posted
  form comes back through `preset-builder/reopen`, which validates nothing, so an unfinished
  setting returns unfinished. A file whose tracks changed meanwhile loses its edits, and a toast
  says so. Another way to the page opens nothing, and Cancel and Apply leave nothing to open.
- Below the Narrow boundary the result has no column, and Result at the end of the track types
  shows it in place of the settings.
- The form's field names mirror the recipe, as `audio[keep][mode]`, and
  `TrackPresetFormMapper` turns a posted form into a recipe and a recipe into the form. The
  parser validates the result, so the form and the stored shape cannot drift apart.
- A change posts the form. The response carries the result panel, the menu badges, which
  count the settings not on Leave as Is, the warnings of `TrackPresetWarnings`, and the section a structural edit such as a new sort
  rule changed.
- A recipe the parser refuses gives a reason in the builder's words: the control and what to do,
  as "Track Names under Subtitles has no template. Type one, or choose another mode." The path,
  as `text.names.template`, stays in the cause, which the log shows. `TrackRecipeRefusal` names the
  control, and `TrackRecipeRefusalTest` fails on a reason that holds a key.
- Every setting starts on Leave as Is, so a new preset is valid and saves blank.
- The result panel compiles the posted form of the preset being edited, unsaved, on the
  files of Edit Tracks or on a sample file picked from the library. It shows that preset
  alone on the file's source tracks, and Edit Tracks shows the chain of presets. Opened from
  Edit Tracks, the builder is posted the files the dialog lists and its hand edits, because the hand
  edits of a few hundred files outgrow an address, and its form carries the hand edits as
  `_hand_edits`, which `TrackHandEdits` reads. `TrackPresetResultPresenter` lays them over the
  compiled tracks as `applyManualOverrides()` lays them over the preview: a track kept or
  removed by hand, and a language, a title, or a flag set by hand, each named in the track's
  tip. A language cleared by hand is sent as the track's own, which is what Apply keeps, and a
  file the preset skips is shown as Apply writes it once it holds a hand edit. A track kept
  by hand that the preset removes follows the kept tracks of its type. When the file's tracks
  were dragged into another order, each track carries its place in that order, and the kept
  tracks of each type follow it: a track the drag puts somewhere else than the preset does
  names the hand edit in its tip, and one it keeps where the preset's Order moves it says so.
- The picked sample file is remembered in the internal setting
  `track_preset_builder.sample_file`.
- Apply to These Tracks runs the unsaved preset on the tracks open in Edit Tracks and saves
  nothing. "Presets in Edit Tracks" says what stays applied.
- A Removes Tracks badge beside the preset's menu follows the form.
- Templates shows the shipped recipes. [Track templates](PRESET_TEMPLATES.md#track-templates) describes it.
- Save keeps the builder open, and Save & Close closes it once the save goes through, or goes
  back to the tracks inside Edit Tracks. Both wait for an edit while the builder shows a saved
  preset, and Ctrl+S and Ctrl+Enter run them, as docs/KEYBOARD_SHORTCUTS.md "Builder keys" says.
- The browser's scripts cover only what a partial cannot: the language token input, drag to
  rank, and inserting a title token.

## Presets in Edit Tracks

Edit Tracks applies its chosen presets in the order of their chips. A chip is a saved preset, or
the recipe Apply to These Tracks ran, which `app/track-editor-drafts` holds in the browser.

| Applied | Shown as | Until |
|---|---|---|
| A saved preset | Its name | Its chip is removed |
| A saved preset with unsaved changes | Its name with a Modified badge, on the chip, in the picker of Edit Tracks, and in the picker of the builder | It is saved, applied again as it is saved, or its chip is removed |
| A preset that was never saved | A chip named Unsaved Preset | Its chip is removed, or it is saved and the chip takes its name |

Choosing, removing, or reordering another preset compiles the unsaved version with the rest. The
builder opens an applied unsaved preset on that version, as an edit that is not saved. A save runs a preset that is applied again, so the tracks never show an older version than the
one stored. A rename changes the name alone, and a deleted preset leaves the picker, the chips,
and the tracks.

A hand edit lies over what the presets do, and over a file they skip. Undo takes back one
change at a time, and each step holds the presets, their unsaved versions, and the hand edits
apart, so an Undo never turns a preset's edit into a hand edit. A row moved by hand fixes the
order of its own file alone.

Apply Edits asks before edits that remove a track. The question counts the removed tracks of the
files the launch writes, per type, and says that the old files stay in the trash until they are
deleted from it. Every press of Apply Edits comes to it, for one file, several, a hand edit, and an
unsaved preset alike. Edits that remove none ask nothing. A removed row carries a Removed badge, and
the footer counts them.

A launch with no dialog asks nobody. Run Task, a schedule, and a trigger say under their presets that
one of them can remove tracks, and the launch result, its `removed_tracks`, and the log count what the
compiled plan leaves out.

The launch posts the rows' plan with the chips. The run's preset snapshots record them in
order, an unsaved one as `Anime Dual Audio (Modified)` or `Unsaved Preset` with the recipe it
was applied with. `TrackPresetChain` reads the chips for the preview and the launch.

## Track issues

[Edit Tracks](../site/content/manual/edit-tasks/edit-tracks.md) and the Tracks Preset Builder use the issue catalog in
`src/Tasks/TrackEdit/Issues`. Errors are red and prevent Apply Edits. Advisory warnings are
amber and permit it. Removing the last video or audio track is an error.
[Extract Audio](../site/content/manual/audio-tasks/extract-audio.md) and [Extract Video](../site/content/manual/convert-tasks/extract-video.md) produce a separate file for those results.

Preset outcomes retain their preset names as provenance. Metadata and cached subtitle
findings describe the effective output, including manual edits after preset compilation.
Undo, reset, language edits, and flag edits invalidate earlier output findings.
The server validates file paths, source stream orders, kinds, and available UIDs before diagnosis.

Equivalent defaults share a known normalized language and their combined selection roles.
Regional and script subtags remain distinct. Regular audio also shares known channel
count and a compatible channel layout. Codec differences alone do not distinguish defaults.
Unknown channels do not establish equivalent audio. Video defaults form one group.
The compiler and issue evaluator use `TrackSelectionGroups` for this policy.

A finding names tracks the way the rows do, by type letter and place among the kept tracks
of that type, so S2 is the second subtitle the output writes. The builder's result list uses
the same labels. Language names replace tags in messages.

Each file shows its findings in one region under its heading. Errors sit in a red panel that
is always open. One warning shows as its own line, and several fold under one line naming
the count and the tracks. A finding is one line: its track badges, which show the row, its
title and message, the preset that produced it where one did, and Preview and Ignore. Each
named row carries the finding's severity icon beside its label, with the titles as its
tooltip. Subtitle content checks are one muted line with Check Subtitle Content.

A refresh leaves the current findings on screen until its answer arrives. The browser computes
the hard refusals from the rows on every edit, so a server copy of one never outlives the edit
that fixed it. Footer totals count active issue instances and reveal files through a severity
filter.
The all-skipped selection message does not add another count when its per-file findings exist.
Ignore applies to the current issue identity and evidence during the open modal session.
Changed evidence activates the warning again. Reopening the modal clears dismissals.

Forced cue-count warnings use a ratio above 50%, at least 50 subject cues and 100 reference cues.
Sparse full-subtitle warnings use at most 10% of a likely full reference.
Comparisons require the same known language and plain subtitle format.
ASS and SSA use content analysis because typesetting fragments inflate their event counts.
These thresholds are heuristics and never repair tracks automatically.

Content findings use completed cached analysis. Check Subtitle Content explicitly requests extraction.
The footer action appears while a shown file has a Not analyzed or Failed subtitle track.
Pending, unavailable, and failed analysis are neutral statuses rather than track-content warnings.
Advisory findings never change unattended preset execution or cause a file to be skipped.
`Issues\TrackIssueCode` lists every finding, and `TrackIssuePolicy` holds the thresholds.
