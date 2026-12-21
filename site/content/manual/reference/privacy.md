---
title: Privacy
description: Tabularr sends nothing about you or your library to its makers. This page lists every request it makes by itself, when, and how to turn each one off.
order: 4
covers:
  - src/Updates
  - src/Core/Http
  - src/Web/Services/IconProxyUrls.php
  - src/Tools/Provisioning/ToolDownloadCatalog.php
  - src/Connections/Tmdb
  - src/Connections/Tvdb
  - src/Connections/Plex/WatchHistory/PlexAccountClient.php
  - src/Web/PlexProvider
  - src/MediaTable/OnlinePresets
  - src/Web/Presenters/FeedbackLink.php
  - feedback/src
  - feedback/templates
  - task:67c2f357
help:
  - subject:privacy
---

Tabularr has no account, no analytics, and no crash reports. Your library, your settings, and the history of what you do stay on the machine it runs on.

## The update check

Tabularr asks the website for one small file, `https://tabularr.com/updates.json`, which names the newest release. It and [Online Presets](#online-presets), which is on until you turn it off, are the only requests Tabularr makes to its makers. {page:Help} and the menu under the power button at the top right link to a feedback form on the website, and following that link is a visit by your browser, as [The feedback form](#the-feedback-form) describes.

| Question | Answer |
|---|---|
| What it sends | A request for that file, the same from every install. It includes no version, no account, no operating system, nothing about your library, and no cookie |
| What the website sees | The internet address the request comes from and the time, as any web server does |
| When | Once a day, at the time {page:Settings.SystemSchedules} gives *Check for Updates*, when you choose *Check Now* on {page:Settings.Status}, and when you choose *Install Update* there. On a Linux package, Tabularr's updater asks for it once more before it installs anything, and so does the Tabularr tray icon when it starts the installer for a Windows service. On the Mac app, an *Install Update* that finds a newer release than the one being installed asks for it once more a minute after Tabularr has started on that one |
| What follows | Tabularr checks the file's signature and compares the version in it with its own, on your machine. It downloads nothing until you choose to update |
| A download you choose | Comes from GitHub, which sees the address that asks for it, or on a Linux package with Tabularr's package repository set up, from that repository |

### Turn it off

Turn off *Check for Updates* on {page:Settings.SystemSchedules}, or in {page:Setup}'s *Automation* step. Tabularr then only asks when you choose *Check Now* or start an update.

To stop those as well, set `updates.feed_url` to `off` in `config.json`. No settings page can change that value, so nobody who signs in can turn it back on.

A copy run from source doesn't follow any feed until you give `updates.feed_url` an address.

## Online Presets

[Presets from the website](../media-table/columns.md#presets-from-the-website) are on from the start, and you can turn {setting:ui.online_presets} off on {page:Settings.MediaTable}, on the Features step of {page:Setup}, or in *Templates*. Your browser never asks the website anything. The server Tabularr runs on asks `https://presets.tabularr.com`, and for the list, a preset, and a save no other address.

| Question | Answer |
|---|---|
| When | Once for the list, which comes in up to 20 parts asked for together, and which it keeps for a day, and shows for up to 30 days while the website can't be reached. Once for each preset you preview. Once more when you save one, so the website can count it as a download. When a request for the list fails, Tabularr asks for the list again a minute later at the earliest, when you open *Online* or press *Try Again*. A request for a preset that failed is sent again when you ask again, and a server that can't write to its data folder asks for the list on every visit |
| What it sends | The request and `User-Agent: Tabularr` with the version, the same from every install of that version. No cookie, no account, nothing about your library, your columns, or your settings, and nothing you type in the search. Drawing a preset on your own library, under *Preview*, happens on the server Tabularr runs on and sends nothing |
| What the website sees | This server's internet address and the time, as any web server does. [Website privacy](website-privacy.md#everyone-who-visits) says what it keeps of them |
| The icons of a style | A style preset can use icons, which the preview draws. The server asks `api.iconify.design` and `cdn.jsdelivr.net` for any it doesn't have, as [Search or choose an icon](#what-you-ask-for) does. The request names the icon |
| What is kept here | The list and the cards *Templates* shows of it, for a day, or for up to 30 days while the website can't be reached, and where a preset you saved came from |
| What it does with an answer | It checks presets the same way [*Import*](../media-table/columns.md#import-a-preset) checks a file from someone else, follows no redirects, and gives up past a size or time limit |

Turning {setting:ui.online_presets} off stops these requests and deletes the saved list. Presets you saved stay. The link to a preset's page, and *Rate It*, are a visit by your own browser.

A few requests are your own act, so they are sent with {setting:ui.online_presets} off too, and keep nothing:

- A preset's or a collection's link you paste into *Import* asks for that one preset or collection, and once more when you save it.
- “Send to My Tabularr” on the website asks for the preset or collection you sent, and once more when you save it. While {setting:ui.online_presets} is off, Tabularr asks you before it sends that request, so a link that somebody else made asks nothing by itself.
- “Send to My Tabularr” keeps your Tabularr's address in your browser alone. The website's page opens it, and the website never sees it.
- A newer version of a preset you saved is known from the daily list, so it asks nothing more, and only while {setting:ui.online_presets} is on.
- *Share* sends nothing from the server. Your browser opens the website's form with the preset in the address after a `#`, which no browser sends, and nothing leaves until you press *Send* there.
- *Share a Preset on presets.tabularr.com*, at the bottom of *Templates* in each preset builder, is a link that your browser opens in a new tab, and Tabularr sends nothing with it.

A preset from presets.tabularr.com names its author, as their GitHub name, and its license. Tabularr keeps both with the preset and includes them in its *Export*, in a settings file, and in a copy, also after the author deleted their account there. A preset you made names nobody, and neither does its export.

## What you connect

Each of these starts only after you set it up, and stops when you turn it off.

| Service | What it gets |
|---|---|
| Sonarr, Radarr, Lidarr, Bazarr, Plex, Jellyfin, and Emby | Requests to the addresses you gave, which are usually on your own network |
| Plex sign-in | `plex.tv` and `clients.plex.tv`, while you sign in to Plex from {page:Settings.Connections} |
| Plex's watch history | `plex.tv`, which {task:eaed39c0} and {task:56b77da5} ask who uses your server and who your connection signs in as, with your Plex connection's key. {task:79e7bc1a} asks the same. Nothing about what was watched is sent there |
| Plex's episode orders | `metadata.provider.plex.tv`, which {task:79e7bc1a}'s preview and runs ask which episodes a show has in an order. It gets the IDs of the show and its seasons, the order, your server's ID, and your Plex connection's key. Nothing about your files is sent there |
| TMDB and TVDB | The IDs and names of the titles whose details it looks up, the TVDB IDs of their seasons, the TVDB IDs of episodes it asks TMDB to find, and requests for their images |
| Notification targets | The events you checked, at the address you gave. The request's `User-Agent` names Tabularr's version |

### What Plex can ask for

[Tabularr Metadata Provider](tabularr-metadata-provider.md) is the one part of Tabularr that answers another program without signing in. It is off until you turn it on.

| Question | Answer |
|---|---|
| What Plex sends | One file name of a series or a movie at a time, its title and year, and the name and ID of the Plex server. They stay on your machine |
| What it gets | What Tabularr shows of that series or movie, from every source, and from TVDB only where you gave your own key: titles, dates, summaries, taglines, content ratings, genres, studios, countries, collections, runtimes, the cast, directors, writers, and producers of a series or a movie, season names, and the directors and writers of its episodes. It also gets the address of TMDB's still image of each episode, and Plex downloads that picture from `image.tmdb.org` itself |
| Who can ask | Anyone on a network your settings let in who has the whole address, for a series or a movie whose file name they know |
| What is kept | The name of each Plex that asked, and when it asked last. For seven days, each request: when it came, which Plex sent it, whether it came from the address of a Plex that Tabularr has a connection to, what it asked for, named by the title of the show or the movie and the season and episode number in Tabularr and, for a match, by the name Plex gave, the ID Plex asked by, which is the key Tabularr gave the item without its signature or the GUID Plex sent with a match, and what Tabularr answered. *Recent Requests* on {page:Settings.Metadata} lists them. Of the requests refused because they came too fast, only the first 60 of each minute are kept. No address, token, or request body is kept |

## What you ask for

| Action | Where it goes |
|---|---|
| Download a media tool on Windows | GitHub for FFmpeg, `mediaarea.net` for MediaInfo, and `mkvtoolnix.download` for MKVToolNix |
| Download dovi_tool, on any system | GitHub |
| Download Tesseract's language models, on any system | GitHub, at `raw.githubusercontent.com` |
| Download the speech language model, on any system, when you press its *Install* | GitHub for sherpa-onnx's programs and Silero VAD, and `huggingface.co` for the Whisper model |
| Search or choose an icon | `api.iconify.design` and `cdn.jsdelivr.net`, asked by Tabularr, so they never see your browser |
| *Write Poster Addresses* in {task:7587aec0} | Tabularr asks nothing. Plex and Jellyfin fetch each poster a file names from `image.tmdb.org` or `artworks.thetvdb.com` |
| *Send Feedback* | Your browser opens the form at `tabularr.com/feedback`. Tabularr itself sends nothing |
| Follow a link to another site | Your browser opens that site |

## The feedback form

*Send Feedback* opens a form at `feedback.tabularr.com`, through `tabularr.com/feedback`. Its link carries Tabularr's version, the system, and how Tabularr was installed after a `#`, the part of an address that a browser never sends to a server. The form shows them in a field named Tabularr Details, where you can change or clear them.

| Question | Answer |
|---|---|
| What is sent | The kind and the message, with the reply address and the Tabularr Details field unless you leave those empty. It is only sent when you press the form's button |
| Where it goes | Into the website's own database, as plain text. Only the maintainer of Tabularr reads it, and it is in no mail and none of the website's logs |
| How long it is kept | 12 months after it arrived, and then it is deleted |
| What is kept with it | The time it arrived. Your internet address isn't |
| The reply address | Optional, and used only to reply to the message |
| What the host sees | Each visit, in its access log, with its internet address, its time, the page, and the browser's name, as any web server does |
| The spam limit | Counts the messages from your address for one day, under a scrambled form of the address, which is deleted by the first visit from anyone on a later day |
| A message over a limit | Isn't sent, and the page says so with your text still in the form |

A security problem goes to GitHub's private reporting instead, where it stays private until a fix is out.

## This website

The website, which is tabularr.com, presets.tabularr.com, and feedback.tabularr.com, runs no analytics and loads nothing from other hosts. [Website privacy](website-privacy.md) lists what it keeps of a visitor, of an account on presets.tabularr.com, of a report, and of a message by the feedback form, with its cookies, and for how long.
