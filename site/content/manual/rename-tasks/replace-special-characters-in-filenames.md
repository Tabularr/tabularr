---
title: Replace Special Characters in Filenames
description: Replace Special Characters in Filenames replaces symbols, accented letters, and typographic punctuation in file names with plain characters, so every player, share, and client can open the files.
order: 6
covers:
  - task:d40f1014
  - src/Tasks/User/Rename/StripSpecialCharacters.php
  - src/Core/Utils/StringUtils.php
help:
  - task:d40f1014
---

## When to use it

Use it when a player, a network share, or a sync tool trips over a name such as `Pokémon ★ Special.mkv`, or when you want every name in a library to be plain ASCII. It changes only characters, and keeps the words.

## What it does

Titles contain stars, music notes, curly apostrophes, and accented letters, and file names copy them. Some players cannot read such a name, an older Samba share can mangle it, and two names that look the same can differ by an invisible character.

| Before | After |
|---|---|
| `Pokémon ★ Special.mkv` | `Pokemon _ Special.mkv` |
| `Don’t Look Up (2021).mkv` | `Don't Look Up (2021).mkv` |

## How it works

<!-- task:summary d40f1014 -->

1. It removes any byte order mark, invalid UTF-8 bytes, and control characters from the file's name.
2. With *Replace Accented Letters* on, each accented Latin letter becomes its plain letter, so é becomes e and ñ becomes n. Letters of other scripts keep their marks, because there a mark makes a different letter.
3. A symbol such as ★, ♪, ♥, ∞, $ or π, and each of the *Extra Characters to Replace*, becomes the *Replacement Character*.
4. Typographic punctuation becomes its plain form:
   - A curly apostrophe or a straight double quote becomes `'`.
   - An en dash, an em dash, an arrow, or a tilde becomes `-`.
   - An ellipsis becomes `...`.
   - ✕ becomes `X`.

   A no-break space and the brackets 【 and 】 become spaces, and several spaces in a row become one.
5. When nothing changed, the file is left with "The name has no character to replace".
6. It shortens the name if *Long Name Handling* says so, and renames the file. Sidecars such as an `.en.srt` subtitle, a `.nfo`, or a picture are renamed to match. A sidecar is never a file of its own in a run of this task, because it goes along with its video, so the task monitor lists it under its video, in a row called *Sidecars* with its new name and its old name on hover, and never as a file the run could not find. A dry run lists the same row, so it names every sidecar the real run would rename, and leaves out one whose new name another file already holds, which stays where it is. The sidecar's own ending, what comes after the video's name, such as `.en.srt` or `-thumb.jpg`, is cleaned by the same rules, so `Movie.en♥.srt` becomes `Movie.en_.srt`. That happens also when the video's own name needs no change: the video keeps its name, its row says how many sidecar names were cleaned, and *Sidecars* names each one. An ending that would lose the dot or the dash that pairs it with its video keeps its name.

The task monitor lists each character it replaced, and shows its code point when you hover over it.

### Undo

The task keeps no list of its renames, so it has no *Undo Rename*. Each file's [File History](/manual/tasks/file-history) shows it as *Renamed*, with the old name on the version before, and the *Bulk Rename* dialog can give a name back. Nothing goes to [the trash](/manual/tasks/trash).

## What it needs

<!-- task:needs d40f1014 -->

It needs only write access to the folder. The task reads nothing but the file's name.

## Options

<!-- task:options d40f1014 -->

### Replacement Character

The default is `_`. Leave it blank to delete each symbol instead. A character no file system allows in a name, such as `:` or `/`, is refused, and the run uses `_` and logs a warning.

### Extra Characters to Replace

Each entry adds characters to the ones the task replaces, such as `#` or `&` for a share that refuses them. A slash or a backslash is ignored, because no name can contain one.

### Long Name Handling

*File Naming Setting* follows {setting:library.long_names}.

## What it skips

<!-- task:skips d40f1014 -->

A clean name is listed as unchanged, not skipped, because the task read it and found nothing to do.

## What overrides it

<!-- task:overrides d40f1014 -->

*Skip Processed Files* follows {setting:tasks.default_skip_processed}. *Ask Connections to Rescan* asks the connections that cover each renamed title to rescan it, so they find the file under its new name.

## Pitfalls and quirks

### Folder names keep their characters

The task cleans file names, never folder names, so `Pokémon (1997)/Pokémon.mkv` becomes `Pokémon (1997)/Pokemon.mkv`. Rename the folder of a series or a film with {task:79c42c09}, or by hand.

### Curly double quotes stay

A curly apostrophe becomes `'`, and so does a straight double quote, which Windows does not allow in a name. Curly double quotes, “ and ”, are allowed everywhere, so they stay. Add them to *Extra Characters to Replace* to replace them too.

### Roman numerals and fractions become the replacement

Ⅱ and ⅓ count as symbols, so `Rocky Ⅱ` becomes `Rocky _`. To keep the number, rename such a file by hand, or with the *Bulk Rename* dialog's *Rules* mode.

### Folders beside a video

A folder with the video's name and `.trickplay` after it, where Jellyfin keeps its seek previews, is renamed with the video, and so is a folder with the video's name inside `Subs`, such as `Subs/Lanternfish - S02E01 - Deep Water`, as {task:3b3ffe32} renames them. A folder that two videos with the same name share, such as an `.mkv` and an `.mp4`, stays. A folder is renamed completely or not at all, so one that a program has a file open in keeps its name until a later run can rename it. On Windows, a folder inside `Subs` keeps its name when the video's new name ends in a dot or a space, because Windows keeps no folder name that ends in one.

### A run stopped between a video and its subtitles

The task renames the video first and its subtitles, NFO file, and pictures after it. When Tabularr or the computer stops in between, the video already has its new name and the files beside it still have the old one. Tabularr writes those files down before it renames the video, so the next run of any task that changes files gives each of them the video's new name before it starts on its own files. A file whose new name another file already has keeps its name, because nothing is overwritten. A file that another program holds open, or a file on a network share that is away at that moment, keeps its old name until a later run can move it, and the log of the first run that cannot move it names the file and says why. When Tabularr still cannot move it after 30 days, it stops trying, and the log of that run names each file it leaves at the old name. Tabularr also changes the names in its library, so the next library scan has nothing to correct. With *Ask Connections to Rescan* on, that run asks the media servers to read the folder, as a finished rename does. A run that starts while another run moves those files leaves them out of its own files and says so in its log, and a dry run names each move the real run would make first, in its log, and changes nothing.

## Examples

Each example is the name the task gives a file with the task's defaults. A test holds these examples to the task.

| Before | After |
|---|---|
| `Pokémon Horizons (2023) - S01E01 - Liko’s Pendant ★ [WEBDL-1080p].mkv` | `Pokemon Horizons (2023) - S01E01 - Liko's Pendant _ [WEBDL-1080p].mkv` |
| `Amélie (2001) – Director’s Cut.mkv` | `Amelie (2001) - Director's Cut.mkv` |
| `K-On!! ♪ Live House….mkv` | `K-On!! _ Live House....mkv` |
| `Ke$ha  Live.mkv` | `Ke_ha Live.mkv` |
| `Clean Name (2020).mkv` | Unchanged: The name has no character to replace |
