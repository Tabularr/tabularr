---
title: About
description: About thanks the open source projects Tabularr is built on, credits the metadata sources, names the projects it learned from, and opens the license text of everything an install bundles.
order: 28
where:
  - Settings → About
covers:
  - page:Settings.About
  - src/Web/Views/pages/settings/about.php
  - src/Web/About
  - THIRD-PARTY-NOTICES.txt
help:
  - page:Settings.About
---

There are no settings on this page.

## Thank You

Each row is an open source project Tabularr uses: its name, what it does in Tabularr, and its license. Click the name to open the project's home page.

## Metadata

A row for each metadata source, with the notice and the mark it asks for: TMDB and TVDB. TVDB's row gives its full name, TheTVDB, with a link to TheTVDB.com, because its terms ask for that credit. Their data comes to Tabularr through your own connections to them, and through Sonarr, Radarr, and Plex.

## Inspired By

The projects whose ideas or code shaped part of Tabularr. The black-screen detection in {task:0dd0c39e} is a PHP port of ffmpeg-black-split, and {task:4b48ea81} started as a PHP port of subcleaner. Both notices are included with Tabularr.

## Licenses

The first row is Tabularr's own license, the GNU Affero General Public License, version 3 or later, with the additional terms in its NOTICE file. {page:Settings.Status} names it too, under License.

*Third-Party Notices* opens `THIRD-PARTY-NOTICES.txt`, which every package includes alongside LICENSE and NOTICE. It lists every bundled project with the license text that project's license requires:

- the front-end libraries and fonts
- the PHP packages
- the FrankenPHP runtime, with its Go modules and libraries
- the Windows extras
- the list of common passwords Tabularr refuses
- the desktop window's Rust crates
- the FFmpeg, MKVToolNix, MediaInfo, Tesseract, and dovi_tool that the container image carries

When Tabularr downloads those media tools, or your system installs them, their license files are wherever they are installed.

<!-- fold Where is the file on disk? -->
It is in the folder Tabularr is installed in: `/opt/tabularr` on Linux, `C:\Program Files\Tabularr` on Windows, `/app` in the container, and `Contents/Resources/server` in Tabularr.app on a Mac. The .rpm and Arch packages also put a copy in `/usr/share/licenses/tabularr`.
<!-- /fold -->
