---
title: Desktop
description: Desktop holds what opening a file does, and the settings of the desktop app on the computer in front of you, such as which of your own programs it can open files with, what closing its window does, and which title bar the window has.
order: 17
where:
  - Settings → Desktop
covers:
  - page:Settings.Desktop
  - src/Web/Views/pages/settings/desktop.php
  - src/Web/Views/partials/settings/desktop
  - web/assets/js/app/desktop-settings.js
  - web/assets/js/app/desktop-window.js
  - src/Web/Views/partials/topbar-window-controls.php
  - src/Web/Controllers/OpeningRulesController.php
  - src/Web/Views/partials/opening-rules-settings.php
  - src/Web/Presenters/OpeningRuleText.php
  - web/assets/js/app/default-apps.js
  - web/assets/js/app/opening-rule-dialog.js
  - web/assets/js/app/your-apps.js
  - src/Library/Extensions/OpeningRules
  - src/Library/Extensions/ExtensionGroupUsageFinder.php
help:
  - page:Settings.Desktop
  - dialog:opening-rule#default-apps
---

Come here to choose what opens a file when you double-click it in Tabularr, to name the programs on this computer that can open files, and to set what the desktop app's window and server do when you close the window or sign in.

A tag beside each section's name says where the setting applies. *Every computer* is *Default Apps*: one list, kept on the server, for every computer and browser that opens Tabularr. *This computer* is *Your Apps*, *Window*, and *Title Bar*: each computer that runs the desktop app keeps its own. In a browser that tag says *Desktop app only*, and those sections show every setting at its default and can't be changed, because a browser can't know what any computer has set. A note above them says so.

Changes to *Default Apps* and *Your Apps* take effect at once. Window and *Title Bar* wait for *Save*.

## Default Apps

What double-clicking a file, or the first item in its right-click menu, does. Each row is a rule: a group of files, and a line that says what opens them. The rules are checked from top to bottom, and the first one that includes the file's extension opens it. *Everything Else* is always last and opens any file no other rule does. A new install has rules for video, audio, image, and subtitle files.

<!-- fold What is an extension? -->
An extension is the end of a file's name, after the last dot, such as `mkv` in `Movie.mkv`. It says what kind of file it is. An extension group is a named list of extensions: *Video* has `mkv`, `mp4`, and 24 more.
<!-- /fold -->

Select *Edit…* on a rule to change it, or *Add Rule…* to add one above *Everything Else*. The dialog asks for these, and nothing changes until you select *Save*, or *Add* for a new rule:

1. *Files* is the group the rule opens. The line under it lists the extensions the rule actually opens after the rules above have taken theirs, and names any setting on {page:Settings.Scanning} that uses the group too.
2. *Opens With* is what opens them:

   | Choice | What it does |
   |---|---|
   | *Preview* | Plays or shows the file in Tabularr's own preview. |
   | *Edit Subtitles* | Opens the file in *Edit Subtitles*. |
   | *Default App* | Opens it in the program this computer opens that kind of file with. |
   | *Ask Each Time* | Shows the operating system's own Open With chooser. |
   | *One of Your Apps* | Opens it in a program you named under [Your Apps](#your-apps). |

3. *App*, for *One of Your Apps*, is the program's name. The rule can't be saved until you choose one.
4. *In a Browser* is what a browser does instead for the last three choices, which need the desktop app: *Preview*, *Edit Subtitles*, or *Download*, a page with a button that downloads the file. A computer that doesn't have the rule's app does the same.

*Delete Rule* in the dialog removes the rule. Closing the dialog with unsaved changes asks before throwing them away.

Drag the handle at the start of a row, or press Alt and the Up or Down arrow key on it, to move the rule. *Saved* beside *Add Rule…* means the server has the change. If it couldn't be saved, the row moves back and the reason shows there instead.

Two groups can include the same extension, and then the higher rule opens it. A rule whose extensions are all taken, or whose group has been deleted, says that it opens nothing, and why. It stays until you change or delete it, and works again if its group comes back.

When the rule's app isn't on the computer you are using, a line under the rule says so, and what its files do there instead.

These are the same groups you manage in the [Extension Groups](scanning.md#extension-groups) section of {page:Settings.Scanning}.

### What each choice can open

*Default App*, *Ask Each Time*, and *One of Your Apps* open a folder, or a video, audio,
subtitle, image, text, or NFO file. Any other file, such as a program or a file with no
extension, shows "Tabularr can't open this kind of file", because opening a program runs it.
So does a folder that is really a program, such as a Mac `.app`. Show in File Manager still
finds it.

On Linux the Open With chooser is your desktop's own.

On Linux a browser can only open files in programs when the server runs inside your desktop session.
A server installed from a package runs outside it, so a browser on the server's own computer
has no Open With apps and no *Show in File Manager*, and *Default App* and *Ask Each Time* fall back to the
rule's browser choice. Use the desktop app on that computer instead. Where the server does run
inside your session, *Ask Each Time* and Open With in a browser may answer that the system's app chooser asks
in a terminal, and the desktop app's own chooser still works.

<!-- fold What is a desktop session? -->
Your desktop session starts when you sign in to the computer's screen and ends when you sign out. It
is what lets a program put a window in front of you. A server installed from a package is started by
the computer itself, before anyone signs in, so it has no screen to show a window on.
<!-- /fold -->

A browser on the server's own computer can also carry out *Default App* and *Ask Each Time*, because the server can open a program there. A browser on another computer does what *In a Browser* says. *One of Your Apps* always needs the desktop app, and a browser only offers it when a rule already names an app.

## Your Apps

The programs on this computer that a rule's *One of Your Apps* can open files with. Each has a
name, which is what a rule uses, and the program it runs. Changes here take effect at once,
without *Save*, and a line beside *Add App…* says what happened.

1. Select *Add App…*. A file dialog opens.
2. Choose the program, then select *Open*.
3. Type the name a rule should use, such as `VLC`, and select *Add*.

*Change Program…* on an app picks a different program for the same name, so every rule that
uses it keeps working. The trash button removes it. If a rule still uses it, you are
asked first, and those files then open with each rule's browser choice on this computer. An app
whose program has been uninstalled or moved stays in the list, marked as no longer on this
computer, until you change its program or remove it.

<!-- fold Where are my programs? -->
A program is a file the computer can run. On Windows most are `.exe` files in a folder under
`C:\Program Files`, such as `C:\Program Files\VideoLAN\VLC\vlc.exe`. On Linux most are in
`/usr/bin`, such as `/usr/bin/vlc`. On a Mac they are the apps in the Applications folder.
<!-- /fold -->

Each computer keeps its own list. The server only ever knows an app's name, never its program,
so the same name can run a different program on another computer, and the same rule can open a
file differently there. In a browser this section is empty, and *Add App…* is grayed
out.

## Window

| Setting | What it does |
|---|---|
| {setting:desktop.keep_running} | Closing the last window leaves the server running, so scans, tasks, and schedules carry on and the window reopens instantly. When this setting is off, closing the last window stops the server too, and Tabularr asks first if a task is running. It is on after an install. |
| {setting:desktop.running_notification} | Closing the last window shows a Windows notification saying Tabularr is still running in the background, and that the tray icon or the Start menu opens it again. The notification's own Don't Show Again button turns this off too. The tray icon appears either way. On after an install. |
| {setting:desktop.start_at_sign_in} | The server starts in the background when you sign in to the computer, without a window. When this setting is off, you start the server from Tabularr or from its tray icon. |

The tray icon's menu has the same switch as a checkmark, with the same name. Checking either one checks the other. Turning Tabularr off under Startup in Windows Settings or in Task Manager unchecks both, and checking either one again turns it back on there.

When the server runs as a Windows service, the first two switches are grayed out, and a note above them says why: the service starts with the computer and keeps running when the window closes. Running *Setup* again and choosing [In My Windows Account](../../guides/getting-started/windows-installer.md#choose-how-it-runs) makes them apply. The sign-in switch stays, under a different name, because the server starts by itself:

| Setting | What it does |
|---|---|
| *Open the Window and Tray Icon When I Sign In* | Tabularr's window and its tray icon open when you sign in. The server starts with the computer either way. Off after an install. |

### On Linux

On Linux the server is a system service that starts with the computer, so the three switches are about the desktop app's tray icon instead, and the page shows them with their Linux names.

| Setting | What it does |
|---|---|
| *Keep in the Tray When I Close the Window* | Closing the last window leaves the desktop app in the tray, and its icon opens the window again. When this setting is off, closing the last window quits the desktop app. The server keeps running either way. It is on after an install. |
| *Show the Still-in-the-Tray Notification* | Closing the last window shows a notification saying the desktop app is still in the tray. On after an install. |
| *Start in the Tray When I Sign In* | The desktop app starts in the tray when you sign in, without opening a window. Installing the package starts nothing, and the first time you open the desktop app it turns this on. The tray icon's menu has the same switch as a checkmark. |

After an upgrade, a desktop app that is only in the tray restarts into the new version by itself. If a window is open, a notification asks you to close every window, and the tray then restarts into the new version.

The tray icon needs a desktop that supports one. KDE Plasma does, and GNOME does with the AppIndicator extension. Where there is no tray, the switches are grayed out under a note that says so, and closing the last window quits the desktop app.

<!-- fold What is the tray? -->
The tray is the row of small icons at the end of the panel, beside the clock. The desktop app's icon there shows whether the server is running, and its menu opens a window, starts or stops the server, and quits the desktop app. Starting or stopping the server asks for your password, because the server belongs to the whole computer.
<!-- /fold -->

### On macOS

On a Mac the server is a background service of your account that starts each time you sign in, and closing the last window leaves Tabularr in the Dock and the menu bar, as Mac apps do. So only the sign-in switch applies there, and the other two are grayed out with their Mac descriptions.

| Setting | What it does |
|---|---|
| *Open in the Menu Bar When I Sign In* | Tabularr's icon appears in the menu bar when you sign in, without opening a window. The server starts when you sign in either way. The menu bar icon's menu has the same switch as a checkmark. Off after an install. |

Quit, from the Tabularr menu or with Command-Q, closes Tabularr and leaves the server running. *Stop Server* in the menu bar icon's menu stops it until you start it again or sign in next time. [The Mac app](../../guides/getting-started/mac-app.md) covers the rest.

<!-- fold What is the menu bar? -->
The menu bar is the strip along the top of a Mac's screen. Its left end has the menus of the frontmost app, and its right end has small icons beside the clock. Tabularr's icon there shows whether the server is running, and its menu opens a window, starts or stops the server, and quits Tabularr.
<!-- /fold -->

### Notifications When a Task Ends

While no Tabularr window is in front, the desktop app shows a notification when a task you started finishes, finishes with errors, or fails, so you hear how a long run ended while you work in another app. A task that nobody started, such as one a schedule, the folder watcher, a trigger from Sonarr or Radarr, or Tabularr itself started, shows a notification only when it brings news you act on, which today is *Check for Updates* finding a new version. When such a task finishes with nothing new, or fails, the desktop app shows no notification, and {page:Settings.Events} and the badges in the top bar say what happened. A browser tab shows no notifications for tasks.

## Title Bar

| Setting | What it does |
|---|---|
| *Title Bar* | Which title bar the window has. *App* puts the minimize, maximize, and close buttons at the right end of Tabularr's top bar, and dragging the top bar's empty space moves the window. Double-clicking that space maximizes the window. *System* keeps the title bar Windows or your Linux desktop draws, above the top bar. *App* is the default after an install. |

With *App*, while a dialog is open, the strip it dims at the top still moves the window, and its minimize, maximize, and close buttons still work, while the top bar's other buttons wait for the dialog to close. The help panel opens below the top bar.

*App* puts the window's own buttons and *Back*, *Forward*, and *Reload* in the top bar, so the bar has less room than it has in a browser. When the search field would get too narrow, the bar's buttons give way one step at a time:

1. The links to pages where nothing waits, such as {page:Staged} with no files, fold into the button with three dots.
2. The links to pages where something waits show only their icons and counts.
3. Every link to a page folds into the button with three dots, which shows the sum of their counts.
4. *Tasks* and *Settings* show only their icons.
5. The logo shows only its mark, and the memory widget only its icon.

Hover over a button to see its name.

The window's frame follows Tabularr's theme, so with *System* a dark theme gets a dark title bar. A page without its own top bar, such as the sign-in page, always shows the system's title bar. On a Mac the window always keeps the title bar macOS draws, with its buttons on the left, so the choice is grayed out there and marked Windows and Linux only.

<!-- fold What is a title bar? -->

The title bar is the strip along the top of a window that you drag to move it, with the buttons that minimize, maximize, and close it. Most programs let the operating system draw it. Some draw their own, so the same strip can hold their own controls and the window gains a little height. *App* does that here, with *Back*, *Forward*, and *Reload* beside the search field.

<!-- /fold -->

## Save

*Save* writes the *Window* and *Title Bar* settings to this computer, and the page then shows what the computer reports back. *Reset Defaults* fills in their defaults, which take effect once you save. Neither button changes a rule or an app. If the desktop app couldn't read this computer's settings, a note says so, and its *Try Again* reads them again.

## Pitfalls

### Open With offers only the software center

On Linux the Open With chooser is your desktop's own, and for a file it doesn't recognize, such as a PGS subtitle, it may only offer the software center. Add the program under [Your Apps](#your-apps) and choose *One of Your Apps* for the rule instead.

### The sign-in switch shows off after Save

The computer couldn't set up starting at sign-in, and the page shows what the computer reports back after *Save*. On Windows, look under Startup in Windows Settings or in Task Manager, where turning Tabularr off unchecks the switch.
