---
title: Your first hour
description: Nine steps from the download to a library Tabularr knows, with nothing changed on disk until you say so.
order: 1
start: 1
steps: true
covers:
  - web/assets/htmx
  - deploy/debian
  - deploy/windows/installer/tabularr.iss
  - deploy/docker/compose.yaml
  - setting:library_read_only
  - setting:tasks_outside_libraries
  - page:Settings.Libraries
  - src/Web/Views/partials/settings/libraries/library-modal.php
  - src/Web/Views/partials/settings/libraries/path-modal.php
  - src/Web/Setup/SetupStep.php
  - src/Web/Views/partials/setup/welcome.php
  - src/Web/Views/partials/setup/rail.php
  - src/Web/Views/partials/setup/foot.php
  - src/Web/Views/partials/setup/libraries.php
  - src/Web/Views/partials/setup/library-suggestions.php
  - page:Settings.Connections
  - src/Web/Views/partials/setup/connections.php
  - src/Web/Views/partials/setup/connections-apps.php
  - src/Web/Views/partials/setup/every-connection.php
  - setting:metadata.required_series_providers
  - setting:metadata.required_movie_providers
  - src/Web/Views/partials/setup/security.php
  - src/Web/Views/partials/setup/safety.php
  - src/Web/Views/partials/setup/automation.php
  - src/Web/Setup/FirstScanEstimate.php
  - src/Web/Setup/FirstScanEstimator.php
  - src/Web/Views/partials/setup/first-scan.php
  - src/Web/Views/partials/setup/summary.php
  - page:Setup
help:
  - page:Setup
  - dialog:setup-library#choose-your-libraries
---

## Install it

Install Tabularr on the computer that holds your library, or on one that reaches it over the network. Every way ends the same: Tabularr serves on port 7676 and opens in a browser. The Windows installer's *In My Windows Account* and the Mac app answer only the computer they run on, until [Use it from another device](sign-in-and-secure-it.md#use-it-from-another-device) opens them to your network. The first person who opens a new install sets up its sign-in in {page:Setup}, so open Tabularr right after the install. [The optional claim code](claim-code.md) says how to make a new install ask for a one-time code first.

You need Chrome or Edge 123, Firefox 128, or Safari 17, or a later version. On an iPhone or an iPad, Safari's version is the system's, so it needs iOS or iPadOS 17. An older browser opens the pages with a message that it is too old, and parts of them break: lists lose their columns, dropdowns stay shut, or the media table never loads.

<!-- tabs -->
<!-- tab Linux -->

Install the package for your system: [Debian and Ubuntu](debian-and-ubuntu.md), [Fedora, Rocky, and RHEL](fedora-rocky-and-rhel.md), [openSUSE](opensuse.md), or [Arch Linux](arch-linux.md). [Install on Linux](install-on-linux.md) shows how to tell which one you have. The package starts a service, and `systemctl status tabularr` shows it running, in these two of its lines.

```console title="Terminal"
$ systemctl status tabularr
     Active: active (running) since Sat 2026-12-05 20:43:35 UTC; 20s ago
     Status: "Running on port 7676"
```

A long answer stops and waits, so press `q` to get back to the prompt.

<!-- fold What is a package? -->

A package is Linux's version of a setup file. You hand it to the system's package manager, which is `apt`, `dnf`, or `pacman`, rather than running it yourself. The manager fetches the other packages it needs, which Linux calls dependencies, so you never chase them down one by one.

<!-- /fold -->

<!-- fold What is a service? -->

A service is a program that runs in the background with no window, as on Windows. It keeps running after you sign out or close the terminal. `systemctl` starts and stops it, and `journalctl` shows what it printed.

<!-- /fold -->

<!-- tab Windows -->

Run the [Windows installer](windows-installer.md) and keep *In My Windows Account*, the choice it recommends. Its last page opens Tabularr, and Tabularr in the Start menu opens it after that. A computer that already runs Docker Desktop can use [Docker Desktop on Windows](docker-desktop-on-windows.md) instead.

<!-- tab Mac -->

On a Mac with Apple silicon, drag [The Mac app](mac-app.md) to Applications and open it. [Homebrew on a Mac](homebrew-on-a-mac.md) installs the same server without its window, and [Docker Desktop on a Mac](docker-desktop-on-a-mac.md) runs the image on a Mac with either kind of processor.

<!-- tab Docker -->

Start the image with Compose, as [Install with Docker](install-with-docker.md) describes for a Linux host or a NAS. [Install with rootless Podman](install-with-rootless-podman.md) runs the same image under your own account.

```console title="Terminal"
$ docker compose up -d
```

<!-- fold What are an image and a container? -->

An image is a sealed copy of a program with everything it needs, which is downloaded once. A container is that image running, kept apart from the rest of the computer. A container can be thrown away and made again, so your settings and your library live outside it.

<!-- /fold -->

<!-- /tabs -->

## Connect your apps

A new install opens {page:Setup}. Pick a theme on the first page and choose *Start Setup*. Seven steps follow, listed down the left side. Each one saves when you press *Save and Continue*, and the *Skip* button moves on without saving.

<!-- fold What if I leave a step or come back later? -->

Opening another step from the list on the left, pressing *Back*, or using the browser's Back button keeps only what you changed on the step, so a value Tabularr suggests, such as a library it found, waits until you press *Save and Continue*. Tabularr asks before it leaves only when what you changed cannot be saved. A step gets its check mark once nothing on it is missing and you have saved it in *Setup* or made all of it on a settings page, and a value Tabularr starts with, such as the daily *Library Scan*, never checks off a step by itself, so a skipped step stays open for later. When you open *Setup* again from the settings, each step has *Next* and *Save* in place of *Skip* and *Save and Continue*, and *Exit Setup* takes you back to the settings page you opened it from.

<!-- /fold -->

The *Connections* step looks for Plex, Sonarr, Radarr, Lidarr, Bazarr, Jellyfin, and Emby on this computer, at the ports they use out of the box. Each one that answers gets a row with its address already filled in.

- For Sonarr, Radarr, and Lidarr, paste its API key. The row tells you where it shows the key and links to that page.
- For Plex, choose *Sign In with Plex*. Plex's sign-in page opens in a window of its own, or in your web browser in the Tabularr desktop app, and Tabularr keeps the server's key, never your password.
- For Jellyfin and Emby, enter the username and password of an administrator of the server. Saving the connection creates an API key named Tabularr in the server, and Tabularr keeps that key, never your password. Jellyfin also offers *Use Quick Connect*, which signs in with a code instead of a password.
- For Plex, Jellyfin, and Emby, the row also has *API Key* under its sign-in, past a line that says OR, because either one connects. It takes a key you copied, and the row says where the server shows or creates one.

*Connect* tests the connection and saves it, and the row then says *Connected*. An app in a container, on another computer, or on a port of your own choosing is added with *Add Connection* and its address. When Tabularr itself runs in a container, the step also looks on the computer that runs the container. It never searches the rest of your network.

<!-- fold What is a port? -->

A port is a numbered door on a computer that one program listens at. Sonarr listens at 8989 unless someone changed it, so Tabularr knows where to knock. Two programs on one computer cannot share a port, which is why a second Sonarr listens at another one.

<!-- /fold -->

<!-- fold What is an API key? -->

An API key is a long password that lets one program reach another. Each app makes its own and shows it in its settings, so you copy it from there.

<!-- /fold -->

Once an app is connected, the section *Choices for Every Connection* appears at the end of the step, below the *Add Another Connection* button. A choice in it sets every connection at once, so an app that Tabularr found and connected for you gets the same choices as one you added through its form.

- *Scan Requests* decides whether Tabularr asks your apps to scan again when files change, so they show the new files without waiting for their own scan. *Tabularr's Changes* covers the files that Tabularr's own tasks move, rename, or delete, and *All Changes* also covers the changes that a library scan finds, such as files that Sonarr or Radarr imports, or that you copy into a library yourself. When a media server does not watch its own library folders, the choice names the server and the changes it misses until its next scan, as the server's own *Edit* dialog does.
- Each permission, such as *Allow Writing Watch History*, lets Tabularr change one thing in the apps that offer it. Each one is off until you turn it on, and its description says what it allows. A connection you add later, on this step or on {page:Settings.Connections}, starts with the permissions you saved here, so a Jellyfin or Emby added after Plex holds what Plex holds. Until you save this step, a connection you add starts with each permission that every connection offering it has on, as the choice shows it.

When you have set one connection differently with the *Edit* button on its row, the choice says "Differs by connection" and names the connections that have it on. Changing the choice then sets every connection the same when you save the step. Saving sets only the choices you changed on the step, so a connection you edited in another tab keeps the rest of that edit.

Every connection is optional. In the *Metadata* section, TMDB and TVDB look titles up on the internet, and they start switched on when your download carries their keys. A build without them asks for a key of your own. Each of the two also has *Details to Keep*, the same choice as in its connection's *Edit* dialog. *Standard* keeps what every connection keeps, such as titles, dates, genres, ratings, and episodes, and *Detailed* also keeps the extra lists that the provider gives, which take more room in the database. Choose it here, because the first scan fetches every title. Set *Provider Language* here too, because the first scan stores titles and summaries in that language.

{setting:metadata.required_series_providers} and {setting:metadata.required_movie_providers} choose the providers that the *Metadata Matches* page asks you about when Tabularr is not sure which title a folder holds. They are the same settings that {page:Settings.Metadata} shows. Sonarr knows each series by its TVDB ID and Radarr each movie by its TMDB ID, so they start on TVDB for series and TMDB for movies.

*Read NFO Files* makes each library path that you add from now on read the NFO files beside your videos, and what those files say fills in the titles. The files are never changed. The *Libraries* step adds its paths with this choice, and so does *Add Path* later. {page:Settings.Libraries} shows each path's own choice, where you can change it for that path alone, and the *New Library Paths* section of {page:Settings.Scanning} holds this choice for the paths you add later.

<!-- fold What is an NFO file? -->

An NFO file is a small text file beside a video or in a show's folder that holds a title's details, such as its name, its year, and its IDs at TVDB or TMDB. Kodi, Jellyfin, Emby, and Sonarr can write them. When your folders already hold them, reading them helps Tabularr name a title that no connected app knows.

<!-- /fold -->

*Compare with the Settings of Your Other Apps* opens a list of questions, such as where names come from and how episodes are numbered, and says where each app answers them. The apps you connected show first, and a button shows the others. [Names and episode numbers in each app](../connections/names-and-episode-numbers-in-each-app.md) explains each answer.

## Choose your libraries

The *Libraries* step builds your libraries from the apps you just connected. With Plex, you get one row for each library Plex keeps, with its folders and the logos of the apps that know it. Jellyfin or Emby take that place when there is no Plex. With no media server at all, each Sonarr, Radarr, or Lidarr root folder becomes a library of its own. The rows start checked, and the button at the foot says how many libraries it adds.

Each folder shows how many files it holds, or that this computer cannot find it. A folder that no library of the leading media server holds starts unchecked, and its row says so.

An app in a container or on another computer may call a folder by a name this computer does not use, such as `/music` for the folder this computer calls `/mnt/media/music`. That row asks you to choose the same folder as this computer names it. Saving the step stores the pair as a path mapping on that connection, so you make it once and every part of Tabularr uses it. Mappings the connection already had stay as they were.

<!-- fold What is a path mapping? -->

A path mapping is two names for one folder: the name an app uses and the name this computer uses. A container sees only the folders it was given when it was started, under names chosen then, so Plex in a container can call a folder `/music` while the computer around it calls the same folder `/mnt/media/music`. Tabularr turns one name into the other with the mapping.

<!-- /fold -->

With no media manager or media server connected, no app has folders to suggest, so the step opens with the *Add Library* button, and each library you add this way gets its titles, posters, and details from TMDB and TVDB.

For a folder no app knows, choose the *Add Library* button under the list. Its dialog asks for the library's name, the kind of media in it, such as *Series*, *Movies*, *Music*, or *Other*, and its folder. A library can hold more than one folder, and *Add Another Folder* under the *Folder* box adds a box for each one. A line under each folder says that Tabularr is counting its files, and then how many it holds, and you can go on while it counts, such as while a network drive wakes up. The dialog then lists the library, checked, under *Added by You* with each folder and the number of files it holds, and the library's *Edit* button opens the dialog again to change it. *Default View* is the view the {page:MediaTable} opens the library in, and choosing the kind of media chooses it for you. The view changes nothing else, because what a folder holds is its path's own *Media Type*, so a library can later take paths of another kind too. Saving the step creates each library that is still checked. A library added this way is linked to no app, so link it to Sonarr, Radarr, Lidarr, or a media server later with its path's *Edit* button on {page:Settings.Libraries}, where *Add Path* also gives a library more folders. [Add a library](../your-library/add-a-library.md) walks through that page.

![The Add Library dialog of Setup](shot:setup-add-library "Add Library, in Setup's Libraries step. Click any screenshot to enlarge it."){.narrow}

## Choose who can open it

The *Security* step sets a username and a password, and *Who Can Connect*. *Local Network Only* answers devices on your home network, and *Anywhere* answers any device that reaches the address, with a password required. On the Windows installer's *In My Windows Account* and on the Mac app, *This Computer Only* keeps every other device out. Leave both password boxes blank and sign-in stays off, so anyone who reaches Tabularr can use it, change its settings, and run its tasks. [Sign in and secure it](sign-in-and-secure-it.md) covers each choice.

## Choose what it may change

The *Safety* step decides whether Tabularr may touch your files. *Read and Write* lets tasks and actions create, change, move, and delete files in your libraries.

> [!NOTE]
> **A new install is read only.** It scans, reads tracks, and fetches metadata, and changes no file until you pick *Read and Write* here or in {setting:library_read_only} on {page:Settings.General}.

| Works from the start | Waits for Read and Write |
|---|---|
| Scans, and reading every file's tracks | Tasks that rename, move, or convert a file |
| Metadata from Sonarr, Radarr, Lidarr, Plex, Jellyfin, Emby, TMDB, and TVDB | Replacing a file and moving the old one to the trash |
| Playback, tags, and media server updates | Emptying the trash on its schedule |

The same step decides whether a task may run on a folder outside your libraries, such as a downloads folder, and where the trash goes.

*Finished Output*, in the same step, decides what happens to the new version of a file that a task makes, such as a converted video. *Automatic* puts it in the original's place at once, and the original goes to the trash. *Always Wait* keeps every new version in {page:Staged} until you accept it, so you can look at each one first. You can change it later in {setting:tasks.default_finished_output} on {page:Settings.General}, and [Staged Files](/manual/tasks/staged-files) explains how waiting works.

The step also lists the *Media Tools*. MediaInfo reads each file's tracks, so the first scan needs it. FFmpeg plays, checks, and converts files, and MKVToolNix edits MKV files. On Windows, check the tools and saving the step downloads them. Everywhere else they come from the system's package manager or the container image, and the step shows the command that installs any that are missing.

## Choose how it keeps up

The Automation step sets the schedules:

- *Library Scan* looks for new and changed files every day at 2:00.
- *Watch Library Folders* scans a folder as soon as something in it changes. A network share does not report a change that another computer makes, so keep *Library Scan* and the next schedule on for a library there.
- *Get Recent Changes from Managers and Servers* asks your apps what is new between scans. With no media manager or media server, its row says “Needs a media manager or media server” in place of its interval, and it starts by itself once you connect one.
- *Back Up Database* copies the database to the backups folder and keeps the newest four copies.
- *Check for Updates* asks the release feed once a day whether a new release is out.

Under *Triggers*, check the apps that should tell Tabularr the moment something arrives:

- Sonarr, Radarr, or Lidarr tells Tabularr when it imports, upgrades, or renames a file.
- Bazarr tells Tabularr of each subtitle it downloads.

Saving the step adds a webhook in that app, so there is nothing to set up on its side. Tabularr asks each app after the save, the step shows each app's result as soon as that app answers, and the next step opens by itself once every app has saved its webhook. When an app could not save it, the step stays open and names that app and the reason. The step shows *Triggers* only once an app is connected. *Tabularr Address* is the address those apps reach Tabularr at, and the check button beside it asks each app to send Tabularr a test message. [Triggers from other apps](../connections/triggers-from-sonarr-and-radarr.md) explains what the webhook sends.

## Choose the features you want

The Features step lists the parts of Tabularr that some people want and others do not, each with a switch, so that a feature you do not want does no work and shows no page in the top bar. A feature you turn off can be turned on later, here or on its settings page, and the step and the settings page always show the same value.

- *List New Subtitles* lists each subtitle that arrives, so that you can play it with its video and check that it is in sync before you watch. Its other settings choose which subtitles are listed, the languages and the subtitles that name no language, and *Check New Subtitles Against the Audio* chooses when Tabularr checks a new subtitle against the audio of its video. The step warns that a check reads the whole video file once. They are the settings of the *New Subtitles* section of {page:Settings.Scanning}.
- *Title Matching* searches TVDB and TMDB by the folder name and year of each movie and series that no app names an ID for, and asks you on {page:ReviewMatches} about each one it is not sure of. Turn *Match Titles by Name* off when you do not want to answer those questions. A title still gets its details from TVDB and TMDB whenever something names its ID, such as Sonarr, Radarr, a media server, its folder name, or its NFO file, and only a title that nothing names goes without them. The switch is also in the *Title Matching* section of {page:Settings.Metadata}.
- *Media Server Matching* has two switches, *Shows Another Episode* and *Not Matched*. They list each file that a media server shows as the wrong episode, or matched to no episode, on {page:ReviewMatches} and on the series' *Order* tab, and notifications name such a file too. Turn one off when you do not want to hear about that kind of file. Both switches are also in the *Title Matching* section of {page:Settings.Metadata}. With no media server connected, the step says “Needs a media server” in place of the two switches and keeps them as they are, so the feature works once you connect one.
- *Online Presets* lets the *Templates…* button of the preset builders offer the presets that people share on presets.tabularr.com. It is on until you turn it off, and it is the one setting that lets Tabularr ask that website for anything by itself. Its description says exactly what Tabularr asks the site, and the switch is also on {page:Settings.MediaTable}.

The step comes right before the first scan, because the first scan is the first work these features do, so a feature you turn off here never starts.

<!-- fold What is an ID? -->

TVDB and TMDB give each movie and series a number of their own, its ID. Sonarr knows each series by its TVDB ID and Radarr each movie by its TMDB ID, so a title those apps manage is found without a search. A folder name can carry one too, such as `{tmdb-603}`.

<!-- /fold -->

## Run the first scan

The First Scan step says how much the scan will cover before it starts: how many libraries have never been scanned, and roughly how many files they hold. That count comes from Plex, Jellyfin, and Emby, which already know their totals, and the step names each server it asked. A folder no media server holds shows as not counted. With no media server, the step counts the files in the folders, as the *Libraries* step did, and takes no longer than that step takes for one folder, so on a slow network share it says how many folders it did not reach. There is no time estimate, because that depends on your disks and nothing has been read yet.

<!-- fold Why does the count come from a media server? -->

Counting the files on disk means opening every folder, and over a network share that is slow. On a library of 138,000 files a full count took about 40 seconds, and counting a sample of folders guessed anything from half to five times the real number. A media server already knows how many items each of its libraries holds, and answers in one short request per library. Sonarr, Radarr, and Lidarr send their titles as one whole list, which for a large movie library is about 32 MB, so the step does not ask them.

<!-- /fold -->

*Start Scan* starts a *Library Scan* of the new libraries, and you can keep using Tabularr while it runs. Files show up in the {page:MediaTable} folder by folder. Their tracks and languages fill in next, while your apps, or TMDB and TVDB when no app is connected, send posters, and the titles and years arrive by the end. *Later* starts nothing, and the new libraries wait until you press *Start First Scan*. Until then no scheduled scan reads them and a change in them starts no scan, so you can change their settings first, such as turning on NFO files. The {page:MediaTable} and the *Libraries* page in *Settings* show a notice with the *Start First Scan* button for when you are ready.

The first scan reads every file. Later scans read only the files that are new or changed.

Under the count, *Detailed MediaInfo* chooses how much of each file the scan reads. *Automatic* is recommended and already chosen. A first scan usually finds more than 100 new files, so it reads only the start of each file and your files show several times sooner, and Tabularr reads each file in detail afterwards, in the background, several files at once, newest files first. A later scan that finds up to 100 new files reads each one in detail right away. For some video files the fast read leaves a few audio and video details empty or wrong until then, and *What a Fast Read Can Get Wrong* lists them. *During the Scan* reads every file in detail at once, which can make the scan five to fifteen times slower on a single spinning drive. *Fast Scan Only* reads every file fast and never reads it again, so a few details can stay empty or wrong, and a task that needs one of them leaves that file out. You can change the choice later with {setting:scan.detailed_mediainfo} on {page:Settings.Scanning}.

## Start using Tabularr

The last page sums up what is set and what is left, and *Open Media Table* takes you to your files. Click a row, and the panel above the table shows the file's tracks and what each connected app knows about its title. {page:Setup} stays in the settings, so you can come back to any step.

Nothing has changed on disk so far. A task that changes files waits for *Read and Write*, even as a dry run, so switch {setting:library_read_only} first when you want to try one. These guides are the place to start:

- [Dry runs](../tasks/dry-runs.md) show what a task would change before it changes anything.
- [Task presets](../tasks/task-presets.md) save a task's options under a name.
- [Scan and update](../your-library/scan-and-update.md) explains which scan to run and when.
- [Notifications](../monitoring/notifications.md) tell you when a scan or a task fails.

---

## Where to go next

- [Sign in and secure it](sign-in-and-secure-it.md) sets a password before you reach Tabularr from anywhere else.
- [Triggers from other apps](../connections/triggers-from-sonarr-and-radarr.md) run a preset when a file is imported.
- [Library Access](/manual/settings/general#safety) in the manual covers read only for the whole install and for one library.
