<?php

declare(strict_types=1);

use Site\Markdown\NavigationPaths;
use Site\View\Html;
use Site\View\LayoutView;
use Site\View\ProductView;

/**
 * The home page: the hero, the connected services, one group per feature area with its
 * screenshots, what a user shares and the preset website it is shared on, the ways to extend
 * Tabularr, the open source projects it is built with, and the download call.
 *
 * The timeline under How it began is the website's one telling of where Tabularr came from, which
 * the About page links to by its `how-it-began` id. It names no person and carries no byline.
 *
 * The headline keeps each sentence on one line, so a narrow screen breaks it only between them.
 * The number of fields under "Columns from every source" is held to the column catalog by
 * `SiteHomeFieldCountTest`.
 *
 * @var ProductView $view
 */
$shots    = $view->shots;
$releases = $view->releases;
?>
<section class="hero">
    <div class="wrap">
        <span class="eyebrow"><span aria-hidden="true">&#9679;</span> Tabularr <?= Html::e($releases->label) ?> - <?= Html::e(LayoutView::DESCRIPTOR) ?></span>
        <h1><span>Every file.</span> <span>Every track.</span><br><span>Every source.</span> <em>One table.</em></h1>
        <p class="lead">Tabularr reads the MediaInfo of every track in your files and the data from your media apps, and puts it all at your fingertips.</p>
        <div class="ctas">
            <a class="btn primary" href="/download">Download Tabularr</a>
            <a class="btn" href="/guides">Read the guides</a>
        </div>
        <div class="meta">Free, open source, and self-hosted. Runs in your browser, or as a <a href="#desktop">desktop app</a> on Windows, Linux, and macOS.</div>
        <?= $shots->frameHtml('hero', 'The Media Table showing an anime library grouped by show and season, with a bar under each file size and audio languages as flags') ?>
    </div>
</section>

<section class="logos">
    <div class="wrap">
        <span>Works with</span>
<?php foreach (ProductView::LOGOS as $logo => $name): ?>
        <?= ProductView::logoHtml($logo, $name) ?>
<?php endforeach; ?>
    </div>
</section>

<div class="wrap">
    <section class="group">
        <div class="group-head">
            <div class="kicker">Your table</div>
            <h2>Shape the table around what you care about</h2>
            <p>Choose the columns, filter by anything in the file, and style cells by their values. Each one saves as a preset you switch in one click.</p>
        </div>
        <div class="row-trio">
            <div class="feat top"><div class="feat-text"><h3>Columns from every source</h3><p>Pick from more than 700 distinct fields across the file, its tracks, and every connected service, and set each column's order and width.</p></div><?= $shots->frameHtml('column-builder', 'The Column Preset Builder', 'zoom') ?></div>
            <div class="feat top"><div class="feat-text"><h3>Filters on anything</h3><p>Combine conditions from any source. Here <code>@video</code> keeps only video files, because it stands for every video file extension, and two more conditions ask for Japanese first audio and English second.</p></div><?= $shots->frameHtml('filter-builder', 'The Filter Preset Builder with three conditions: a file extension of @video, Japanese first audio, and English second audio, with the column picker of the last condition open on the columns grouped by source', 'zoom') ?></div>
            <div class="feat top"><div class="feat-text"><h3>Styles that stand out</h3><p>Color, mark, or flag a cell by its value, or let a style draw it for you:</p><ul class="feat-list"><li>Bars and meters for sizes and scores</li><li>Stars for ratings</li><li>Flags for languages and countries</li><li>Colors on a scale from low to high</li></ul></div><?= $shots->frameHtml('style-builder', 'The right side of the Style Preset Builder on the Tabularr Default preset, with the value each style looks for, when it applies, the style, and a preview of each') ?></div>
        </div>
    </section>

    <section class="group">
        <div class="group-head">
            <h2>The same table in four ways</h2>
            <p>A view lays out the files of your libraries flat, by folder, as a tree, or as posters, with one poster for each title. <a href="/manual/media-table/views">How the views work</a></p>
        </div>
        <div class="views-shots">
            <figure><?= $shots->frameHtml('table-flat', 'The Media Table in Flat view') ?><figcaption><b>Flat</b> lists every file</figcaption></figure>
            <figure><?= $shots->frameHtml('table-folder', 'The Media Table in Folder view') ?><figcaption><b>Folder</b> groups the files under their folders</figcaption></figure>
            <figure><?= $shots->frameHtml('table-tree', 'The Media Table in Tree view') ?><figcaption><b>Tree</b> opens a library one folder at a time</figcaption></figure>
            <figure><?= $shots->frameHtml('table-posters', 'The Media Table in Posters view') ?><figcaption><b>Posters</b> shows a card for each movie, series, and album</figcaption></figure>
        </div>
    </section>

    <section class="group">
        <div class="group-head">
            <div class="kicker">Every track</div>
            <h2>What is inside every file, in the table</h2>
            <p>Tabularr reads the MediaInfo of each file once, when a scan finds it, and keeps what it says about every audio, video, and subtitle track. After that, you can sort and filter your whole library without Tabularr reading a single file again.</p>
        </div>
        <div class="row-split">
            <div class="copy">
                <h3>A column for each fact of a track</h3>
                <p>Each fact about a track, such as its codec, language, channels, or flags, can be a column beside the file, with a value for every track the file holds. Every new install starts with the Media Tracks column preset, which holds these columns.</p>
                <ul>
                    <li>Filter the whole library for the files that have no English subtitles</li>
                    <li>Filter for the files that play the wrong audio first, such as English before Japanese in an anime</li>
                    <li>Select what a filter finds across a whole season, and manage its tracks in Edit Tracks</li>
                </ul>
                <p><a href="/manual/media-table/columns#sources-and-fields">The columns of a file's tracks</a></p>
            </div>
            <?= $shots->frameHtml('track-columns', 'The Media Table on a library of movies with the Media Tracks column preset, showing the format, channels, language, and default and forced flags of each audio track, and the title, format, and language of each subtitle track, in each file') ?>
        </div>
    </section>

    <section class="group">
        <div class="group-head">
            <div class="kicker caps">Statistics</div>
            <h2>Your whole library at a glance</h2>
            <p>Open Explore Library on any library for its numbers, its languages, and how it grew.</p>
        </div>
        <figure class="annot">
            <?= $shots->frameHtml('stats-overview', 'The library statistics drawer') ?>
            <div class="note up at-totals"><span class="line"></span><span class="pin"></span><div class="call"><b>Totals</b>Titles, files, and size on disk</div></div>
            <div class="note up at-recent"><span class="line"></span><span class="pin"></span><div class="call"><b>Recently added</b>A shelf of the newest titles, one click to each</div></div>
            <div class="note down at-history"><span class="line"></span><span class="pin"></span><div class="call"><b>Added over time</b>Titles, files, or storage by week, month, or year</div></div>
            <div class="note down at-quality"><span class="line"></span><span class="pin"></span><div class="call"><b>Resolution and codec</b>How much of the library is 4K, 1080p, or HEVC</div></div>
            <div class="note down at-languages"><span class="line"></span><span class="pin"></span><span class="pin second"></span><div class="call"><b>Languages</b>Every audio and subtitle language and its share</div></div>
        </figure>
        <div class="row-split flip">
            <div class="copy">
                <h3>The library over time</h3>
                <p>A chart of the titles, files, or storage in your library by the date each was added, with a list of the busiest months beside it.</p>
            </div>
            <?= $shots->frameHtml('stats-history', 'The library history chart') ?>
        </div>
    </section>

    <section class="group">
        <div class="group-head">
            <div class="kicker caps">Tasks</div>
            <h2>Tasks you check before they run</h2>
            <p>Run a task on any file, folder, or library. Look at the dry run, then let it write, and approve what it made before it replaces anything, if you want that step too. Most tasks are fast, because they work from what Tabularr already holds in its database, such as the tracks a scan read from each file, instead of reading every file again.</p>
        </div>
        <div class="row-split">
            <div class="copy">
                <h3>Check what a task made</h3>
                <p>The task monitor lists every file a run touched and what it did. A split waits in Staged Files with each part named and timed, until you accept it or move a cut.</p>
                <ul>
                    <li>Every run keeps its options and its file list</li>
                    <li>Details and full paths show each part and where it starts</li>
                    <li>Open the log of any run later</li>
                </ul>
            </div>
            <?= $shots->frameHtml('monitor-split', 'The task monitor of a Split Multi-Episode Files run over Seinfeld, with each file of two episodes split into two parts that wait in Staged Files') ?>
        </div>
        <div class="row-split flip">
            <div class="copy">
                <h3>Every task in one picker</h3>
                <p>Run Task opens every task Tabularr has, grouped by what it does, with a search box and a line on what each one changes.</p>
                <ul>
                    <li>Audio, Check, Connections, Convert, Edit, Export, and Find</li>
                    <li>Fix, Manage, Metadata, Rename, Subtitles, and System</li>
                    <li>Pin the ones you use to the right-click menu</li>
                </ul>
            </div>
            <?= $shots->frameHtml('task-picker', 'The Run Task picker with every task grouped by kind') ?>
        </div>
        <div class="row-split">
            <div class="copy">
                <h3>Files in use are left alone</h3>
                <p>With Skip Files in Use on, a task skips a file that another program is still writing, converting, or playing, and picks it up on a later run. Each check has its own switch in the settings.</p>
                <p>A task also waits while another Tabularr task is changing the same file, and works on it once that task is done.</p>
                <ul>
                    <li>A copy still arriving, told by its modified time and a read of its last second</li>
                    <li>Files that Tdarr, Unmanic, or FileFlows are converting or have queued</li>
                    <li>Videos playing in Plex, Jellyfin, or Emby, even paused</li>
                </ul>
            </div>
            <?= $shots->frameHtml('file-use-checks', 'The File Use Checks section of the Tasks settings, with a switch for each check') ?>
        </div>
        <div class="row-pair">
            <div class="feat"><?= $shots->frameHtml('ctx-runtask', 'The right-click menu with Run Task open') ?><h3>Run a task from any row</h3><p>Right-click a file, a season, or a whole show, and your pinned tasks are one step away.</p></div>
            <div class="feat"><?= $shots->frameHtml('staged', 'The Staged Files page with the outputs of five tasks waiting') ?><h3>Staged before it lands</h3><p>Set Finished Output to Always Wait, and a modified file waits on Staged Files, where you preview the changes, until you accept or reject it.</p></div>
        </div>
        <div class="row-pair">
            <div class="feat"><?= $shots->frameHtml('edit-tracks', 'The Edit Tracks dialog') ?><h3>Edit Tracks</h3><p>Reorder, rename, flag, and remove audio and subtitle tracks across a whole season, with presets for the rules you repeat.</p></div>
            <div class="feat"><?= $shots->frameHtml('subtitles', 'The Edit Subtitles dialog with embedded and external subtitles in four languages, and the preview of one subtitle beside its video in the player') ?><h3>Edit Subtitles</h3><p>See every embedded and external subtitle beside its video, then label, clean, or fix them. Nothing is written until you apply an action.</p></div>
        </div>
        <div class="row-pair">
            <div class="feat"><?= $shots->frameHtml('task-presets', 'The Task Presets settings page') ?><h3>Presets, schedules, and triggers</h3><p>Save a task's options as a preset and run it on a schedule or when Sonarr or Radarr imports a file.</p></div>
            <div class="feat"><?= $shots->frameHtml('file-history', 'The File History dialog of an episode that a task renamed') ?><h3>Every version of a file</h3><p>File History lists each version of a file and each time it was moved or renamed, newest first, with the task that did it.</p></div>
        </div>
    </section>
</div>

<section class="readonly group">
    <div class="wrap row-split">
        <div class="copy">
            <span class="badge-gold">New installs start here</span>
            <h3>Read only until you say so</h3>
            <p>A new install changes nothing in your library. Scans, metadata, playback, tags, and media-server updates all work, and every task that would write a file waits.</p>
            <p>Switch Library Access to Read and Write when you are ready, for the whole install or for one library.</p>
        </div>
        <?= $shots->frameHtml('library-access', 'The Safety section with Library Access set to Read Only') ?>
    </div>
</section>

<div class="wrap">
    <section class="group">
        <div class="group-head">
            <div class="kicker">Sources</div>
            <h2>Every source, on the same row</h2>
            <p>Tabularr reads the data from your media managers, your media servers, TMDB, and TVDB, so any of it can be a column beside the file's own tracks.</p>
        </div>
        <div class="row-split">
            <div class="copy">
                <h3>Columns from your other apps</h3>
                <p>Any field that Sonarr, Radarr, or your media server holds can be a column beside each file, to sort and filter like the file's own. One table holds them all, so a filter or a sort can use two apps at once.</p>
                <ul>
                    <li>Sort by Sonarr's Custom Format Score</li>
                    <li>Filter by Sonarr and Plex together, such as a quality profile and an audience rating</li>
                    <li>Filter by Sonarr and TMDB together, such as a network and a TMDB rating</li>
                </ul>
            </div>
            <?= $shots->frameHtml('sources-table', 'The Media Table with columns from Sonarr and Plex, each named after its app') ?>
        </div>
        <div class="row-pair">
            <div class="feat"><?= $shots->frameHtml('detail-sources', "The media panel's Sources tab") ?><h3>One title, every source</h3><p>The media panel shows what each service says about a title and where they differ, with a link to open it there.</p></div>
            <div class="feat"><?= $shots->frameHtml('detail-tracks', "The media panel's Tracks tab") ?><h3>Every track in the file</h3><p>Codecs, languages, flags, and cue counts for each track, read from the file itself, one click from Edit Tracks.</p></div>
        </div>
    </section>

    <section class="group">
        <div class="group-head">
            <div class="kicker caps">Auto Tagging</div>
            <h2>Sync tags to your apps automatically</h2>
            <p>An Auto Tagging rule tags titles by anything the table filters on, the file name and every track included, and sends the tags to Sonarr, Radarr, Lidarr, Plex, Jellyfin, and Emby.</p>
        </div>
        <div class="row-split">
            <div class="copy">
                <h3>A rule, then a preview</h3>
                <p>Write the conditions as a filter, see the titles the rule would tag, then save it. A title a scan finds gets its tags when the scan ends, and a tag that Sonarr's own rule adds is left to that rule.</p>
                <ul>
                    <li>Tag every remux by its file name</li>
                    <li>Tag Dolby Vision from the video track</li>
                    <li>Tag a series that has no English subtitles</li>
                </ul>
                <p><a href="/manual/settings/title-tags#auto-tagging">How Auto Tagging works</a></p>
            </div>
            <?= $shots->frameHtml('auto-tagging', 'An Auto Tagging rule that tags 4K titles by file name, with the titles its preview matches') ?>
        </div>
    </section>

    <section class="group">
        <div class="group-head">
            <div class="kicker caps">Metadata</div>
            <h2>Titles and episodes matched across your sources</h2>
            <p>Tabularr matches each title to TVDB, TMDB, Plex, Jellyfin, and Emby. When two of them number the episodes of a series differently, it shows where they differ and can convert one order to the other.</p>
        </div>
        <div class="row-split">
            <div class="copy">
                <h3>You decide the close calls</h3>
                <p>When more than one title could be the right match, Metadata Matches lists the candidates side by side, with how close each one is, and waits for you to choose.</p>
                <ul>
                    <li>Title Matching, Episode Matching, and Media Server Matching, each a step of its own</li>
                    <li>Title: No Match lists the titles Tabularr could not match by itself, with their close candidates where a search found some</li>
                </ul>
            </div>
            <?= $shots->frameHtml('review-matches', 'Metadata Matches with a series in a folder named The Office, which Tabularr could not match by itself, beside its three close candidates on TMDB for you to choose from, and what the score of the first candidate is made of') ?>
        </div>
        <div class="row-pair">
            <div class="feat"><?= $shots->frameHtml('episode-orders', 'The Episode Matching card of Slam Dunk under Episode: No Match (Wrong Order), an anime whose sources number its episodes differently, with how many of its files each TMDB order has at the same episode number and whether Plex offers it') ?><h3>Episode orders side by side</h3><p>Episode Matching on the Metadata Matches page lists each series whose sources number its episodes differently, and how many of its files each order has at the same episode number.</p></div>
            <div class="feat"><?= $shots->frameHtml('compare-episodes', 'Compare Episodes for Batman: The Brave and the Bold, with each file beside its episode in TMDB Aired, and the three files that TMDB Aired has at a different episode number marked among the rest') ?><h3>Compare the episodes in an order</h3><p>Compare Episodes lists each file of a series beside the episode Tabularr matched it to in the order you choose, so you see which files have another episode number in it before you change anything. <a href="/guides/connections/plex-after-thetvdb">Plex after TVDB</a></p></div>
        </div>
        <div class="row-split">
            <div class="copy">
                <h3>Set the episode order in Plex</h3>
                <p>Set Episode Order in Media Servers lists each episode file beside the episode Plex shows for it now and the one it will show in the order you choose, so you see what changes before Plex does. No file on your disks changes.</p>
                <ul>
                    <li>Open it from an order's name on a series' Episode Matching card</li>
                    <li>Each file says whether it stays right, becomes right, or becomes wrong</li>
                    <li>It says when watch history would move to another episode</li>
                    <li>Plex sets the order only once Allow Setting Episode Orders is on for its connection</li>
                </ul>
            </div>
            <?= $shots->frameHtml('set-episode-order', 'Set Episode Order in Plex for Slam Dunk, with each file beside the episode Plex shows now in TMDB\'s Netflix order and the one it will show in TMDB\'s Saga Española order, which makes 89 files right and none wrong') ?>
        </div>
        <div class="row-split flip wide-copy">
            <div class="copy">
                <h3>Names for the episodes Plex cannot match</h3>
                <p>The <a href="/guides/connections/tabularr-metadata-provider">Tabularr Metadata Provider</a> is a custom metadata provider for Plex, for TV shows and for movies. When Plex cannot match an episode, Plex asks Tabularr after Plex Series, and the episode gets its name, its date, and its summary. Plex keeps everything it already has. Plex calls custom metadata providers experimental. <a href="/guides/connections/tabularr-metadata-provider">Fill in what Plex cannot match</a></p>
                <ul>
                    <li>Turn on the Tabularr Metadata Provider in the Custom Metadata Provider for Plex section of <?= Html::e(NavigationPaths::of('Settings', 'Metadata')) ?>, which shows once Show Advanced is on</li>
                    <li>The Add to Plex button adds it to the Plex libraries you check</li>
                    <li>Plex Series, or Plex Movie for movies, stays the primary provider, so it still decides which episode or movie a file is</li>
                    <li>To go back, choose Plex Series or Plex Movie again as the library's agent in Plex</li>
                </ul>
            </div>
            <?= $shots->frameHtml('plex-provider-host', 'The Custom Metadata Provider for Plex section of the Metadata settings, with the Tabularr Metadata Provider turned on, its address, and the Add to Plex button') ?>
        </div>
    </section>

    <section class="group">
        <div class="group-head">
            <div class="kicker caps">New Subtitles</div>
            <h2>Every new subtitle read against its video when&nbsp;it&nbsp;arrives</h2>
            <p>New Subtitles lists each subtitle that a scan, Bazarr, or an upload adds to your library, and reads it against its video, so you know which ones need a look before anyone watches them.</p>
        </div>
        <div class="row-pair">
            <div class="feat"><?= $shots->frameHtml('new-subtitles', 'New Subtitles with the nine new English subtitles of a season, each checked against the speech in its video, four of them with a green check, and alerts for one whose lines start 2.2 seconds late, one whose lines start 1.7 seconds early, one that reads as French, one that ends 44 seconds after its video, and one with advertisements and text errors') ?><h3>What asks for a look</h3><p>A green check says nothing needs a look. An alert names what Tabularr found, and pressing it opens the step of Edit Subtitles that fixes it:</p><ul class="feat-list feat-list-spaced"><li>Lines that start before or after the speech</li><li>Advertisements, such as a subtitle site's address</li><li>Text errors, such as characters that a wrong encoding broke</li><li>Text in another language than the subtitle's name says</li><li>A last line that ends long after the video does</li></ul></div>
            <div class="feat"><?= $shots->frameHtml('subtitle-fix', 'Fix in Edit Subtitles, with six music notes that a wrong encoding broke repaired, each line beside its fixed text') ?><h3>Repaired in one step</h3><p>Fix shows each line beside what it becomes before anything is written, here with the broken music notes repaired. <a href="/manual/media-table/new-subtitles">How New Subtitles works</a></p></div>
        </div>
        <div class="row-split">
            <div class="copy">
                <h3>Sync a subtitle to the audio</h3>
                <p>Sync to Audio in Edit Subtitles compares when people speak in the video with when each line of the subtitle shows, and finds where the lines belong. It needs no speech recognition, and nothing is written until you click Sync.</p>
                <ul>
                    <li>Moves every line by the same time, or each part on its own after a cut or an ad break</li>
                    <li>Tries the speed changes that a subtitle timed for another copy needs, such as 25 to 23.976 fps</li>
                    <li>Shows where people speak, where the lines are now, and where the sync puts them</li>
                    <li>Keeps the original subtitle in the trash once the synced one replaces it</li>
                </ul>
            </div>
            <?= $shots->frameHtml('sync-to-audio', 'Sync to Audio in Edit Subtitles for the pilot of The Office, whose lines start 22.2 seconds after the speech, with rows for the speech and for the lines before and after the sync, which moves every line 22.2 seconds earlier') ?>
        </div>
    </section>

    <section class="group">
        <div class="group-head">
            <div class="kicker">Make it yours</div>
            <h2>Built for sharing what you make</h2>
            <p>The tools to view your library's data are all there. The presets, filters, and tasks you build for your own uses can be shared with anyone else who runs Tabularr.</p>
        </div>
        <div class="row-split">
            <div class="copy">
                <h3>Shareable presets</h3>
                <p>Export a column, filter, style, or Edit Tracks preset to a JSON file, and import one that someone else made. The Share feature takes a saved preset to the preset website, where other people can find it.</p>
            </div>
            <?= $shots->frameHtml('share-preset-menu', "The Filter Preset Builder's preset menu, with Export, Import, and Share", 'zoom') ?>
        </div>
        <div class="row-split flip">
            <div class="copy">
                <h3>Presets from other people</h3>
                <p>Templates… in the menu beside Preset in a preset builder opens the preset browser. Each preset shows what it holds before Import saves it as your own.</p>
                <ul>
                    <li>The Included tab holds the templates that come with Tabularr</li>
                    <li>The Online tab lists the presets that people share on the preset website</li>
                </ul>
            </div>
            <?= $shots->frameHtml('template-browser', 'The preset browser of the Style Preset Builder on its Included tab, with the Packs category of the style templates that come with Tabularr') ?>
        </div>
<?php if ($view->presets !== null): ?>
        <div class="share-site">
            <p>People share their column, filter, and style presets and their tag sets on the preset website, which shows each one on a made-up library before you import it.</p>
            <a class="btn" href="<?= Html::e($view->presets->presets('/')) ?>">Browse the shared presets</a>
        </div>
<?php endif; ?>
    </section>

    <section class="group">
        <div class="group-head">
            <div class="kicker">Extend it</div>
            <h2>Easily extend Tabularr</h2>
        </div>
        <div class="boxes share">
            <div class="home-box"><h3>Tasks of your own</h3><p>A script task is one PHP file in the tasks folder, and it runs like a built-in task. <a href="/guides/scripts/writing-a-script-task">Write a script task</a></p></div>
            <div class="home-box"><h3>An API for your tools</h3><p>The versioned REST API, with scoped tokens, starts tasks and follows their runs from your own scripts. <a href="/api">Read the API</a></p></div>
        </div>
    </section>
</div>

<div class="wrap">
    <section class="group">
<?php require __DIR__ . '/desktop.php'; ?>
    </section>
</div>

<div class="wrap">
    <section class="group">
        <div class="group-head">
            <div class="kicker">And more</div>
            <h2>Built to last with your library</h2>
        </div>
        <div class="boxes">
            <div class="home-box"><h3>Durable identity</h3><p>A missing drive or a renamed folder never deletes a title or a file record.</p></div>
            <div class="home-box"><h3>Trash, not deletion</h3><p>Replaced and removed files go to the trash first, and a restore puts them back.</p></div>
            <div class="home-box"><h3>Database backups</h3><p>Back up the database on a schedule, keep the last few, and restore any of them in place.</p></div>
        </div>
    </section>

    <section class="group" id="how-it-began">
        <div class="group-head">
            <div class="kicker">How it began</div>
            <h2>It started one file at a time</h2>
            <p>Every step below solved what the step before it could not, and each one left something behind in Tabularr.</p>
        </div>
        <ol class="story">
            <li><div class="when">Before 2018</div><h3>Desktop tools</h3><p>MKVToolNix, HandBrake, and other GUI tools fixed one file at a time, by hand.</p></li>
            <li><div class="when">2020</div><h3>Bash scripts</h3><p>Batch scripting began, though each fix was still a command typed by hand, with the path pasted in.</p></li>
            <li><div class="when">2023</div><h3>PHP scripts</h3><p>Scripts cached the MediaInfo output in JSON files, which made larger batches and clearer console output possible.</p></li>
            <li><div class="when">2024</div><h3>SQLite database</h3><p>JSON data moved to SQLite, and any question became a quick query, such as every episode with Japanese audio and no English subtitles.</p></li>
            <li><div class="when">2026</div><h3>Tabularr</h3><p>A table with columns you choose and data from every source made a whole library easy to manage.</p></li>
        </ol>
    </section>

    <section class="group">
        <div class="group-head"><h2>Questions</h2></div>
        <div class="faq">
            <details open><summary>Does it replace Sonarr or Plex?</summary><p>No. Tabularr runs beside them, reads what they know, and manages the files once they are in your library.</p></details>
            <details><summary>Will it change my files without asking?</summary><p>No. A new installation starts read only and changes nothing until you switch Library Access to Read and Write. After that, only a task you start, or a schedule or trigger you set up, writes to a file.</p></details>
            <details><summary>Where does my data live?</summary><p>In one data folder on your machine, which holds the database, the settings, and the backups. It needs no online account.</p></details>
            <details><summary>Can I script it?</summary><p>Yes, through the versioned REST API with scoped tokens.</p></details>
        </div>
    </section>

    <section class="group built-with" aria-labelledby="built-with-title">
        <h2 id="built-with-title">Built with open source</h2>
        <p>Tabularr relies on the work of these projects, and we are grateful to everyone who builds and maintains them.</p>
        <ul class="built-with-names">
<?php foreach ($view->credits->homepage() as $credit): ?>
            <li><a href="<?= Html::e($credit['url']) ?>" rel="noopener"><?= Html::e($credit['name']) ?></a></li>
<?php endforeach; ?>
        </ul>
        <p class="built-with-more"><a href="/about#thanks">Every project we thank, with its license</a></p>
    </section>
</div>

<section class="download">
    <div class="wrap">
        <h2>Download Tabularr</h2>
        <p class="sub">Version <?= Html::e($releases->label) ?>. Each one opens in your browser on port 7676.</p>
        <div class="plats">
<?php foreach ($releases->platforms as $platform): ?>
<?php $guide = $view->guideUrl($platform); ?>
            <div class="plat"><b><?= Html::e($platform->name) ?></b><span><?= Html::e($platform->band) ?></span><div class="acts">
                <a class="btn primary" href="/download#<?= Html::e($platform->id) ?>"><?= Html::e($platform->id === 'docker' ? 'Image' : 'Download') ?></a>
<?php if ($guide !== null): ?>
                <a href="<?= Html::e($guide) ?>">Install guide</a>
<?php endif; ?>
            </div></div>
<?php endforeach; ?>
        </div>
    </div>
</section>
