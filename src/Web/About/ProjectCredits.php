<?php

declare(strict_types=1);

namespace App\Web\About;

use App\Core\Utils\NameMark;

/**
 * The open source projects Tabularr is built on, and the ones it learned from.
 *
 * Settings → About lists both, and `tools/export-site-credits.php` writes them to
 * `site/content/credits.json` for the website's home page and About page. Every project here that
 * a package bundles also has an entry in `THIRD-PARTY-NOTICES.txt`, which carries the license
 * texts. `ThirdPartyNoticesTest` holds the two to each other.
 */
final class ProjectCredits
{
    /** The notices file at the root of every install, which Settings → About serves. */
    public const string NOTICES_FILE = 'THIRD-PARTY-NOTICES.txt';

    /** The address Settings → About serves the notices file at, as plain text. */
    public const string NOTICES_URL = '/settings/about/notices';

    /**
     * The projects the app runs on, in the order the About page lists them.
     *
     * @return list<ProjectCredit>
     */
    public static function thanks(): array
    {
        return [
            new ProjectCredit('FFmpeg', 'https://ffmpeg.org', 'GNU LGPL 2.1 or later, GNU GPL in most builds', 'Converts, cuts, and remuxes video and audio, and finds the black screens a split cuts at.', homepage: true),
            new ProjectCredit('MKVToolNix', 'https://mkvtoolnix.download', 'GNU GPL 2.0', 'Edits Matroska tracks, flags, and tags in place, and extracts and merges tracks.', homepage: true),
            new ProjectCredit('MediaInfo', 'https://mediaarea.net/MediaInfo', 'BSD 2-Clause', NameMark::fromStars('Reads the codec, language, and format of every track, which fills the *Media Table*.'), homepage: true),
            new ProjectCredit('FrankenPHP', 'https://frankenphp.dev', 'MIT', 'Runs Tabularr, serves its pages, and keeps its PHP workers warm between requests.', homepage: true),
            new ProjectCredit('PHP', 'https://www.php.net', 'BSD 3-Clause', 'Runs every line of Tabularr\'s own code.', homepage: true),
            new ProjectCredit('Caddy', 'https://caddyserver.com', 'Apache 2.0', 'Serves Tabularr over HTTP and HTTPS from inside FrankenPHP, and compresses its responses.', homepage: true),
            new ProjectCredit('Mercure', 'https://mercure.rocks', 'GNU AGPL 3.0 or later', 'Pushes live updates, such as task progress, to every open tab.', homepage: true),
            new ProjectCredit('SQLite', 'https://sqlite.org', 'Public domain', 'Holds the library index, the settings, and the history in one file.', homepage: true),
            new ProjectCredit('htmx', 'https://htmx.org', 'BSD Zero-Clause', 'Swaps parts of a page in place, so Tabularr answers without reloading.', homepage: true),
            new ProjectCredit('Shaka Player', 'https://github.com/shaka-project/shaka-player', 'Apache 2.0', 'Plays video and audio in the browser.', homepage: true),
            new ProjectCredit('JASSUB and libass', 'https://github.com/ThaUnknown/jassub', 'MIT and ISC', 'Draw ASS and SSA subtitles over the player and in subtitle previews.', homepage: true),
            new ProjectCredit('libbitsub', 'https://github.com/altqx/libbitsub', 'MIT', 'Draws PGS and VobSub image subtitles over the player.'),
            new ProjectCredit('Tauri', 'https://tauri.app', 'MIT or Apache 2.0', 'Builds the optional desktop window.', homepage: true),
            new ProjectCredit('PHP-DI', 'https://php-di.org', 'MIT', 'Wires Tabularr\'s services together.'),
            new ProjectCredit('ForceUTF8', 'https://github.com/neitanod/forceutf8', 'BSD 3-Clause', 'Repairs subtitle text that mixes UTF-8 with older encodings.'),
            new ProjectCredit('Font Awesome Free', 'https://fontawesome.com', 'CC BY 4.0, SIL OFL 1.1, and MIT', 'Draws Tabularr\'s icons.'),
            new ProjectCredit('IBM Plex', 'https://github.com/IBM/plex', 'SIL OFL 1.1', 'Sets Tabularr\'s text and its tables.'),
            new ProjectCredit('Twemoji', 'https://github.com/twitter/twemoji', 'CC BY 4.0', 'Draws the country flags beside track languages.'),
            new ProjectCredit('Liberation, Noto, and DejaVu fonts', 'https://github.com/liberationfonts/liberation-fonts', 'SIL OFL 1.1 and the Bitstream Vera license', 'Draw subtitle previews at the size a player draws them.'),
            new ProjectCredit('7-Zip', 'https://www.7-zip.org', 'GNU LGPL 2.1 or later, with BSD parts', 'Unpacks the media tools a Windows install downloads.'),
            new ProjectCredit('WinSW', 'https://github.com/winsw/winsw', 'MIT', 'Runs Tabularr as a Windows service.'),
            new ProjectCredit('Probable-Wordlists', 'https://github.com/berzerk0/Probable-Wordlists', 'CC BY-SA 4.0', 'Lists the common passwords Tabularr refuses as a new sign-in password.'),
        ];
    }

    /**
     * The projects whose ideas or code shaped a part of the app, in the order the About page
     * lists them.
     *
     * @return list<ProjectCredit>
     */
    public static function inspiredBy(): array
    {
        return [
            new ProjectCredit('Sonarr', 'https://sonarr.tv', 'GNU GPL 3.0', 'Shows how a self-hosted app manages a TV library from a browser tab, and Tabularr follows its lead.'),
            new ProjectCredit('Radarr', 'https://radarr.video', 'GNU GPL 3.0', 'Does for movies what Sonarr does for TV, and Tabularr follows its lead too.'),
            new ProjectCredit('Plex', 'https://www.plex.tv', 'Proprietary', 'Started the media management Tabularr grew from: making each file play better in Plex.'),
            new ProjectCredit('Tdarr', 'https://tdarr.io', 'Proprietary', 'Transcodes and checks the video files of a whole library from a browser tab, with plugins and flows. Tabularr was inspired by Tdarr.'),
            new ProjectCredit('Directory Opus', 'https://www.gpsoft.com.au', 'Commercial', 'Shows how far columns, groups, and filters over a file list can take a library.'),
            new ProjectCredit('ffmpeg-black-split', 'https://github.com/slhck/ffmpeg-black-split', 'MIT', NameMark::fromStars('Cuts a video at its black screens, written by Werner Robitza. The black-screen detection in *Split Multi-Episode Files* is a PHP port of it.')),
            new ProjectCredit('CuMediaExtenders', 'https://github.com/cy-gh/DOpus_CuMediaExtenders', 'CC BY-SA 4.0', 'Shows MediaInfo fields as file list columns in Directory Opus, by cuneytyilmaz.com. It showed what a library looks like with a column for every track fact.'),
            new ProjectCredit('subcleaner', 'https://github.com/KBlixt/subcleaner', 'MIT', NameMark::fromStars('Removes ads from subtitle files, written in Python by KBlixt. *Clean Subtitle Files* began as a PHP port of its scoring and its English regex profile.')),
        ];
    }
}
