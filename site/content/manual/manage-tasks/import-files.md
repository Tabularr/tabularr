---
title: Import Files
description: Import Files brings files from outside the library into a library folder, by moving or copying them, when you drop them onto the desktop app or paste them there.
order: 13
covers:
  - task:70f261a3
  - src/Tasks/User/Manage/ImportFiles.php
  - src/Tasks/User/Manage/ImportLauncher.php
  - src/Web/Controllers/ImportController.php
  - src/Web/Services/ImportPlanBuilder.php
help:
  - task:70f261a3
---

## When to use it

You never pick this task yourself. The desktop app starts it when you drop files from your file manager onto a folder in the *Media Table*, or paste files you copied there. It brings a download, a rip, or a folder from another drive into the library without scanning the whole library.

## What it does

A file copied into a library folder by hand stays unknown until the next scan, and scanning a large library takes a while. An import puts each file in place and adds it to the library right away, as a scan would, so it shows in the *Media Table* as soon as it lands.

## How it works

<!-- task:summary 70f261a3 -->

1. The drop asks whether to *Copy Here* or *Move Here*. *Copy Here* is the main button, because a mistaken copy only costs disk space while a mistaken move can cost you files. After a cut, *Move Here* is the main button.
2. Before the run starts, Tabularr checks that it can read each source, and for a move that it can write to the folder the source is in. Tabularr runs under its own account, so a home folder that account cannot open is refused, with its path.
3. A dropped folder brings its whole tree along, subtitles, artwork, and other files included, with the same layout.
4. The run skips a file it can no longer find, a file already at the path it would take, and a file whose name the library folder already has. Nothing is overwritten. On *Move Here*, a file whose name the library folder has with the same size, date, and bytes is the copy of a move that was stopped before it removed the original, so the run finishes that move. A partial copy that a stopped import left in a hidden `.tmp` folder in the library folder is removed before the file is copied again.
5. It copies or moves the file into the library folder. A copy is written to a hidden temporary file first and gets its name once it is complete.
6. Each file joins the library as if a scan had found it, with its own history.
7. When the run ends, it tells Sonarr or Radarr and your media servers about the new files, as far as the run's *Ask Connections to Rescan* and each connection's *Scan Requests* allow.

### Undo

An import adds files, so send a file you no longer want to [the trash](/manual/tasks/trash) with *Move to Trash*. Each imported file starts its own [File History](/manual/tasks/file-history). After *Move Here*, the original is gone from its old folder, and you need your file manager to move it back.

## What it needs

<!-- task:needs 70f261a3 -->

It needs the desktop app, because a browser gives a web page a file's contents but never its path. In a browser, use *Upload Files…* instead, which runs {task:b985d9d8}. The account Tabularr runs under has to be able to read the files, and for *Move Here* to delete them.

## Options

<!-- task:options 70f261a3 -->

The run's only choice is the drop's question, *Copy Here* or *Move Here*. There is no room for more, so *Ask Connections to Rescan* is on and each connection's *Scan Requests* decides.

## What it skips

<!-- task:skips 70f261a3 -->

A skipped file stays where it was, and the run goes on with the rest.

## What overrides it

<!-- task:overrides 70f261a3 -->

The check for a file in use follows {setting:tasks.default_check_file_use}, so a download that is still being written is not imported half done. {setting:library_read_only} refuses an import while the library is read only.

## Pitfalls and quirks

### A file changed in the last two minutes waits

Tabularr assumes another program may still be writing a file that changed in the last two minutes, so even a download that has just finished waits. The drop then says the file is still being written and that the copy or move starts once it has finished, and the task monitor shows the import queued with its start time. If the file is still changing when that time comes, it waits again, longer each time, for up to six hours. After that the import gives up, the file stays where it was, and a warning on the *Events* page names it. An import that you stop does not wait again: the file that was still being written stays where it was, and you drop it again when you want it imported.

<!-- fold Why not import it straight away? -->

A program that downloads or copies a file writes it a piece at a time, and the file has its full name long before the last piece arrives. Importing it then would put half a file in the library. The time the file last changed is the one sign every program leaves, so Tabularr waits until that is two minutes ago. A video file Tabularr can read to its very end goes in sooner, because that shows it is complete.

<!-- /fold -->

### A share stops answering during the import

When the server of a share stops answering while a file is copied to or from it, the file fails with "The share stopped answering", and the sentence under it names the share and its folder. Each later file says that the share does not answer and names it. The original is untouched, also in a move, because a move to another disk removes the original only once the copy is complete. The run can wait for many minutes before the file fails, and *Cancel Task* in the task monitor ends that wait at once. Once the share answers again, drop the files again: the import removes the partial copy that the stopped copy left, and copies or moves the files that are left.

### A read-only file on Windows is not moved to another drive

With *Move Here* on Windows, a file with the read-only attribute is refused before anything is copied when the library is on another drive or share, because Windows does not let a program delete the original after the copy. The sentence says how to clear the attribute: open the file's Properties in File Explorer and uncheck "Read-only" on the "General" tab, or run the `attrib -r` command it gives in a Command Prompt. Then drop the files again. A video and the subtitles and other sidecars beside it in the drop are refused together when any one of them has the attribute, so the video never arrives in the library without its subtitles. *Copy Here* and a move to the same drive take a read-only file as it is.

### A cut is still a question

Files you cut in Explorer, Dolphin, or Nautilus arrive as a paste, and Tabularr still asks *Move Here* or *Copy Here*, with *Move Here* first, so press Enter to finish the move. Tabularr moves nothing until you choose, and *Copy Here* leaves the originals where they are.

### Tabularr's own files are refused

A drop from Tabularr's data folder or program folder is refused, and so is anything inside the data folder, because a copy of `config.json` or a script in a library would hand it to anyone who can open the library. Those folders are refused under any other name too, such as a share, a drive letter, or a link. A library kept inside the data folder, such as `media`, is already in the library, so use *Move* and *Copy* on its files instead.

### Folders with keys, passwords, or browser data are refused

Tabularr never imports from a folder that holds someone's keys, passwords, or browser data, because a library shows its files to everyone who can open it. That means an `.ssh` or `.gnupg` folder, `C:\ProgramData\ssh`, `/etc`, a browser's profile folder, and any hidden folder or file in a home folder, such as `~/.config`. A dropped folder that contains one of them is refused too, with the path of the first such file. Your home folder itself and its ordinary folders, such as Downloads, import normally.

<!-- fold What is a hidden folder? -->

On Linux and macOS, a name that starts with a dot, such as `.config`, is hidden from a normal folder listing. Programs keep their settings there, and often saved sign-ins too. Turn on hidden files in your file manager to see them.

<!-- /fold -->

### A home folder on Linux is often refused

On Debian and Ubuntu, only its owner can read a home folder, so Tabularr's account cannot read a file dropped from `~/Downloads`. The drop names the folder it cannot open. Move the file to a folder Tabularr's account can read, such as one its group owns.

## Examples

A season folder dropped from Downloads onto a show's folder, with *Copy Here*.

| Dropped | Lands at |
|---|---|
| `C:\Downloads\Severance S02\Severance (2022) - S02E01 - Hello, Ms. Cobel.mkv` | `/tv/Shows/Severance (2022)/Severance S02/Severance (2022) - S02E01 - Hello, Ms. Cobel.mkv` |
| `C:\Downloads\Severance S02\Severance (2022) - S02E01 - Hello, Ms. Cobel.en.srt` | `/tv/Shows/Severance (2022)/Severance S02/Severance (2022) - S02E01 - Hello, Ms. Cobel.en.srt` |
