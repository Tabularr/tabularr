<?php

declare(strict_types=1);

/**
 * The words in which a name of `UiNameList` is a plain word, which `UiNamesAreMarkedTest` leaves
 * unmarked.
 *
 * Each entry allows one name, or a list of them, and says why the word is no name there. An entry
 * with `sentence` allows its names in each text that holds those words, written as a person reads
 * them, with each mark's name and without the values a view echoes, so a short phrase such as
 * "Start menu" covers every page that names the Windows Start menu. An entry with `page` allows its
 * names on one help page that is about another app, whose controls a page writes plain because they
 * are not Tabularr's, or in one view chosen to read as plain text. An entry that allows
 * nothing fails the test, so the list holds only what still needs it. Mark a name rather than add an
 * entry, and add one only for a word that names no control of Tabularr or of a connected app there,
 * or for a text whose names were chosen to read plain.
 *
 * @return list<array{name: string|list<string>, sentence?: string, page?: string, why: string}>
 */
return [
    [
        'name' => 'Delete',
        'sentence' => 'A Mac calls Backspace its Delete key, so Ctrl+Backspace is Cmd+Delete there.',
        'why' => "Delete is the name of a key on a Mac's keyboard there, not the Delete button of Tabularr.",
    ],
    [
        'name' => 'Episodes',
        'sentence' => "or Sonarr's own way: Manage Episodes on the series in Sonarr",
        'why' => "Manage Episodes is Sonarr's own screen, which the manual writes plain because it is no control of Tabularr's.",
    ],
    [
        'name' => 'Move',
        'sentence' => 'even with the import mode Move and Rename Episodes checked',
        'why' => "Move is an import mode of Sonarr's Manual Import, which the manual writes plain because it is no control of Tabularr's.",
    ],
    [
        'name' => 'Lines',
        'sentence' => 'Lines 2.7 s late, Lines in 3 parts, No sync found, or another alert of the',
        'why' => 'The words are alert labels of the check against the audio, with their figures, which the manual writes plain because no label reads those exact words.',
    ],
    [
        'name' => 'Files',
        'sentence' => 'such as Copy 15 Files or Copy 5 Folders (66 Files)',
        'why' => 'The words show what the button reads for one selection, with its counts, which the manual writes plain because no label reads those exact words.',
    ],
    [
        'name' => 'Files',
        'sentence' => 'such as Move 15 Files or Move 5 Folders (66 Files)',
        'why' => 'The words show what the button reads for one selection, with its counts, which the manual writes plain because no label reads those exact words.',
    ],
    [
        'name' => 'Files',
        'sentence' => 'such as Trash 15 Files or Trash 5 Folders (66 Files)',
        'why' => 'The words show what the button reads for one selection, with its counts, which the manual writes plain because no label reads those exact words.',
    ],
    [
        'name' => 'Server',
        'sentence' => 'kept on each computer that runs Tabularr Desktop, not on the Server.',
        'why' => 'The Server is Tabularr Server, a part of Tabularr, which a text names as it names Tabularr, and not the Server option of a select.',
    ],
    [
        'name' => 'Server',
        'sentence' => 'When this is off, closing the last window stops the Server too',
        'why' => 'The Server is Tabularr Server, a part of Tabularr, which a text names as it names Tabularr, and not the Server option of a select.',
    ],
    [
        'name' => 'Server',
        'sentence' => 'after the Server starts again.',
        'why' => 'The Server is Tabularr Server, a part of Tabularr, which a text names as it names Tabularr, and not the Server option of a select.',
    ],
    [
        'name' => 'Server',
        'sentence' => 'signing in do to the Server.',
        'why' => 'The Server is Tabularr Server, a part of Tabularr, which a text names as it names Tabularr, and not the Server option of a select.',
    ],
    [
        'name' => 'Metacritic',
        'sentence' => 'in the order IMDb, TMDB, Rotten Tomatoes, and Metacritic.',
        'why' => 'Metacritic is the rating site, named beside IMDb and TMDB, and not the Metacritic option of the rating column.',
    ],
    [
        'name' => 'In Plex',
        'sentence' => 'In Plex,',
        'why' => 'The words say where a step happens, in the Plex app, and are not the In Plex option of a select.',
    ],
    [
        'name' => 'Start',
        'sentence' => 'Start menu',
        'why' => 'The Start menu is the menu of Windows, which is no control of Tabularr.',
    ],
    [
        'name' => 'Start',
        'sentence' => 'the Start button',
        'why' => 'The Start button is the button of Windows that opens its Start menu.',
    ],
    [
        'name' => 'Start',
        'sentence' => 'Start search for missing movie',
        'why' => 'The words are a Radarr option written as Radarr writes it, which the names of the help pages do not hold.',
    ],
    [
        'name' => 'Episode',
        'sentence' => 'Episode ordering',
        'why' => 'Episode ordering is a Plex setting written as Plex writes it, which the names of the help pages do not hold.',
    ],
    [
        'name' => 'Episode',
        'sentence' => 'Episode is missing',
        'why' => 'The words are a line the task writes, which names no control.',
    ],
    [
        'name' => 'Wrong',
        'sentence' => 'Wrong title held',
        'why' => 'Wrong title held is the state a row of the report shows, which names no control.',
    ],
    [
        'name' => 'Library',
        'sentence' => 'Library default',
        'why' => 'Library default is a value of the Plex setting Episode ordering, written as Plex writes it.',
    ],
    [
        'name' => 'Library',
        'sentence' => 'own Library folder',
        'why' => 'The Library folder is a folder of macOS, which is no control of Tabularr.',
    ],
    [
        'name' => 'Edit',
        'sentence' => 'Edit metadata',
        'why' => 'Edit metadata is a Jellyfin menu item written as Jellyfin writes it, which the names of the help pages do not hold.',
    ],
    [
        'name' => 'Display',
        'sentence' => 'the order under Display order',
        'why' => 'Display order is the field of Jellyfin\'s metadata editor that sets the order of a series, written as Jellyfin writes it, which no control of Tabularr is.',
    ],
    [
        'name' => ['Security', 'Edit'],
        'sentence' => 'Security tab, then Edit',
        'why' => 'The Security tab and its Edit button belong to the Properties dialog of Windows, which is no part of Tabularr.',
    ],
    [
        'name' => 'Events',
        'sentence' => 'damaged Events section',
        'why' => 'The Events section is a part of an ASS subtitle file, which names no control.',
    ],
    [
        'name' => 'Events',
        'sentence' => 'its Events heading',
        'why' => 'The Events heading is a line of an ASS subtitle file, which names no control.',
    ],
    [
        'name' => 'Delete',
        'sentence' => 'the Delete key',
        'why' => 'The Delete key is a key of the keyboard, which a page writes plain as it writes every key.',
    ],
    [
        'name' => 'Server',
        'sentence' => 'Ubuntu Server',
        'why' => 'Ubuntu Server is the server edition of Ubuntu, which is no control of Tabularr.',
    ],
    [
        'name' => 'Server',
        'sentence' => 'Connect to Server',
        'why' => 'Connect to Server is a menu item of the Finder on a Mac, which is no part of Tabularr.',
    ],
    [
        'name' => 'Yes',
        'sentence' => 'choose Yes when Windows asks',
        'why' => 'The Yes button belongs to the Windows dialog that asks for an administrator\'s consent.',
    ],
    [
        'name' => 'Yes',
        'sentence' => 'Audio Default is Yes',
        'why' => 'Yes is the value a column shows, which names no control.',
    ],
    [
        'name' => 'No',
        'sentence' => 'layout No audio',
        'why' => 'No audio is the layout a line of the report shows, which names no control.',
    ],
    [
        'name' => 'No',
        'sentence' => 'IsStreamable as No',
        'why' => 'No is the value MediaInfo shows for the field, which names no control.',
    ],
    [
        'name' => 'Trash',
        'sentence' => 'Temp, Trash, or Transcode Folder',
        'why' => 'The words shorten the three settings Temp Folder, Trash Folder, and Transcode Folder, so Trash alone names no control.',
    ],
    [
        'name' => 'Folder',
        'sentence' => 'shows Folder.',
        'why' => 'Folder is the value the column shows on a folder\'s row, which names no control.',
    ],
    [
        'name' => ['Remux', 'File', 'Name', 'Folder'],
        'sentence' => 'Remux by File Name, Anime by Folder',
        'why' => 'Remux by File Name and Anime by Folder are names of rules that Tabularr ships, which a person can rename, so a word inside them names no control.',
    ],
    [
        'name' => ['Audio', 'Language'],
        'sentence' => 'Audio › Language',
        'why' => 'The words name the source and the field a column reads, which names no control.',
    ],
    [
        'name' => ['Audio', 'Language', 'Subtitles'],
        'sentence' => 'Anime, Audio, Language, Names, and Subtitles',
        'why' => 'The words list the groups of the preset builder\'s menu, and Anime and Names are no names of the list, so the page writes the list plain rather than mark three of its five names.',
    ],
    [
        'name' => ['Audio', 'Export', 'Find', 'Subtitles'],
        'sentence' => 'Audio, Convert, Export, Find, and Subtitles',
        'why' => 'The words list the categories of Run Task, and Convert is no name of the list, so the page writes the list plain rather than mark four of its five names.',
    ],
    [
        'name' => ['Audio and Subtitles'],
        'sentence' => 'Video Quality, Audio and Subtitles, and Collection Health',
        'why' => 'Audio and Subtitles is the name of a style that Tabularr ships, which a person can rename, so its words name no control.',
    ],
    [
        'name' => 'Subtitle Files',
        'sentence' => 'Video Files, Audio Files, and Subtitle Files',
        'why' => 'Subtitle Files is the name of a filter preset that Tabularr ships, which a person can rename, so its words name no control.',
    ],
    [
        'name' => ['Flags', 'Titles'],
        'sentence' => 'Flags from Titles',
        'why' => 'Flags from Titles is the name of a preset that Tabularr ships, which a person can rename, so its words name no control.',
    ],
    [
        'name' => 'Subtitles',
        'sentence' => 'No English Audio or Subtitles',
        'why' => 'No English Audio or Subtitles is the name of a filter that Tabularr ships, which a person can rename.',
    ],
    [
        'name' => 'Series',
        'sentence' => 'Movies, Series, 4K Video',
        'why' => 'The words are the names of filter templates that Tabularr ships, which a person can rename.',
    ],
    [
        'name' => 'Undetermined',
        'sentence' => 'as Undetermined',
        'why' => 'Undetermined is the language a track without a language tag reads as, a value that names no control.',
    ],
    [
        'name' => 'Undetermined',
        'sentence' => 'and Undetermined subtitles',
        'why' => 'Undetermined is the language a subtitle without a language tag reads as, a value that names no control.',
    ],
    [
        'name' => 'Left unchecked',
        'sentence' => 'Left unchecked',
        'why' => 'The words open a sentence as plain words, though an option of another dialog shows them.',
    ],
    [
        'name' => 'Linux or macOS',
        'sentence' => 'On Linux or macOS',
        'why' => 'The words name the systems the lines run on, though the Command Format option of the trigger wizard shows them.',
    ],
    [
        'name' => 'Removed',
        'sentence' => 'Current or Removed',
        'why' => 'Removed is a value of the Result column, which names no control.',
    ],
    [
        'name' => 'Removed',
        'sentence' => 'and Removed when',
        'why' => 'Removed is a value of the Result column, which names no control.',
    ],
    [
        'name' => 'File',
        'sentence' => 'spreadsheet\'s File menu',
        'why' => 'The File menu belongs to the spreadsheet app, which is no part of Tabularr.',
    ],
    [
        'name' => 'File',
        'sentence' => 'File Type, File Size, and File Modified',
        'why' => 'The words list the columns of a preset, of which only some are names of the list, so the page writes the list plain.',
    ],
    [
        'name' => ['Aired', 'Absolute'],
        'sentence' => 'Aired, DVD, and Absolute orders',
        'why' => 'The words list TheTVDB\'s orders, and DVD is no name of the list because it is written in capitals, so the page writes the list plain.',
    ],
    [
        'name' => 'Absolute',
        'sentence' => 'DVD and Absolute orders',
        'why' => 'The words list TheTVDB\'s orders, and DVD is no name of the list because it is written in capitals, so the page writes the list plain.',
    ],
    [
        'name' => 'All Libraries',
        'sentence' => 'Get Latest from All Libraries',
        'why' => 'Get Latest from All Libraries names a group of tasks that the names of the help pages do not hold, so the page cannot mark it.',
    ],
    [
        'name' => 'Completed',
        'sentence' => 'Completed with errors',
        'why' => 'Completed with errors is the state a run ends in, which names no control.',
    ],
    [
        'name' => ['General', 'License'],
        'sentence' => 'General Public License',
        'why' => 'The GNU Affero General Public License is the name of a license, which is no control of Tabularr.',
    ],
    [
        'name' => 'Warning',
        'sentence' => 'Warning or Danger label',
        'why' => 'Warning and Danger are the labels a dialog shows, which name no control.',
    ],
    [
        'name' => 'Right',
        'sentence' => 'Alt+Right',
        'why' => 'Right is a key of the keyboard, which a page writes plain as it writes every key.',
    ],
    [
        'name' => ['Page Up', 'Page Down', 'End'],
        'sentence' => 'Page Up, Page Down, Home, and End',
        'why' => 'The words are keys of the keyboard, which a page writes plain as it writes every key.',
    ],
    [
        'name' => ['Page Up', 'Page Down'],
        'sentence' => 'Ctrl+Page Up, Ctrl+Page Down',
        'why' => 'The words are keys of the keyboard, which a page writes plain as it writes every key.',
    ],
    [
        'name' => ['Page Up', 'Page Down'],
        'sentence' => 'and Page Up and Page Down by five seconds',
        'why' => 'The words are keys of the keyboard, which a page writes plain as it writes every key.',
    ],
    [
        'name' => 'Back',
        'sentence' => 'browser\'s Back button',
        'why' => 'The Back button belongs to the browser, which is no part of Tabularr.',
    ],
    [
        'name' => 'Title',
        'sentence' => 'Title › Tags',
        'why' => 'The words name the source and the field a rule reads, which names no control.',
    ],
    [
        'name' => 'Forget',
        'sentence' => 'Forget this address',
        'why' => 'Forget this address is a button of the website, which is no part of Tabularr.',
    ],
    [
        'name' => ['All', 'Subtitles'],
        'sentence' => 'All of Subtitles',
        'why' => 'All of Subtitles is the text of a link on the Help page, which a link sets apart already.',
    ],
    [
        'name' => 'Access',
        'sentence' => 'Cloudflare Access',
        'why' => 'Cloudflare Access is the name of a Cloudflare product, which is no control of Tabularr.',
    ],
    [
        'name' => 'Claim',
        'sentence' => 'Claim this install',
        'why' => 'Claim this install is the title of a page, and a page writes a title plain.',
    ],
    [
        'name' => 'Show',
        'sentence' => 'Show legacy agents during library setup',
        'why' => 'Show legacy agents during library setup is a setting of Plex Media Server, which is no part of Tabularr.',
    ],
    [
        'name' => 'Open',
        'sentence' => 'Open in Terminal',
        'why' => 'Open in Terminal is a menu item of Windows, which is no part of Tabularr.',
    ],
    [
        'name' => 'Settings → Subtitles',
        'sentence' => 'In Bazarr, open Settings → Subtitles, find Custom Post-Processing',
        'why' => "Settings → Subtitles there is Bazarr's own page, which the guide writes plain because it is no page of Tabularr's.",
    ],
    [
        'name' => ['Details', 'Support'],
        'page' => 'site/content/guides/getting-started/behind-a-reverse-proxy.md',
        'why' => 'The page walks through Nginx Proxy Manager, whose Details tab and HTTP/2 Support option are no controls of Tabularr.',
    ],
    [
        'name' => ['Run', 'Close', 'Skip', 'Cancel', 'Apply', 'Update', 'Yes', 'Settings', 'System', 'Server', 'Failed', 'Enable'],
        'page' => 'site/content/guides/getting-started/docker-desktop-on-windows.md',
        'why' => 'The page walks through Docker Desktop and Windows, whose buttons and settings are no controls of Tabularr.',
    ],
    [
        'name' => ['Memory', 'Space', 'Server', 'Settings', 'Run', 'Enable'],
        'page' => 'site/content/guides/getting-started/docker-desktop-on-a-mac.md',
        'why' => 'The page walks through Docker Desktop and macOS, whose keys, settings, and output are no controls of Tabularr.',
    ],
    [
        'name' => ['Space', 'Desktop', 'Trash', 'Settings', 'General'],
        'page' => 'site/content/guides/getting-started/homebrew-on-a-mac.md',
        'why' => 'The page walks through macOS, whose keys, folders, and System Settings are no controls of Tabularr.',
    ],
    [
        'name' => ['Open', 'Show', 'Notifications', 'Quit', 'Replace', 'Desktop', 'Trash', 'Settings', 'General'],
        'page' => 'site/content/guides/getting-started/mac-app.md',
        'why' => 'The page walks through macOS and the Mac app\'s own menus, whose items the names of the help pages do not hold, so the page writes them plain.',
    ],
    [
        'name' => ['Custom', 'Create', 'Add', 'Save', 'Refresh', 'Edit', 'Advanced'],
        'page' => 'site/content/guides/monitoring/homarr.md',
        'why' => 'The page walks through Homarr, whose buttons and settings are no controls of Tabularr.',
    ],
    [
        'name' => ['File', 'Check', 'Restart', 'Notifications'],
        'page' => 'site/content/guides/monitoring/home-assistant.md',
        'why' => 'The page walks through Home Assistant, whose buttons and settings are no controls of Tabularr.',
    ],
    [
        'name' => ['General', 'Video'],
        'page' => 'site/content/manual/reference/mediainfo-fields.md',
        'why' => 'General and Video are the kinds of the tracks MediaInfo reports, which the page names as MediaInfo does, and no controls.',
    ],
    [
        'name' => ['General', 'Tags', 'Default'],
        'page' => 'site/content/manual/tasks/file-history.md',
        'why' => 'General, Tags, and Default name the kinds of tracks and the flag that MediaInfo reports, which the page names as MediaInfo does, and no controls.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => 'no place for a TVDB ID',
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => 'a series by its TVDB ID',
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => 'has no TVDB ID',
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => 'its TVDB ID when it has no TMDB match',
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => 'TMDB ID or TVDB ID is that number',
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => 'series by TVDB ID',
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => "Every series' TVDB ID",
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => "each title's TVDB ID",
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => 'the TVDB ID of another film',
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => 'names its TVDB ID',
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => 'The TVDB ID that Sonarr',
        'why' => 'The words name the ID a title has on TVDB, as TMDB ID and IMDb ID name the IDs on TMDB and IMDb, and not the TVDB ID row of the detail panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => "Sonarr knows each series by its TVDB ID",
        'why' => 'The number a series has at TVDB, which the guides name as they name a TMDB ID, and not the TVDB ID row of the media panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => "where Sonarr keeps a series' TVDB ID",
        'why' => 'The number a series has at TVDB, which the guides name as they name a TMDB ID, and not the TVDB ID row of the media panel.',
    ],
    [
        'name' => 'TVDB ID',
        'sentence' => "does not take such a number for a TVDB ID",
        'why' => 'The number a series has at TVDB, which the guides name as they name a TMDB ID, and not the TVDB ID row of the media panel.',
    ],
    [
        'name' => ['Plex Series', 'Plex Movie'],
        'sentence' => 'Tabularr becomes the second source behind Plex Series for TV shows and behind Plex Movie for movies',
        'why' => 'The opening line of the Add to Plex dialog reads as plain text, as its long texts and its steps do, because a dialog with a dozen semibold names did not read.',
    ],
    [
        'name' => 'Replace Address',
        'sentence' => 'Replace Address makes a new secret part at once',
        'why' => 'The description of the address row of the Custom Metadata Provider for Plex section reads as plain text, as the section\'s other rows do, because rows with a dozen semibold names did not read.',
    ],
];
