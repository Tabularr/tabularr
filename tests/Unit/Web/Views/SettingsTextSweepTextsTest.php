<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Pins the Settings texts that the sweep of 2026-12-03 found untrue, cut short, or written two
 * ways, so a later edit cannot bring the old sentence back.
 *
 * Each case names the view that holds the text, a sentence it says now, and the words of the old
 * sentence that misled a newcomer. The view's source is read with its white space folded to
 * single spaces and each name a view marks through `OptionName::html()` written as the name, so
 * a sentence that wraps across lines in the markup still matches. The last test holds every
 * Settings view to the rule that a link to a page is followed by the word page, so the reader
 * knows that the path names a page.
 */
final class SettingsTextSweepTextsTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/';

    /** A link to a page, or a Settings path written as a name, that the word page does not follow. */
    private const string PAGE_LINK_WITHOUT_PAGE = '/(?:AppLink::html\((?:SettingsDestination|AppDestination)::\w+(?:(?!label:)[^?])*|OptionName::html\(SettingsPath::\w+->value\)\s*)\?>(?!\s*page\b)/';

    /** @return iterable<string, array{string, string, string}> */
    public static function texts(): iterable
    {
        yield 'Claim: a column resized by hand keeps its width with the switch off too, and an Auto column stops at its maxim' => [
            'partials/settings/media-table/section-appearance.php',
            'When the table opens, the columns set to Auto or Fit Content fit the first rows, an Auto column up to its maximum width, and when a folder opens in Tree View, they widen to fit its files. This makes the table open a little more slowly. When this is off, each column opens at the width its column preset sets, and a column you resized by hand keeps that width until the page reloads, you choose another column preset, or the column preset\'s own width for that column changes.',
            'When the table opens, columns set to Auto or Fit Content fit the first rows, and when a folder opens in the Tree View, they widen to fit its files. This makes opening a little slower. Off opens every column at the width its column preset sets.',
        ];
        yield 'Names the Table Options menu as a menu; the second sentence said the first one again' => [
            'partials/settings/media-table/section-appearance.php',
            'The same switch is in the Table Options menu while Folder View shows.',
            'The switch is also in the Table Options while Folder View shows.',
        ];
        yield 'Leads with the effect and says what the size is of, instead of a fragment that opens with How' => [
            'partials/settings/media-table/section-appearance.php',
            'Posters View of the Media Table page draws each title\'s poster at this size.',
            'How large Posters View of the Media Table draws each title\'s poster.',
        ];
        yield 'An arrow is kept for navigation paths, the text was a fragment that opened with Whether, and it did not name t' => [
            'partials/settings/media-table/section-defaults.php',
            'The media table sorts by Default Sort Field in this direction. Ascending puts A before Z and the oldest date first, and Descending puts Z before A and the newest date first.',
            'Whether the default sort is ascending (A → Z, oldest → newest) or descending.',
        ];
        yield 'The Filters menu of the Media Table page names this choice No Preset, so the default names it the same way' => [
            'partials/settings/media-table/section-defaults.php',
            '["value" => "__none__", "label" => "No Preset", "optClass" => "combobox-option--sentinel"]];',
            '["value" => "__none__", "label" => "Show All", "optClass" => "combobox-option--sentinel"]];',
        ];
        yield 'The Filters menu of the Media Table page names this choice No Preset, so the default names it the same way (2)' => [
            'partials/settings/media-table/section-defaults.php',
            '\'No Preset\' => \'applies no filter preset.\',',
            '\'Show All\' => \'applies no filter preset.\',',
        ];
        yield 'Whole sentence: "When off" lacked its subject' => [
            'partials/settings/media-table/section-navigation.php',
            'When this is off, selecting a library switches to it and closes the menu.',
            'When off, selecting a library switches to it and closes the menu.',
        ];
        yield 'Whole sentence with its article, and Tree View named as the other rows name it' => [
            'partials/settings/media-table/section-navigation.php',
            'Double-clicking a folder row in Tree View opens that folder as the top of the tree. When this is off, a double-click expands or collapses the folder instead.',
            'Double-clicking a folder row in the Tree View navigates into that folder and makes it the new root. When off, double-click expands or collapses the folder instead.',
        ];
        yield 'Tree View named as the other rows name it' => [
            'partials/settings/media-table/section-navigation.php',
            'Going to a title folder in Tree View also opens',
            'Going to a title folder in the Tree View also opens',
        ];
        yield 'A fragment became a sentence that leads with the effect, names the path bar as the other rows do, and says wha' => [
            'partials/settings/media-table/section-navigation.php',
            'The path bar remembers this many of the folders you visited last, and a new folder pushes out the oldest one.',
            'Maximum number of recently visited folder paths to remember in the path navigation bar.',
        ];
        yield 'A fragment became a sentence that leads with the effect, names the path bar as the other rows do, and says wha (2)' => [
            'partials/settings/media-table/section-navigation.php',
            'The path bar holds at most this many favorite folders, and it refuses a new favorite once that many are pinned.',
            'Maximum number of paths that can be pinned as favorites in the path navigation bar.',
        ];
        yield 'The page is called Media Table, and the text said the Media page' => [
            'partials/settings/media-table/section-filters.php',
            'looks only in the library and the folder that the Media Table page shows now.',
            'looks only in the library and the folder that the Media page shows now.',
        ];
        yield 'Leads with the thing that changes, with its articles' => [
            'partials/settings/media-table/section-filters.php',
            'The path bar shows the active filters and the selected libraries as chips.',
            'Shows active filters and library selection as chips in the path bar.',
        ];
        yield 'Whole sentences that lead with the effect; says that it applies to a plain opening of the page outside Tree Vi' => [
            'partials/settings/media-table/section-performance.php',
            'The Media Table page shows its frame first and loads the rows of the table after it, so the page appears sooner on a slow connection. It applies when the page opens at its plain address, outside Tree View.',
            'Renders the page shell first, then loads the media table separately. Reduces initial load time on slower connections.',
        ];
        yield 'There is no library panel: the statistics show in the library\'s drawer. Says what shows while they are worked' => [
            'partials/settings/media-table/section-performance.php',
            'Library statistics older than this are worked out again in the background when the library\'s drawer shows them, and the older figures show until the new ones are ready.',
            'Statistics older than this are recalculated in the background when the library panel shows them.',
        ];
        yield 'Says which folder blank uses, as Backup Directory does' => [
            'partials/settings/media-table/section-playback.php',
            'Blank uses the transcode folder under the data root.',
            'Blank uses the default folder.',
        ];
        yield 'Fragments became sentences that lead with the effect; content and cap were vague' => [
            'partials/settings/media-table/section-playback.php',
            'A converted video is made no larger than this size, and a smaller video keeps its own size. A smaller size eases the load on the server, most of all for 4K videos.',
            'Maximum resolution for converted video. Files smaller than this cap are left at their original size. Capping resolution reduces server load, especially for 4K content.',
        ];
        yield 'A fragment became a sentence that leads with the effect' => [
            'partials/settings/media-table/section-playback.php',
            'A preview opens at this volume. After that, the browser remembers the volume you last set.',
            'Volume level when a preview opens. The browser remembers your last adjustment after that.',
        ];
        yield 'Leads with the thing that changes' => [
            'partials/settings/media-table/section-detail-panel.php',
            'The media panel shows the selected title\'s poster.',
            'Displays the selected title\'s poster in the media panel.',
        ];
        yield 'The third option, Off, was not described, and the options are names, so they are marked' => [
            'partials/settings/media-table/section-detail-panel.php',
            'The band\'s folder line shows the library and the title folder under Short, the whole folder under Full Path, and nothing under Off.',
            'Short shows the library and the title folder. Full Path shows the whole folder.',
        ];
        yield 'Whole sentences that say what each option is, with the options marked as names' => [
            'partials/settings/media-table/section-detail-panel.php',
            'Full draws the band 122 px tall, with tabs that open the sheet, and Slim draws it as one line 44 px tall,',
            'Full is 122 px with tabs that open the sheet. Slim is one 44 px line.',
        ];
        yield 'Slim covers the library band too, which the sentence left out' => [
            'partials/settings/media-table/section-detail-panel.php',
            'Slim draws it as one line 44 px tall, whether it shows the library, a file, or a selection, so the table stays where it is when you click a row or clear the selection. On the slim line, the Explore Library button still opens the library\'s drawer under it.',
            'Slim draws it as one line 44 px tall.',
        ];
        yield 'The second sentence said the first one again' => [
            'partials/settings/media-table/section-appearance.php',
            'Folder rows stand apart from file rows in this style in every view.\'',
            'Folder rows stand apart from file rows in this style in every view. The style changes only folder rows.\'',
        ];
        yield 'Leads with the effect instead of Whether; the menu is called Styles, not Style, and the page is called Media T' => [
            'partials/settings/media-table/section-presets.php',
            'A menu of presets shows each preset\'s description under its name under Show, and hides it under Hide. Automatic hides the descriptions in the Styles, Columns, and Filters menus of the Media Table page and in the Preset menus of the column, filter, and style builders, whose presets explain themselves, and shows them in every other menu of presets, such as the menus of task presets. A hidden description appears when you hover over the preset.',
            'Whether a menu of presets shows each preset\'s description under its name. Automatic hides the descriptions in the Style, Columns, and Filters menus of the Media page and in the Preset menus of the column, filter, and style builders, whose presets explain themselves, and shows them in every other menu of presets, such as Task Presets. A hidden description appears when you hover over the preset.',
        ];
        yield 'Owner: the second line was bare text in settings-row-extra, so it showed at the page\'s body size. Its two exam' => [
            'partials/settings/media-table/section-path-translation.php',
            'The paths that Tabularr shows and copies are written as this server stores them under Server Paths, for example',
            'Server paths are shown as this server stores them (e.g.',
        ];
        yield 'Whole sentence: "Applies to" lacked its subject' => [
            'partials/settings/general/section-appearance.php',
            'They apply to every scrollable area except the media table,',
            'Applies to every scrollable area except the media table,',
        ];
        yield 'Names the button by the words it shows, and says that the X is a button' => [
            'partials/settings/general/section-appearance.php',
            'and the X button of a tip hides it in every browser. Show Hidden Tips Again shows every tip you hid.',
            'and the X of a tip hides it in every browser. This button shows every tip you hid again.',
        ];
        yield '"then" read as a time; the reason now says plainly that the panel asks the server while the switch is on (Syst' => [
            'partials/settings/general/section-memory.php',
            'It is off by default, because while it is on, the panel asks the server each time it opens.',
            'It is off by default, because the panel then asks the server each time it opens.',
        ];
        yield 'Authentication is a menu, not a switch, so "With this off" did not say which choice; the way back now names th' => [
            'partials/settings/security/section-authentication.php',
            'chosen, anyone who can reach this address has full access to your library and settings. To let local addresses in without a sign-in prompt, choose',
            'With this off, anyone who can reach this address has full access to your library and settings. To allow local access without a sign-in prompt, enable authentication and set Authentication Required to',
        ];
        yield 'Says that the Settings path is a page, and says how several names are written, which only the placeholder\'s sa' => [
            'partials/settings/security/section-access-policy.php',
            'page. It refuses every other name. A name that you open Tabularr by while signed in is added here, and several names are separated with commas.',
            '. It refuses every other name. A name that you open Tabularr by while signed in is added here.',
        ];
        yield 'The format that only the placeholder\'s sample showed moves into the description (ApiCors::parseList splits at' => [
            'partials/settings/security/section-network.php',
            'Web pages from these origins can call the API from a browser, each with an API token. Write each origin with its scheme and host, such as https://tools.example.com, and separate several with commas. Blank allows none.',
            'Web pages from these origins can call the API from a browser, each with an API token. Blank allows none.',
        ];
        yield 'Says that the Settings path is a page, as the texts beside it do' => [
            'partials/settings/database/section-maintenance.php',
            'It also runs from its schedule on the',
            'It also runs from the schedule under',
        ];
        yield 'Says that Client Path Translation is a section and the Settings path a page' => [
            'partials/settings/file-naming/section-long-names.php',
            'the drive letter comes from the Client Path Translation section of the',
            'the drive letter comes from Client Path Translation on',
        ];
        yield 'Says that Client Path Translation is a section and the Settings path a page (2)' => [
            'partials/settings/notifications/target-modal.php',
            'after the Client Path Translation section of the',
            'after Client Path Translation on',
        ];
        yield 'Leads with what sets it, says where Scan Requests is, and says that the Settings path is a page' => [
            'partials/settings/scanning/section-media-servers.php',
            'Each connection sets which changes its media server is asked to scan, under Scan Requests in the connection\'s settings on the',
            'Which changes each media server is asked to scan is set per connection, under Scan Requests on',
        ];
        yield 'Says that the Settings path is a page' => [
            'partials/settings/status/health.php',
            'so it does not appear on the',
            'so it does not appear under',
        ];
        yield 'Says "when this is off" as the other switches do, and "probing" was jargon for reading MediaInfo' => [
            'partials/settings/scanning/section-performance.php',
            'When this is off, it contacts them one after another once it has read the MediaInfo.',
            'When disabled, it contacts them one after another once probing finishes.',
        ];
        yield 'Says "when this is off" and "on" as the other switches do' => [
            'partials/settings/scanning/section-performance.php',
            'When this is off, every library scan,',
            'When disabled, every library scan,',
        ];
        yield 'Says "on" as the other switches do' => [
            'partials/settings/scanning/section-performance.php',
            'or a scan with this setting on reads them.',
            'or a scan with this setting enabled reads them.',
        ];
        yield 'Two texts of one section said the same rule two ways; this one now matches Exclude Path Patterns under Indexin' => [
            'partials/settings/scanning/section-enrichment.php',
            'stays indexed and is not enriched. Write one pattern per line.',
            'stays indexed and is not enriched. One pattern per line.',
        ];
        yield 'Scope and probe were jargon, and the default is a list that Use Default puts back, not every file (SettingsReg' => [
            'partials/settings/scanning/section-enrichment.php',
            'The default list holds audio, video, and disc image files, and Use Default puts it back. Other indexed files stay in the library without their MediaInfo.',
            'Audio, video, and disc image files are the default enrichment scope. Other indexed files stay visible without a MediaInfo probe.',
        ];
        yield 'Says that New Subtitles is a page, and names the switch that "this feature" meant' => [
            'partials/settings/scanning/section-new-subtitles.php',
            'which the New Subtitles page otherwise leaves out, because it lists only the subtitles that arrive after List New Subtitles was turned on.',
            'which New Subtitles otherwise leaves out because it lists only the subtitles that arrive after this feature was enabled.',
        ];
        yield 'A file is never called media, FFmpeg is spelled as Settings → Media Tools spells it, and the text says what th' => [
            'partials/settings/tasks/section-file-use-checks.php',
            'FFmpeg reads the last second of a recently modified video or audio file, to tell an incomplete copy from a finished file.',
            'Recently modified media is checked with ffmpeg to tell an incomplete copy from a finished file.',
        ];
        yield 'Leads with the switch\'s two states in the words the other switches use, and says who accepts' => [
            'partials/settings/tasks/section-run-options.php',
            'When this is on, verified output replaces the original, and when it is off, the output waits in Staged Files until you accept it.',
            'Verified output replaces the original when enabled, or waits in Staged Files for acceptance when disabled.',
        ];
        yield 'Names the schedule by the name Settings → System Schedules shows (ScheduleSeeder database-backup, Database Bac' => [
            'partials/backup-schedule-card.php',
            'The Database Backups schedule runs a backup this often.',
            'The backup task runs on this cadence.',
        ];
        yield 'Claim: Automatic is this computer\'s memory divided down and held between a floor and a ceiling, and it holds t' => [
            'partials/settings/database/section-performance.php',
            'sizes it from this computer\'s memory, and with 4 GB of memory or more it holds every database page that Folder View was measured to read. A change takes effect after Tabularr restarts.',
            'holds all the database pages that the Folder View was measured to read, and a change takes effect after Tabularr restarts.',
        ];
        yield 'A fragment became a sentence, and the setting that holds the days is named' => [
            'partials/settings-database-size.php',
            'The space that the MediaInfo of replaced files takes in the database. Tabularr keeps the MediaInfo of each replaced version of a file for the number of days that MediaInfo History sets on the',
            'What the MediaInfo of replaced files takes. Tabularr keeps the MediaInfo of each replaced version of a file for the number of days set on the',
        ];
        yield 'Says what restarts, as the other rows say "when Tabularr restarts"' => [
            'partials/settings/database/section-storage.php',
            'The database files are stored here. This folder is set in config.json, and a change takes effect after Tabularr restarts.',
            'The database files are stored here. It is set in config.json, and a change takes effect after a restart.',
        ];
        yield 'Says what restarts, as the other rows say "when Tabularr restarts" (2)' => [
            'partials/settings/logs/section-log-settings.php',
            'The log files are written here. This folder is set in config.json, and a change takes effect after Tabularr restarts.',
            'The log files are written here. It is set in config.json, and a change takes effect after a restart.',
        ];
        yield 'A fragment became a sentence that names the button and says what it writes' => [
            'partials/settings/logs/section-support.php',
            'Create Export writes a copy of the library database without its credentials. Send this copy, never a backup, when someone asks for your database.',
            'A copy of the library database without its credentials. Send this, never a backup, when someone asks for your database.',
        ];
        yield 'A fragment became a sentence that names the button; aggregate, rotated, and process logs were jargon' => [
            'partials/settings/logs/section-support.php',
            'Create Log Export writes a small archive with the latest 20 MB of Tabularr\'s main log and up to 1 MB of startup errors. It leaves out the database, the archived logs, the logs of Tabularr\'s other processes, and the log of each task run.',
            'A small archive with the latest 20 MB of Tabularr\'s aggregate log and up to 1 MB of startup errors. It excludes the database, rotated logs, process logs, and individual task logs.',
        ];
        yield 'A file name is not a media name, and a title is the word for what a name of media means' => [
            'partials/settings/logs/section-support.php',
            'Logs can contain file paths and titles.',
            'Logs can contain file paths and media names.',
        ];
        yield 'Token and tag named one thing two ways, and the text did not say what the run does to a name that has a tag al' => [
            'partials/settings/file-naming/section-version-tag.php',
            'A task run adds a version tag to the name of each file it changes, or raises the number of the tag the name already has. Tasks with their own value keep it.',
            'A new task run stamps the version token by default.',
        ];
        yield 'Token and tag named one thing two ways, and {prefix}v{n} was code a newcomer cannot read' => [
            'partials/settings/file-naming/section-version-tag.php',
            'The tag is the prefix, a v, and the version number, so',
            'The token is {prefix}v{n}, so',
        ];
        yield 'A fragment became a sentence' => [
            'partials/settings/file-naming/section-version-tag.php',
            'This is a Sonarr episode name as these settings and the Sonarr layout write it.',
            'A Sonarr episode name stamped with these settings and the Sonarr layout.',
        ];
        yield 'Token and tag named one thing two ways' => [
            'pages/settings/file-naming.php',
            '\'description\' => \'The version tag a task writes into the name of a file it changes.\'',
            '\'description\' => \'The version token a task stamps onto a filename it changes.\'',
        ];
        yield 'A fragment became a sentence; Version Tag is a section, and the two names are options of Placement' => [
            'partials/settings/file-naming/section-layouts.php',
            'These four sample names are written as the Version Tag section and these layouts write them. A name with no quality and no brackets gets a tag only when Placement is Before Release Group or End of Filename.',
            'Four sample names as the Version Tag settings and these layouts write them. A name with no quality and no brackets takes a tag only under Before Release Group and End of Filename.',
        ];
        yield '"During maintenance" named no run a person can find; the copy is made by Prune History and Logs (PruneHistoryA' => [
            'partials/settings/file-naming/section-layouts.php',
            'when a Sonarr connection is saved and each time Prune History and Logs runs.',
            'when a Sonarr connection is saved and during maintenance.',
        ];
        yield '"During maintenance" named no run a person can find; the copy is made by Prune History and Logs (PruneHistoryA (2)' => [
            'partials/settings/file-naming/section-layouts.php',
            'when a Radarr connection is saved and each time Prune History and Logs runs.',
            'when a Radarr connection is saved and during maintenance.',
        ];
        yield 'A fragment became a sentence that says who creates the formats' => [
            'partials/settings/file-naming/section-custom-formats.php',
            'Tabularr creates one custom format for each version number, so a file whose tag holds a number up to this one keeps its tag through a Sonarr or Radarr rename.',
            'One custom format per version number, so a file tagged up to this number keeps its tag through a Sonarr or Radarr rename.',
        ];
        yield 'Leads with the button that does it' => [
            'partials/settings/file-naming/section-custom-formats.php',
            'Create Formats creates the custom formats in every usable Sonarr and Radarr connection.',
            'The custom formats are created in every usable Sonarr and Radarr connection.',
        ];
        yield 'Three short sentences the reader had to put back together became one' => [
            'pages/settings/metadata.php',
            'because a different source answers them better, as each field says. Opening a field lets you change its order, and a new order waits for \' . OptionName::html(\'Save\') . \'.\'',
            'because a different source answers them better. Each says why. Open one to change its order. A new order waits for \' . OptionName::html(\'Save\') . \'.\'',
        ];
        yield 'A fragment became a sentence; Replace Address stays plain, as this section\'s texts mark only what a person mus' => [
            'partials/settings/metadata/plex-provider-rows.php',
            'This is the address Tabularr saved for Plex, with its secret part. Anyone who has all of it can read what it answers. Replace Address makes a new secret part at once, and the old one stops answering.',
            'Tabularr\'s saved address for Plex with the secret part. Anyone who has all of it can read what it answers. Replace Address makes a new secret part at once, and the old one stops answering.',
        ];
        yield 'A fragment became a sentence, with its article' => [
            'partials/settings/trash/section-trash-settings.php',
            'Files moved to the trash go here. Blank keeps',
            'Where files moved to trash go. Blank keeps',
        ];
    }

    #[DataProvider('texts')]
    public function testTheTextSaysWhatTabularrDoes(string $view, string $now, string $before): void
    {
        $source = $this->source($view);

        self::assertStringContainsString($now, $source);
        self::assertStringNotContainsString($before, $source);
    }

    /**
     * A link to a page, or a Settings path written as a name, is followed by the word page, as in
     * "on the Settings → Status page". A link with a label of its own names a section or a
     * schedule, and its sentence says which.
     */
    public function testALinkToAPageSaysThatItIsAPage(): void
    {
        $findings = [];
        foreach (['pages/settings', 'partials/settings'] as $folder) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::VIEWS . $folder, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                self::assertInstanceOf(SplFileInfo::class, $file);
                $source = (string) file_get_contents($file->getPathname());
                preg_match_all(self::PAGE_LINK_WITHOUT_PAGE, $source, $matches, PREG_OFFSET_CAPTURE);
                foreach ($matches[0] as [$link, $offset]) {
                    $findings[] = $file->getFilename() . ':' . (substr_count($source, "\n", 0, $offset) + 1) . ' ' . $link;
                }
            }
        }

        self::assertSame([], $findings, 'Write the word page after a link to a page, as in "on the Settings → Status page".');
    }

    public function testThePageRuleFindsAPathWrittenWithoutTheWordPage(): void
    {
        self::assertSame(1, preg_match(self::PAGE_LINK_WITHOUT_PAGE, 'shows on <?= AppLink::html(SettingsDestination::Status) ?>.'));
        self::assertSame(0, preg_match(self::PAGE_LINK_WITHOUT_PAGE, 'shows on the <?= AppLink::html(SettingsDestination::Status) ?> page.'));
        self::assertSame(0, preg_match(self::PAGE_LINK_WITHOUT_PAGE, 'the <?= AppLink::html(SettingsDestination::Tasks, section: \'scheduler\', label: \'Scheduler\') ?> section'));
    }

    /**
     * The view's source with every run of white space folded to one space, and each name a view
     * marks through `OptionName::html()` written as the name it marks.
     */
    private function source(string $view): string
    {
        $path = self::VIEWS . $view;
        $source = file_get_contents($path);
        self::assertIsString($source, $path);
        $source = (string) preg_replace_callback(
            '/<\?=\s*OptionName::html\(\'((?:[^\'\\\\]|\\\\.)*)\'\)\s*\?>/',
            static fn(array $name): string => stripslashes($name[1]),
            $source,
        );

        return (string) preg_replace('/\s+/', ' ', $source);
    }
}
