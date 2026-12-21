<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\SubtitleOutput;
use App\Tasks\User\Fix\RepairDurationMismatch;
use App\Tasks\User\Manage\MoveFiles;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Web\Presenters\ViewEscape;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The task monitor's per-file row: its name, its result, and the controls that open the
 * files the run touched.
 *
 * Three things are easy to break and impossible to notice from the code alone:
 *
 *  1. A row's own file gets a preview control. For most of this panel's life the only
 *     previews offered were of a trashed original or a replacement, so a task that edits
 *     in place, SubCleaner over a folder of .srt files, drew a disabled eye on every row
 *     about a file still on disk.
 *  2. A rename is one string with the change marked in it, and the part that changed is
 *     never the part a long name cuts.
 *  3. Every file the run produced or set aside is one line of the Files menu, named by its
 *     role, and Restore original sits in the menu's header with today's rules.
 */
final class TaskMonitorRowViewTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTrashCompanionsAreAddressedByTheirCopyIdAndHideTheSuffix(): void
    {
        $html = $this->render([
            'id' => 79, 'status' => 'evaluated', 'effect' => 'changed',
            'file_path' => '/media/Show/a.mkv', 'filename' => 'a.mkv', 'file_extension' => 'mkv',
            'trash_copies_json' => '[{"id":31,"role":"extracted_subtitle","trash_path":"/media/.trash/a.srt.trashed","track":null},{"id":32,"role":"original","trash_path":"/media/.trash/a.mkv.trashed","track":null},{"id":33,"role":"cleaned_subtitle","trash_path":"/media/.trash/a.clean.srt.trashed","track":null}]',
        ]);
        foreach ([31, 32, 33] as $id) {
            self::assertStringContainsString('data-action="preview.open-trash" data-copy-id="' . $id . '"', $html);
        }
        self::assertStringContainsString('Original file <span class="tmr-files-state">In trash</span>', $html);
        self::assertStringNotContainsString('data-ext="trashed"', $html);
        self::assertStringContainsString('data-ext="srt"', $html);
        self::assertStringContainsString('data-ext="mkv"', $html);
    }

    /** A dry run of Write NFO Files offers Compare on a file it would write, and no other row does. */
    public function testARowOfTheNfoDryRunOffersItsCompare(): void
    {
        $row = ['id' => 80, 'status' => 'skipped', 'file_path' => '/media/Show & Tell/S01E01.mkv', 'filename' => 'S01E01.mkv', 'file_extension' => 'mkv'];
        $coded = static fn(string $code): string => FileReport::summary('Its NFO file was written by someone else')->withCode($code)->toJson();

        $html = $this->render([...$row, 'report_json' => $coded(FileReport::CODE_NFO_COMPARE)]);

        self::assertStringContainsString('/nfo-compare?path=%2Fmedia%2FShow%20%26%20Tell%2FS01E01.mkv"', $html);
        self::assertStringContainsString('aria-label="Compare the NFO file"', $html);
        self::assertStringNotContainsString('nfo-compare', $this->render([...$row, 'report_json' => $coded('another')]));
        self::assertStringNotContainsString('nfo-compare', $this->render($row));
    }

    /**
     * A row deferred by a check of Skip Files in Use says in its tooltip which check found the file
     * in use and where that check is set, and a row deferred for another reason has no such tooltip.
     */
    public function testARowDeferredByAFileUseCheckNamesTheCheckInItsTooltip(): void
    {
        $row = ['id' => 81, 'status' => 'skipped', 'deferred' => 1, 'file_path' => '/media/Show/S01E01.mkv', 'filename' => 'S01E01.mkv', 'file_extension' => 'mkv'];
        $report = FileReport::summary('Deferred: Plex is playing it')->withCode(\App\Tasks\Batch\Results\FileUseCheckReport::CODE_PREFIX . 'playback')->toJson();

        $html = $this->render([...$row, 'report_json' => $report]);

        self::assertStringContainsString('data-tooltip="Check Media Server Playback found the file in use. It is one of the checks of Skip Files in Use, set at ' . \App\Core\Utils\SettingsPath::Tasks->then('File Use Checks') . '."', $html);
        self::assertStringNotContainsString('found the file in use', $this->render([...$row, 'report_json' => FileReport::summary('Deferred: hard-linked')->toJson()]));
    }

    /** A title's row deferred by a check of Skip Files in Use names the check in its tooltip as a file's row does. */
    public function testATitleRowDeferredByAFileUseCheckNamesTheCheckInItsTooltip(): void
    {
        $report = FileReport::summary('Deferred: the title folder waits for S06E03.mkv, which is in use: Plex is playing it')
            ->withCode(\App\Tasks\Batch\Results\FileUseCheckReport::CODE_PREFIX . 'playback')->toJson();
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-unit.php', [
            'unit' => ['id' => 5, 'state' => 8, 'group_label' => 'Ghosts (US) (2021)', 'report_json' => $report, 'counts_json' => '{"deferred":98}', 'file_total' => 98],
            'jobId' => 1,
            'definition' => ['category' => 'rename', 'result_profile' => 'mutation'],
            'dryRun' => false,
        ]);

        self::assertStringContainsString('which is in use: Plex is playing it', $html);
        self::assertStringContainsString('data-tooltip="Check Media Server Playback found the file in use.', $html);
    }

    /**
     * 742 2 LONG-UNIT-ROWS-KEEP-LIBRARY-AND-SEASON: a unit's name is drawn as its title, which the row
     * shortens, and the library and season after it, which the row keeps whole, so two seasons of one
     * title in two libraries never read the same; the whole name stays in the row's tooltip.
     */
    public function testAUnitRowKeepsItsPlaceAndSeasonWholeAndShortensTheTitle(): void
    {
        $title = '/media/Series/Anime Dual/The Long Road of the Wandering Swordsman Who Never Learned to Read a Map (2021)';
        $render = static fn(string $key, string $label): string => (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/task-monitor-unit.php', [
            'unit' => ['id' => 7, 'state' => 3, 'group_key' => $key, 'group_label' => $label, 'counts_json' => '{"unchanged":12}', 'file_total' => 12],
            'jobId' => 1,
            'definition' => ['category' => 'find', 'result_profile' => 'finder'],
            'dryRun' => false,
        ]);

        $season = $render($title . '|Season 01', 'The Long Road of the Wandering Swordsman Who Never Learned to Read a Map (2021) in Anime Shows Dual: Season 01');
        self::assertStringContainsString('tmr-name tmr-name--unit', $season);
        self::assertStringContainsString('<span class="tmr-name-head"><bdi>The Long Road of the Wandering Swordsman Who Never Learned to Read a Map (2021)</bdi></span><span class="tmr-name-tail"><bdi> in Anime Shows Dual: Season 01</bdi></span>', $season);
        self::assertStringContainsString('title="The Long Road of the Wandering Swordsman Who Never Learned to Read a Map (2021) in Anime Shows Dual: Season 01" data-title-value', $season);

        $unique = $render($title . '|Season 01', 'The Long Road of the Wandering Swordsman Who Never Learned to Read a Map (2021): Season 01');
        self::assertStringContainsString('<span class="tmr-name-tail"><bdi>: Season 01</bdi></span>', $unique, 'a unique name keeps its season whole too');

        $titleUnit = $render($title, 'The Long Road of the Wandering Swordsman Who Never Learned to Read a Map (2021) in Anime Shows Dual');
        self::assertStringContainsString('<span class="tmr-name-tail"><bdi> in Anime Shows Dual</bdi></span>', $titleUnit);

        $alone = $render($title, 'The Long Road of the Wandering Swordsman Who Never Learned to Read a Map (2021)');
        self::assertStringNotContainsString('tmr-name-tail', $alone, 'a name with nothing after its title is one part');
    }

    public function testALiveFileWithNothingElseGetsAPlainPreviewButton(): void
    {
        $html = $this->render([
            'id'             => 7,
            'media_file_id'  => 101,
            'status'         => 'evaluated',
            'file_path'      => '/media/Show/Show.S01E01.en.srt',
            'filename'       => 'Show.S01E01.en.srt',
            'file_extension' => 'srt',
        ]);

        self::assertStringContainsString('data-action="preview.open" data-file-id="101"', $html);
        self::assertStringContainsString('Preview Show.S01E01.en.srt', $html);
        self::assertStringNotContainsString('tmr-files-panel', $html, 'one live file is a button, not a one-line menu');
        self::assertStringNotContainsString('aria-disabled', $html);
    }

    /**
     * A live file the preview modal cannot render still gets a control, an inert one that
     * says why, so the row answers "can I look at this?" rather than saying nothing.
     */
    public function testAnUnpreviewableLiveFileGetsAnInertControl(): void
    {
        $html = $this->render([
            'id'             => 8,
            'media_file_id'  => 102,
            'status'         => 'evaluated',
            'file_path'      => '/media/Show/Show.S01E01.iso',
            'filename'       => 'Show.S01E01.iso',
            'file_extension' => 'iso',
        ]);

        self::assertStringContainsString('aria-disabled="true"', $html);
        self::assertStringContainsString('No preview available for a .iso', $html);
        self::assertStringNotContainsString('data-file-id="102"', $html);
    }

    /**
     * A row whose file a later scan recorded as a new version offers the file now at its path,
     * with a note that it changed after the run, rather than saying the file is gone.
     */
    public function testARowWhoseFileChangedAfterTheRunOffersTheNewerVersion(): void
    {
        $html = $this->render([
            'id'                  => 12,
            'media_file_id'       => 301,
            'later_media_file_id' => 305,
            'status'              => 'evaluated',
            'effect'              => '',
            'file_path'           => '/media/Show/Show - S01E01.mkv',
            'filename'            => 'Show - S01E01.mkv',
            'file_extension'      => 'mkv',
            'original_deleted_at' => '2026-11-30 00:00:00',
        ]);

        self::assertStringNotContainsString('no copy of it was kept', $html);
        self::assertStringContainsString('data-action="preview.open" data-file-id="305"', $html);
        self::assertStringContainsString('Preview the file now at this path, which changed after this run: Show - S01E01.mkv', $html);
        // The row opens its Files menu rather than a bare preview button, so a person reads that
        // the file changed after the run without hovering over anything.
        self::assertStringContainsString('<span class="tmr-files-state">Changed after this run</span>', $html);
    }

    /** A row whose file is gone with nothing at its path still says so. */
    public function testARowWhoseFileIsGoneWithNothingAtItsPathSaysSo(): void
    {
        $html = $this->render([
            'id'                  => 13,
            'media_file_id'       => 302,
            'status'              => 'evaluated',
            'effect'              => '',
            'file_path'           => '/media/Show/Show - S01E02.mkv',
            'filename'            => 'Show - S01E02.mkv',
            'file_extension'      => 'mkv',
            'original_deleted_at' => '2026-11-30 00:00:00',
        ]);

        self::assertStringContainsString('The file this row is about is gone, and no copy of it was kept', $html);
    }

    /**
     * An NFO file that went to the trash with its video has its copy in the trash, which the video's
     * Restore Original brings back, so its file button says so rather than that no copy was kept.
     */
    public function testAnNfoRowThatWentToTheTrashWithItsVideoSaysWhereItsCopyWent(): void
    {
        $html = $this->render([
            'id'                  => 14,
            'media_file_id'       => 303,
            'status'              => 'evaluated',
            'effect'              => '',
            'file_path'           => '/media/Movies/Zodiac (2007)/Zodiac (2007).nfo',
            'filename'            => 'Zodiac (2007).nfo',
            'file_extension'      => 'nfo',
            'original_deleted_at' => '2026-11-30 00:00:00',
            'report_json'         => FileReport::movedToTheTrashWith('Zodiac (2007).mkv')->toJson(),
        ]);

        self::assertStringContainsString('This file went to the trash with Zodiac (2007).mkv, and Restore Original on the video&#039;s row brings both back.', $html);
        self::assertStringNotContainsString('no copy of it was kept', $html);
    }

    /**
     * A rename is one string: the removed tag struck through and the added one marked,
     * with the menu holding the original and the result by role and the name on hover.
     */
    public function testARenameIsOneStringAndItsFilesAreInTheMenu(): void
    {
        $html = $this->render([
            'id'                    => 9,
            'media_file_id'         => 201,
            'new_media_file_id'     => 202,
            'status'                => 'evaluated',
            'effect'                => 'changed',
            'file_path'             => '/media/Show/Show.S01E03.eng.srt',
            'filename'              => 'Show.S01E03.eng.srt',
            'file_extension'        => 'srt',
            'new_file_path'         => '/media/Show/Show.S01E03.en.srt',
            'new_filename'          => 'Show.S01E03.en.srt',
            'original_deleted_at'   => '2026-08-24 00:00:00',
            'original_trashed_path' => '/media/Show/.trash/Show.S01E03.eng.srt.trashed',
        ]);

        // The change starts the tail, so a narrow row cuts the head and never the change.
        self::assertStringContainsString(
            '<span class="tmr-name-head">Show.S01E03.</span><span class="tmr-name-tail"><del>eng</del><ins>en</ins>.srt</span>',
            $html,
        );
        self::assertSame(1, substr_count($html, 'class="tmr-name"'), 'the old and new names are not stacked');
        self::assertStringContainsString('title="Show.S01E03.eng.srt → Show.S01E03.en.srt"', $html);

        self::assertStringContainsString('data-action="task-monitor.toggle-files"', $html);
        self::assertMatchesRegularExpression('~data-tooltip="Preview the original: Show.S01E03.eng.srt"[^>]*>.*Before <span class="tmr-files-state">Original, in trash</span>~s', $html);
        self::assertMatchesRegularExpression('~data-tooltip="Preview the new file: Show.S01E03.en.srt"[^>]*>.*After <span class="tmr-files-state">Current file</span>~s', $html);
        self::assertStringContainsString('data-action="preview.open-trashed-version" data-file-id="201"', $html);
        self::assertStringContainsString('data-action="preview.open" data-file-id="202"', $html);
        self::assertStringContainsString('<span class="tmr-files-count">2</span>', $html);
        self::assertStringNotContainsString('/subtitle-diff', $html);
    }

    /**
     * Each path under a row's name opens a menu with the copy rows of a list row, by a
     * right-click or by the keyboard's menu key, so the path takes the focus and carries no
     * copy button of its own.
     */
    public function testEachPathOpensACopyMenuInPlaceOfACopyButton(): void
    {
        $html = $this->render([
            'id'             => 9,
            'status'         => 'evaluated',
            'effect'         => 'changed',
            'file_path'      => '/media/Show & Tell/Show.S01E03.eng.srt',
            'filename'       => 'Show.S01E03.eng.srt',
            'file_extension' => 'srt',
            'new_file_path'  => '/media/Show & Tell/Show.S01E03.en.srt',
            'new_filename'   => 'Show.S01E03.en.srt',
        ]);

        self::assertStringNotContainsString('tmr-path-copy', $html);
        self::assertStringNotContainsString('data-action="clipboard.copy"', $html);
        foreach (['Show.S01E03.eng.srt', 'Show.S01E03.en.srt'] as $name) {
            self::assertStringContainsString(
                '<span class="tmr-path-text" tabindex="0" data-row-menu="task-path" data-row-name="' . $name . '"'
                . ' data-row-paths="[{&quot;path&quot;:&quot;/media/Show &amp; Tell/' . $name . '&quot;,&quot;folder&quot;:false}]">'
                . ViewEscape::shownPath('/media/Show & Tell/' . $name) . '</span>',
                $html,
            );
        }
    }

    /**
     * A name Shorten Long Paths for Windows shortened is shown whole, with no tail split off, so it
     * wraps rather than being cut at the row's edge, and its cut words are marked as removed.
     */
    public function testAShortenedNameIsShownWholeWithItsCutWordsMarked(): void
    {
        $old = 'Show - S01E01 - One Two Three Four Five [x264]-GRP.mkv';
        $new = 'Show - S01E01 - One Two Three... [x264]-GRP.mkv';
        $report = FileReport::summary('The episode title would keep 3 of its 5 words, and the path would be 200 characters, within 259.')
            ->withDetail(\App\Tasks\Batch\Results\FileReportDetail::tags('New name', [['text' => $new]], \App\Tasks\Batch\Results\FileReportTagTone::Changed))
            ->withCode(FileReport::CODE_WHOLE_NAME);

        $html = $this->render([
            'id' => 12, 'status' => 'evaluated', 'effect' => 'would_change',
            'file_path' => '/tv/Show/' . $old, 'filename' => $old, 'file_extension' => 'mkv',
            'report_json' => $report->toJson(),
        ]);

        self::assertStringContainsString('class="tmr-name tmr-name--whole"', $html);
        self::assertStringNotContainsString('tmr-name-tail', $html, 'the whole name is one part, so nothing of it is cut');
        self::assertStringContainsString('<del> Four Five</del>', $html);
        self::assertStringContainsString('<ins>...</ins> [x264]-GRP.mkv', $html);
        self::assertStringContainsString('The episode title would keep 3 of its 5 words', $html);
    }

    /** A file that could not be shortened shows its whole name and its recommendation without the Details toggle. */
    public function testAFileThatCouldNotBeShortenedShowsItsRecommendation(): void
    {
        $name = 'Show - S01E01 - One Two Three [x264]-GRP.mkv';
        $report = FileReport::summary('The path is too long, and the name cannot be shortened enough')
            ->withDetail(\App\Tasks\Batch\Results\FileReportDetail::text('Shorten the name of the folder "Show", whose name is 4 characters long.'))
            ->withCode(FileReport::CODE_WHOLE_NAME);

        $html = $this->render([
            'id' => 13, 'status' => 'failed',
            'file_path' => '/tv/Show/' . $name, 'filename' => $name, 'file_extension' => 'mkv',
            'report_json' => $report->toJson(),
        ]);

        self::assertStringContainsString('class="tmr-name tmr-name--whole"', $html);
        self::assertStringContainsString('class="tmr-details tmr-details--shown"', $html);
        self::assertStringContainsString('Shorten the name of the folder &quot;Show&quot;', $html);
    }

    /**
     * A title's row whose folder the run renamed, or would rename, keeps the title as its name and
     * shows the folder's new name beside it, rather than falling back to the first file's name.
     */
    public function testATitleRowShowsItsFolderRename(): void
    {
        $report = FileReport::summary('Would ask Main to rename the title folder')
            ->withDetail(\App\Tasks\Batch\Results\FileReportDetail::tags('New name', [['text' => 'Star Trek - Strange New Worlds (2022)']], \App\Tasks\Batch\Results\FileReportTagTone::Changed))
            ->withSubject('Star Trek Strange New Worlds');

        foreach (['would_change', 'changed'] as $effect) {
            $html = $this->render([
                'id' => 15, 'status' => 'evaluated', 'effect' => $effect,
                'file_path' => '/tv/Star Trek Strange New Worlds/Season 01/S01E01 - Strange New Worlds.mkv',
                'filename' => 'S01E01 - Strange New Worlds.mkv', 'file_extension' => 'mkv',
                'report_json' => $report->toJson(),
            ], ['category' => 'rename']);

            self::assertStringNotContainsString('S01E01', $html, 'the row is the title\'s, so the first file\'s name is not shown');
            self::assertStringContainsString('title="Star Trek Strange New Worlds → Star Trek - Strange New Worlds (2022)"', $html, $effect);
            self::assertStringContainsString('>' . ViewEscape::shownPath('/tv/Star Trek Strange New Worlds') . '</span>', $html, 'the path under the name is the title folder\'s');
            self::assertStringNotContainsString('>New name<', $html, 'the new name is in the row\'s name, not repeated as a detail');
        }
    }

    /** A title folder that keeps its name shows the name alone, with the folder under it. */
    public function testATitleRowWithoutARenameShowsTheFolderName(): void
    {
        $report = FileReport::summary('The folder already matches Main')->withSubject('Severance (2022)');

        $html = $this->render([
            'id' => 16, 'status' => 'evaluated', 'effect' => 'unchanged',
            'file_path' => '/tv/Severance (2022)/Season 01/S01E01.mkv', 'filename' => 'S01E01.mkv', 'file_extension' => 'mkv',
            'report_json' => $report->toJson(),
        ], ['category' => 'rename']);

        self::assertStringContainsString('title="Severance (2022)"', $html);
        self::assertStringContainsString('>' . ViewEscape::shownPath('/tv/Severance (2022)') . '</span>', $html, 'the path under the name is the title folder\'s');
        self::assertStringContainsString('&quot;folder&quot;:true', $html, 'its menu opens the folder');
        self::assertStringNotContainsString('S01E01', $html);
    }

    public function testAcceptedSplitOutputsHavePreviewControls(): void
    {
        $html = $this->render([
            'id' => 10,
            'media_file_id' => 301,
            'status' => 'evaluated',
            'effect' => 'changed',
            'file_path' => '/media/Show/two.mkv',
            'filename' => 'two.mkv',
            'file_extension' => 'mkv',
            'original_deleted_at' => '2026-09-25 00:00:00',
            'original_trashed_path' => '/media/trash/two.mkv',
            'output_files_json' => '[{"id":302,"path":"/media/Show/one.mkv","name":"one.mkv","extension":"mkv"},{"id":303,"path":"/media/Show/two-part.mkv","name":"two-part.mkv","extension":"mkv"}]',
        ]);

        self::assertStringContainsString('data-action="preview.open" data-file-id="302"', $html);
        self::assertStringContainsString('data-action="preview.open" data-file-id="303"', $html);
        self::assertStringContainsString('<span class="tmr-files-count">3</span>', $html);
    }

    public function testAcceptedReplacementAppearsOnceInTheFilesMenu(): void
    {
        $html = $this->render([
            'id' => 11,
            'media_file_id' => 311,
            'new_media_file_id' => 312,
            'status' => 'evaluated',
            'effect' => 'changed',
            'file_path' => '/media/Show/a.mkv',
            'filename' => 'a.mkv',
            'file_extension' => 'mkv',
            'new_file_path' => '/media/Show/a.mkv',
            'new_filename' => 'a.mkv',
            'original_deleted_at' => '2026-09-25 00:00:00',
            'original_trashed_path' => '/media/trash/a.mkv',
            'output_files_json' => '[{"id":312,"path":"/media/Show/a.mkv","name":"a.mkv","extension":"mkv"}]',
        ]);

        self::assertSame(1, substr_count($html, 'data-action="preview.open" data-file-id="312"'));
        self::assertStringContainsString('<span class="tmr-files-count">2</span>', $html);
    }

    /** Companion files are menu lines named by their role, with the track they came from. */
    public function testCompanionFilesAreNamedByTheirRole(): void
    {
        $html = $this->render([
            'id'             => 11,
            'media_file_id'  => 401,
            'status'         => 'evaluated',
            'effect'         => 'changed',
            'file_path'      => '/media/Show/Show.S01E04.mkv',
            'filename'       => 'Show.S01E04.mkv',
            'file_extension' => 'mkv',
            'trash_copies_json' => '[{"id":41,"role":"extracted_subtitle","trash_path":"/media/Show/.trash/Show.S01E04.en.ass","track":2},{"id":42,"role":"cleaned_subtitle","trash_path":"/media/Show/.trash/Show.S01E04.en.clean.ass","track":null}]',
        ]);

        self::assertStringContainsString('Extracted subtitle <span class="tmr-files-state">Track 2, ASS</span>', $html);
        self::assertStringContainsString('Cleaned subtitle <span class="tmr-files-state">In trash</span>', $html);
        self::assertStringContainsString('File <span class="tmr-files-state">Current file</span>', $html);
        self::assertStringContainsString('<span class="tmr-files-count">3</span>', $html);
    }

    /**
     * Restore original is in the menu header. A copy that is gone keeps the button, inert,
     * with the reason on it, because a missing button reads as the app forgetting.
     */
    public function testRestoreOriginalSitsInTheMenuHeaderAndExplainsWhenItCannot(): void
    {
        $copy = $this->createTemporaryFile('restorable-original', 'a.mkv.trashed');
        $restorable = $this->render([
            'id'                  => 12,
            'media_file_id'       => 501,
            'new_media_file_id'   => 502,
            'status'              => 'evaluated',
            'effect'              => 'changed',
            'file_path'           => '/media/Show/a.mkv',
            'filename'            => 'a.mkv',
            'file_extension'      => 'mkv',
            'new_file_path'       => '/media/Show/a.mkv',
            'new_filename'        => 'a.mkv',
            'original_deleted_at' => '2026-08-24 00:00:00',
            'original_trashed_path' => $copy,
        ]);
        self::assertMatchesRegularExpression('~<div class="tmr-files-head">.*hx-post="/ui/files/501/restore".*Restore Original~s', $restorable);

        $gone = $this->render([
            'id'                    => 13,
            'media_file_id'         => 601,
            'new_media_file_id'     => 602,
            'status'                => 'evaluated',
            'effect'                => 'changed',
            'file_path'             => '/media/Show/b.mkv',
            'filename'              => 'b.mkv',
            'file_extension'        => 'mkv',
            'new_file_path'         => '/media/Show/b.mkv',
            'new_filename'          => 'b.mkv',
            'original_deleted_at'   => '2026-08-24 00:00:00',
            'original_trashed_path' => '/nonexistent/trash/b.mkv',
        ]);
        self::assertStringNotContainsString('hx-post="/ui/files/601/restore"', $gone);
        self::assertStringContainsString('The original file no longer exists. It is not at /nonexistent/trash/b.mkv', $gone);
    }

    /** A split's original comes back in place of its parts, as the Trash page's Restore This File says. */
    public function testRestoringASplitsOriginalSaysWhatHappensToItsParts(): void
    {
        $copy = $this->createTemporaryFile('split-original', 'Episodes.mkv.trashed');
        $html = $this->render([
            'id'                    => 14,
            'media_file_id'         => 801,
            'new_media_file_id'     => 0,
            'status'                => 'evaluated',
            'effect'                => 'changed',
            'file_path'             => '/media/Show/Episodes.mkv',
            'filename'              => 'Episodes.mkv',
            'file_extension'        => 'mkv',
            'original_deleted_at'   => '2026-08-24 00:00:00',
            'original_trashed_path' => $copy,
        ], ['category' => 'manage', 'class_name' => SplitMultiEpisodeFile::class]);

        self::assertStringContainsString('hx-post="/ui/files/801/restore"', $html);
        self::assertStringContainsString(
            'data-confirm-detail="This file goes back to its old path. Its parts and the subtitle files, NFO files, and thumbnails named for them move to the trash, and its own subtitle files, NFO file, and thumbnail come back. Any other file at that path moves to the trash too. Your media managers and media servers are told."',
            $html,
        );
    }

    public function testARewrittenSubtitleWhoseOriginalIsKeptOffersCompareBesideTheLogAndInTheMenu(): void
    {
        $copy = $this->createTemporaryFile('compare-original', 'Episode.en.ORIGINAL.srt');
        $row = [
            'id'                    => 14,
            'media_file_id'         => 701,
            'new_media_file_id'     => 702,
            'status'                => 'evaluated',
            'effect'                => 'changed',
            'file_path'             => '/media/Show/Episode.en.srt',
            'filename'              => 'Episode.en.srt',
            'file_extension'        => 'srt',
            'new_file_path'         => '/media/Show/Episode.en.srt',
            'new_filename'          => 'Episode.en.srt',
            'original_deleted_at'   => '2026-11-03 00:00:00',
            'original_trashed_path' => $copy,
        ];

        $html = $this->render($row);

        self::assertSame(2, substr_count($html, 'hx-get="/partials/files/701/compare/702" hx-target="#task-monitor-stack-anchor" hx-swap="innerHTML"'), 'An icon button and a Files menu item.');
        self::assertMatchesRegularExpression('~data-tooltip="Compare before and after"\s+aria-label="Compare before and after"~', $html);
        self::assertMatchesRegularExpression('~<div class="menu-sep" role="separator"></div>\s*<button class="menu-item" type="button" role="menuitem" hx-get="/partials/files/701/compare/702"[^>]*>\s*<i class="fa-solid fa-code-compare tmr-files-icon"~', $html);
        self::assertStringContainsString('Compare Before and After', $html);

        self::assertStringNotContainsString('/compare/', $this->render(['original_trashed_path' => '/nonexistent/trash/Episode.en.srt'] + $row), 'No Compare once the original left the trash.');
        $video = ['file_extension' => 'mkv', 'file_path' => '/media/Show/Episode.mkv', 'filename' => 'Episode.mkv'] + $row;
        self::assertStringContainsString('/partials/files/701/compare/702', $this->render($video), 'A video compares from its copy in the trash.');
        $videoGone = ['original_trashed_path' => '/nonexistent/trash/Episode.mkv'] + $video;
        self::assertStringNotContainsString('/compare/', $this->render($videoGone), 'Nothing is left to read.');
        self::assertStringContainsString('/partials/files/701/compare/702', $this->render(['original_has_snapshot' => 1] + $videoGone), 'Its MediaInfo was kept.');
        self::assertStringNotContainsString('/compare/', $this->render(['original_has_snapshot' => 1, 'original_trashed_path' => '/nonexistent/trash/Episode.en.srt'] + $row), 'A subtitle needs its copy.');
    }

    public function testAnInPlaceEditSaysNoCopyWasKeptOrOffersToWriteTheTracksBack(): void
    {
        $row = [
            'id'                  => 15,
            'media_file_id'       => 701,
            'new_media_file_id'   => 702,
            'status'              => 'evaluated',
            'effect'              => 'changed',
            'file_path'           => '/media/Show/c.mkv',
            'filename'            => 'c.mkv',
            'file_extension'      => 'mkv',
            'new_file_path'       => '/media/Show/c.mkv',
            'new_filename'        => 'c.mkv',
            'original_deleted_at' => '2026-08-24 00:00:00',
        ];

        $noCopy = $this->render($row);
        self::assertStringContainsString('No copy was kept', $noCopy);
        self::assertStringNotContainsString('Restore Original', $noCopy);

        $stored = $this->render($row + ['has_track_revert' => 1, 'track_revert_refusal' => '']);
        self::assertStringNotContainsString('No copy was kept', $stored);
        self::assertStringContainsString('hx-post="/ui/files/701/restore"', $stored);
        self::assertStringContainsString('The earlier languages, titles, and flags are written back into the file', $stored);

        // File History's check refused it, so the row names why and offers no write.
        $refused = $this->render($row + ['has_track_revert' => 1, 'track_revert_refusal' => 'The file has changed since this edit, so its track properties cannot be written back.']);
        self::assertStringNotContainsString('hx-post="/ui/files/701/restore"', $refused);
        self::assertStringContainsString('The file has changed since this edit, so its track properties cannot be written back.', $refused);

        // A row the controller did not check is not offered either.
        self::assertStringNotContainsString('hx-post="/ui/files/701/restore"', $this->render($row + ['has_track_revert' => 1]));
    }

    public function testMoveDoesNotOfferTrashRestoreForAFileThatWasRelocated(): void
    {
        $html = $this->render([
            'id'                  => 14,
            'media_file_id'       => 501,
            'new_media_file_id'   => 502,
            'status'              => 'evaluated',
            'effect'              => 'changed',
            'file_path'           => '/media/Old/a.mkv',
            'filename'            => 'a.mkv',
            'file_extension'      => 'mkv',
            'new_file_path'       => '/media/New/a.mkv',
            'new_filename'        => 'a.mkv',
            'original_deleted_at' => '2026-08-24 00:00:00',
        ], ['class_name' => MoveFiles::class]);

        self::assertStringNotContainsString('Restore Original', $html);
        self::assertStringNotContainsString('/ui/files/501/restore', $html);
    }

    /** The result line is in the task's words: its change verb, or what nothing changing means. */
    public function testTheResultLineUsesTheTasksWording(): void
    {
        $changed = $this->render([
            'id' => 14, 'media_file_id' => 701, 'status' => 'evaluated', 'effect' => 'changed',
            'file_path' => '/media/x.mkv', 'filename' => 'x.mkv', 'file_extension' => 'mkv',
        ], ['category' => 'files', 'result_profile' => 'mutation', 'change_verb' => 'copied']);
        $unchanged = $this->render([
            'id' => 15, 'media_file_id' => 702, 'status' => 'evaluated',
            'file_path' => '/media/y.mkv', 'filename' => 'y.mkv', 'file_extension' => 'mkv',
        ]);

        self::assertStringContainsString('<div class="tmr-result tmr-result--changed">Copied</div>', $changed);
        self::assertStringContainsString('<div class="tmr-result tmr-result--unchanged">No Change</div>', $unchanged);
    }

    /**
     * The run's own report replaces the generic wording, and its details sit under it:
     * tags in the tone their row names, a stored row without one drawn plain, and a
     * failure's output as a block.
     */
    public function testTheReportIsTheResultLineAndItsDetailsSitUnderIt(): void
    {
        $changed = $this->render([
            'id' => 16, 'media_file_id' => 801, 'status' => 'evaluated', 'effect' => 'changed',
            'file_path' => '/media/z.mkv', 'filename' => 'z.mkv', 'file_extension' => 'mkv',
            'report_json' => '{"v":1,"summary":"Removed 2 subtitle tracks","details":[{"kind":"tags","label":"Removed","items":[{"text":"Portuguese (Brazil)","title":"Track 4 · ASS"},{"text":"Arabic","title":""}],"tone":"removed"},{"kind":"tags","label":"Styled","items":[{"text":"Track 5","title":""}],"tone":"kept"},{"kind":"tags","label":"Languages","items":[{"text":"English","title":""}]}]}',
        ]);
        self::assertStringContainsString('<div class="tmr-result tmr-result--changed">Removed 2 subtitle tracks</div>', $changed);
        self::assertStringContainsString('<span class="tmr-detail-label">Removed</span>', $changed);
        self::assertStringContainsString('<span class="badge badge--danger badge--wrap" data-tooltip="Track 4 · ASS">Portuguese (Brazil)</span>', $changed);
        self::assertStringContainsString('<span class="badge badge--danger badge--wrap">Arabic</span>', $changed);
        self::assertStringContainsString('<span class="badge badge--muted badge--wrap">Track 5</span>', $changed);
        self::assertStringContainsString('<span class="badge badge--wrap">English</span>', $changed);

        $failed = $this->render([
            'id' => 17, 'media_file_id' => 802, 'status' => 'failed',
            'file_path' => '/media/w.mkv', 'filename' => 'w.mkv', 'file_extension' => 'mkv',
            'report_json' => '{"v":1,"summary":"Remuxing failed with return code: 2","details":[{"kind":"output","text":"Error: <denied>"}]}',
        ]);
        self::assertStringContainsString('<div class="tmr-result tmr-result--failed">Remuxing failed with return code: 2</div>', $failed);
        self::assertStringContainsString('<pre class="tmr-detail-output">Error: &lt;denied&gt;</pre>', $failed);
    }

    /**
     * A report's tags wrap inside the report, because a tag can be a whole file name, such as a
     * sidecar that Rename Files renamed, which would otherwise give the report a horizontal scroll bar.
     */
    public function testALongSidecarNameWrapsInsideTheReport(): void
    {
        $sidecar = 'Show (2001) - S01E01 - ' . str_repeat('A Very Long Episode Title ', 8) . '.en.forced.srt';
        $row = $this->render([
            'id' => 18, 'media_file_id' => 803, 'status' => 'evaluated', 'effect' => 'changed',
            'file_path' => '/media/v.mkv', 'filename' => 'v.mkv', 'file_extension' => 'mkv',
            'report_json' => json_encode(['v' => 1, 'summary' => 'Renamed', 'details' => [['kind' => 'tags', 'label' => 'Sidecars', 'items' => [['text' => $sidecar, 'title' => 'From old.en.forced.srt']], 'tone' => 'changed']]], JSON_THROW_ON_ERROR),
        ], ['category' => 'rename']);

        self::assertStringContainsString('<span class="badge badge--info badge--wrap" data-tooltip="From old.en.forced.srt">' . $sidecar . '</span>', $row);
    }

    /** The queued row of the file in flight reads Processing, and every other queued row reads Queued. */
    public function testTheFileInFlightReadsProcessing(): void
    {
        $row = static fn(int $id): array => [
            'id' => $id, 'media_file_id' => $id, 'status' => 'queued',
            'file_path' => '/media/q' . $id . '.mkv', 'filename' => 'q' . $id . '.mkv', 'file_extension' => 'mkv',
        ];

        $inFlight = $this->render($row(901), inFlightMediaFileId: 901);
        $waiting = $this->render($row(902), inFlightMediaFileId: 901);

        self::assertStringContainsString('tmr-row tmr-processing', $inFlight);
        self::assertStringContainsString('<div class="tmr-result tmr-result--processing">Processing</div>', $inFlight);
        self::assertStringContainsString('fa-spin', $inFlight);
        self::assertStringContainsString('tmr-row tmr-queued', $waiting);
        self::assertStringContainsString('<div class="tmr-result tmr-result--queued">Queued</div>', $waiting);
    }

    /** A resolved row of the file in flight keeps its outcome. */
    public function testAResolvedRowIgnoresTheFileInFlight(): void
    {
        $html = $this->render([
            'id' => 903, 'media_file_id' => 903, 'status' => 'evaluated',
            'file_path' => '/media/r.mkv', 'filename' => 'r.mkv', 'file_extension' => 'mkv',
        ], inFlightMediaFileId: 903);

        self::assertStringContainsString('tmr-row tmr-unchanged', $html);
    }

    /** A Check task's match is a problem, so it carries the warning icon, and a Find task's match keeps the success icon. */
    public function testACheckMatchIsFlaggedAndAFindMatchIsAHit(): void
    {
        $row = [
            'id' => 904, 'media_file_id' => 904, 'status' => 'evaluated', 'effect' => 'matched', 'matched' => 1,
            'file_path' => '/media/m.mkv', 'filename' => 'm.mkv', 'file_extension' => 'mkv',
        ];
        $check = $this->render($row, ['category' => 'check', 'result_profile' => 'finder', 'result_words' => ['match' => 'Flagged', 'not_match' => 'Not flagged']]);
        $find = $this->render($row, ['category' => 'find', 'result_profile' => 'finder']);

        self::assertStringContainsString('tmr-row tmr-flagged', $check);
        self::assertStringContainsString('<div class="tmr-result tmr-result--flagged">Flagged</div>', $check);
        self::assertStringContainsString('fa-triangle-exclamation', $check);
        self::assertStringContainsString('tmr-row tmr-found', $find);
        self::assertStringContainsString('<div class="tmr-result tmr-result--found">Found</div>', $find);
        self::assertStringNotContainsString('fa-triangle-exclamation', $find);
    }

    /** A Finder's unmatched row is named after its not-match word. */
    public function testAnUnmatchedFinderRowIsNamedAfterItsNotMatchWord(): void
    {
        $row = [
            'id' => 905, 'media_file_id' => 905, 'status' => 'evaluated',
            'file_path' => '/media/n.mkv', 'filename' => 'n.mkv', 'file_extension' => 'mkv',
        ];

        self::assertStringContainsString('>Not flagged</div>', $this->render($row, ['category' => 'check', 'result_profile' => 'finder', 'result_words' => ['match' => 'Flagged', 'not_match' => 'Not flagged']]));
        self::assertStringContainsString('>Not a match</div>', $this->render($row, ['category' => 'find', 'result_profile' => 'finder']));
    }

    /** The run made the output and it waits for Accept, so the row reads as done rather than unchanged. */
    public function testAStagedFileShowsACheckmarkAndARejectedOneSaysSo(): void
    {
        $row = [
            'id' => 906, 'media_file_id' => 906, 'status' => 'evaluated', 'effect' => 'staged', 'report_json' => FileReport::summary('Converted MP4 to MKV')->toJson(),
            'file_path' => '/media/s.mp4', 'filename' => 's.mp4', 'file_extension' => 'mp4',
        ];
        $staged = $this->render($row, ['category' => 'files', 'result_profile' => 'mutation', 'change_verb' => 'converted']);

        self::assertStringContainsString('tmr-row tmr-staged', $staged);
        self::assertStringContainsString('fa-box-open', $staged);
        self::assertStringContainsString('>Converted MP4 to MKV</div>', $staged);
        self::assertStringNotContainsString('fa-equals', $staged);

        $rejected = $this->render(['effect' => 'rejected'] + $row);
        self::assertStringContainsString('tmr-row tmr-rejected', $rejected);
        self::assertStringContainsString('>Rejected: Converted MP4 to MKV</div>', $rejected);
    }

    /**
     * The run that staged a file a person rejected offers Allow Again on that row for as long as
     * the task's skip of the file stands, which the row reads from the skip itself, and a later
     * run that passed over the file keeps its own Allow Again as it was.
     */
    public function testTheStagingRunsRejectedRowOffersAllowAgainWhileTheSkipStands(): void
    {
        $row = [
            'id' => 908, 'media_file_id' => 908, 'status' => 'evaluated', 'effect' => 'rejected',
            'report_json' => FileReport::summary(\App\Tasks\Staging\StagedDecisionReport::REJECTED_AND_SKIPPED)->toJson(),
            'file_path' => '/media/s.mkv', 'filename' => 's.mkv', 'file_extension' => 'mkv',
        ];
        $definition = ['category' => 'files', 'result_profile' => 'mutation'];

        $standing = $this->render(['skip_stands' => 1] + $row, $definition);
        self::assertStringContainsString('tmr-allow-again-btn', $standing);
        self::assertStringContainsString('hx-post="/ui/tasks/1/allow-again"', $standing);
        self::assertStringContainsString('&quot;media_file_id&quot;:&quot;908&quot;', $standing);

        self::assertStringNotContainsString('tmr-allow-again-btn', $this->render(['skip_stands' => 0] + $row, $definition));
        self::assertStringNotContainsString('tmr-allow-again-btn', $this->render($row, $definition));
        self::assertStringNotContainsString('tmr-allow-again-btn', $this->render(['skip_stands' => 1, 'effect' => 'staged'] + $row, $definition));

        $later = ['status' => 'skipped', 'effect' => '', 'report_json' => FileReport::summary('Rejected on Dec 20, so this task skips it')->withCode(FileReport::CODE_REJECTED)->toJson()] + $row;
        self::assertStringContainsString('tmr-allow-again-btn', $this->render(['skip_stands' => 0] + $later, $definition));
    }

    /**
     * The staging run's rejected row says the task skips the file on later runs only while the
     * skip stands, which the row reads from the skip as it reads Allow Again, so a lifted skip
     * leaves "Rejected in Staged Files" and a file rejected again says it is skipped again.
     */
    public function testARejectedRowSaysTheFileIsSkippedOnlyWhileTheSkipStands(): void
    {
        $row = [
            'id' => 909, 'media_file_id' => 909, 'status' => 'evaluated', 'effect' => 'rejected',
            'report_json' => \App\Tasks\Staging\StagedDecisionReport::rejected(FileReport::summary('Split into 2 parts' . \App\Tasks\Staging\StagedDecisionReport::WAITING))->toJson(),
            'file_path' => '/media/s.mkv', 'filename' => 's.mkv', 'file_extension' => 'mkv',
        ];
        $definition = ['category' => 'files', 'result_profile' => 'mutation'];
        $line = static function (string $html): string {
            preg_match('~>Rejected: (.*?)</div>~s', $html, $found);

            return trim((string) preg_replace('~\s+~', ' ', strip_tags($found[1] ?? '')));
        };

        $standing = $this->render(['skip_stands' => 1] + $row, $definition);
        self::assertSame('Rejected in Staged Files, and skipped on later runs', $line($standing));
        self::assertStringContainsString('Staged change: Split into 2 parts<', $standing);
        self::assertStringNotContainsString('waiting in', $standing);

        $lifted = $this->render(['skip_stands' => 0] + $row, $definition);
        self::assertSame('Rejected in Staged Files', $line($lifted));
        self::assertStringNotContainsString('skipped on later runs', $lifted);
    }

    /** A file the task could not work on reads apart from one that needed nothing. */
    public function testASkipThatCouldNotBeDoneLooksDifferentFromOneThatNeededNothing(): void
    {
        $definition = ['category' => 'files', 'result_profile' => 'mutation', 'class_name' => RepairDurationMismatch::class];
        $row = static fn(string $reason): array => [
            'id' => 907, 'media_file_id' => 907, 'status' => 'skipped', 'report_json' => FileReport::summary($reason)->toJson(),
            'file_path' => '/media/b.mkv', 'filename' => 'b.mkv', 'file_extension' => 'mkv',
        ];
        $blocked = $this->render($row('The difference of 12.5 s is over the 10 s that is trimmed automatically'), $definition);
        $needless = $this->render($row('Nothing to trim'), $definition);

        self::assertStringContainsString('tmr-row tmr-blocked', $blocked);
        self::assertStringContainsString('fa-road-barrier', $blocked);
        self::assertStringContainsString('tmr-result--blocked', $blocked);
        self::assertStringContainsString('tmr-row tmr-skipped', $needless);
        self::assertStringContainsString('fa-forward', $needless);
    }

    /**
     * A blocked row offers Retry where a failed row does, which runs the task again on that file
     * alone as a blocked file, and once a later task retries it the row names that task instead.
     */
    public function testABlockedRowOffersRetryAsAFailedRowDoes(): void
    {
        $definition = ['category' => 'files', 'result_profile' => 'mutation', 'class_name' => RepairDurationMismatch::class];
        $row = [
            'id' => 908, 'media_file_id' => 908, 'status' => 'skipped',
            'report_json' => FileReport::summary('The difference of 12.5 s is over the 10 s that is trimmed automatically')->toJson(),
            'file_path' => '/media/c.mkv', 'filename' => 'c.mkv', 'file_extension' => 'mkv',
        ];

        $blocked = $this->render($row, $definition);
        if (preg_match('~<button\b[^>]*class="[^"]*tmr-retry-btn[^"]*"[^>]*>~', $blocked, $match) !== 1) {
            self::fail('A blocked row offers no Retry.');
        }
        self::assertStringContainsString('hx-post="/ui/tasks/1/retry"', $match[0]);
        self::assertSame(['blocked' => '1', 'media_file_ids' => '908'], json_decode(html_entity_decode((string) preg_replace('~^.*hx-vals="([^"]*)".*$~s', '$1', $match[0]), ENT_QUOTES), true));

        $retried = $this->render(['retried_in_job_id' => 24] + $row, $definition);
        self::assertStringNotContainsString('tmr-retry-btn', $retried);
        self::assertStringContainsString('Retried in task #24', $retried);

        $needless = $this->render(['report_json' => FileReport::summary('Nothing to trim')->toJson()] + $row, $definition);
        self::assertStringNotContainsString('tmr-retry-btn', $needless, 'A file that needed nothing offers Retry.');
    }

    /**
     * A row that stands for a whole series, as the Plex lock task's rows and the row of a
     * tvshow.nfo do, is named for the series, and its path is the series folder rather than the
     * first file the run was given for it.
     */
    public function testATitleRowShowsTheTitleAndItsFolder(): void
    {
        $html = $this->render([
            'id' => 919, 'media_file_id' => 919, 'status' => 'evaluated', 'effect' => 'changed',
            'report_json' => FileReport::summary('Locked 12 episode titles and summaries')->withSubject('Other Show (2019)')->toJson(),
            'file_path' => '/media/TV/Other Show (2019)/Season 01/Other Show (2019) - S01E01.mkv',
            'filename' => 'Other Show (2019) - S01E01.mkv', 'file_extension' => 'mkv',
        ], ['category' => 'metadata', 'result_profile' => 'metadata']);

        self::assertStringContainsString('<span class="tmr-name-head">Other Show (2019)</span>', $html);
        self::assertStringContainsString('<span class="tmr-path-label">Folder</span>', $html);
        self::assertStringContainsString('>' . ViewEscape::shownPath('/media/TV/Other Show (2019)') . '</span>', $html);
        self::assertStringNotContainsString('>/media/TV/Other Show (2019)/Season 01/Other Show (2019) - S01E01.mkv</span>', $html);
    }

    /** A file that needed nothing shows a gray check, never the equals sign. */
    public function testAFileThatNeededNothingShowsACheck(): void
    {
        $html = $this->render([
            'id' => 908, 'media_file_id' => 908, 'status' => 'evaluated', 'effect' => 'unchanged',
            'file_path' => '/media/u.mkv', 'filename' => 'u.mkv', 'file_extension' => 'mkv',
        ], ['category' => 'files', 'result_profile' => 'mutation']);

        self::assertStringContainsString('tmr-row tmr-unchanged', $html);
        self::assertStringContainsString('<span class="tmr-status-icon" aria-hidden="true"><i class="fa-solid fa-check"></i></span>', $html);
        self::assertStringNotContainsString('fa-equals', $html);
    }

    /** A file left because an earlier output waits in Staged Files shows the Staged Files box. */
    public function testAFileWaitingInStagedFilesShowsTheStagedBox(): void
    {
        $html = $this->render([
            'id' => 909, 'media_file_id' => 909, 'status' => 'skipped',
            'report_json' => FileReport::summary(FileReport::REASON_STAGED)->toJson(),
            'file_path' => '/media/w.mkv', 'filename' => 'w.mkv', 'file_extension' => 'mkv',
        ], ['category' => 'files', 'result_profile' => 'mutation']);

        self::assertStringContainsString('tmr-row tmr-waiting-in-staged', $html);
        self::assertStringContainsString('fa-box-open', $html);
        self::assertStringContainsString('tmr-result--waiting-in-staged', $html);
    }

    /** A restored original marks its row with words, so the mark survives a refresh and a reopen. */
    public function testARestoredRowSaysTheOriginalWasRestored(): void
    {
        $html = $this->render([
            'id' => 910, 'media_file_id' => 910, 'status' => 'evaluated', 'effect' => 'changed', 'restored' => 1,
            'file_path' => '/media/r.mkv', 'filename' => 'r.mkv', 'file_extension' => 'mkv',
        ], ['category' => 'files', 'result_profile' => 'mutation', 'change_verb' => 'converted']);

        self::assertStringContainsString('tmr-row tmr-restored', $html);
        self::assertStringContainsString('fa-rotate-left', $html);
        self::assertMatchesRegularExpression('~data-restored-mark>.*Original restored</div>~', $html);
    }

    /** A deferred file that a later task retries names that task and opens it, and a failed one offers no second Retry. */
    public function testARetriedRowNamesTheTaskThatRetriesIt(): void
    {
        $deferred = $this->render([
            'id' => 911, 'media_file_id' => 911, 'status' => 'skipped', 'effect' => 'deferred', 'retried_in_job_id' => 21,
            'file_path' => '/media/d.mkv', 'filename' => 'd.mkv', 'file_extension' => 'mkv',
        ], ['category' => 'files', 'result_profile' => 'mutation']);
        self::assertStringContainsString('tmr-row tmr-deferred', $deferred);
        self::assertStringContainsString('fa-hourglass-half', $deferred);
        self::assertStringContainsString('Retried in task #21', $deferred);
        self::assertStringContainsString('data-action="task-monitor.open-task" data-job-id="21">Open Task #21</button>', $deferred);

        $failed = $this->render([
            'id' => 912, 'media_file_id' => 912, 'status' => 'failed', 'retried_in_job_id' => 22,
            'file_path' => '/media/f.mkv', 'filename' => 'f.mkv', 'file_extension' => 'mkv',
        ], ['category' => 'files', 'result_profile' => 'mutation']);
        self::assertStringContainsString('Retried in task #22', $failed);
        self::assertStringNotContainsString('tmr-retry-btn', $failed);

        $notRetried = $this->render([
            'id' => 913, 'media_file_id' => 913, 'status' => 'failed',
            'file_path' => '/media/g.mkv', 'filename' => 'g.mkv', 'file_extension' => 'mkv',
        ], ['category' => 'files', 'result_profile' => 'mutation']);
        self::assertStringNotContainsString('Retried in task', $notRetried);
        self::assertStringContainsString('tmr-retry-btn', $notRetried);
    }

    /**
     * A subtitle file that waits in Staged Files, as Clean, Fix, and Retime Subtitle Files and
     * Remove ASS Tags from SRT Files leave one, offers Compare Before and After beside the log and
     * in the Files menu, which opens the diff Staged Files shows. A video that waits keeps the
     * MediaInfo compare of Staged Files and offers no such item here.
     */
    public function testASubtitleFileThatWaitsInStagedFilesOffersCompareBeforeAndAfter(): void
    {
        $row = [
            'id' => 915, 'media_file_id' => 915, 'status' => 'evaluated', 'effect' => 'staged',
            'file_path' => '/media/Show/Episode.en.srt', 'filename' => 'Episode.en.srt', 'file_extension' => 'srt',
            'staged_output_id' => 12, 'staged_outputs_json' => '[{"role":"in_place","final_path":"/media/Show/Episode.en.srt"}]',
        ];

        $html = $this->render($row);

        self::assertSame(2, substr_count($html, 'hx-get="/partials/staged/12/compare" hx-target="#task-monitor-stack-anchor" hx-swap="innerHTML"'), 'An icon button and a Files menu item.');
        self::assertMatchesRegularExpression('~<div class="menu-sep" role="separator"></div>\s*<button class="menu-item" type="button" role="menuitem" hx-get="/partials/staged/12/compare"[^>]*>\s*<i class="fa-solid fa-code-compare tmr-files-icon"~', $html);
        self::assertStringContainsString('Compare Before and After', $html);
        self::assertStringContainsString('data-action="preview.open-staged"', $html, 'The output is still previewed.');

        $video = ['file_path' => '/media/Show/Episode.mkv', 'filename' => 'Episode.mkv', 'file_extension' => 'mkv',
            'staged_outputs_json' => '[{"role":"replacement","final_path":"/media/Show/Episode.mkv"}]'] + $row;
        self::assertStringNotContainsString('/partials/staged/12/compare', $this->render($video, ['category' => 'files', 'result_profile' => 'mutation']));
    }

    /** A staged output and each staged part open in the staged player from the Files menu. */
    public function testStagedOutputsArePreviewedFromTheFilesMenu(): void
    {
        $html = $this->render([
            'id' => 914, 'media_file_id' => 914, 'status' => 'evaluated', 'effect' => 'staged',
            'file_path' => '/media/Show/Show.S01E01-E02.mkv', 'filename' => 'Show.S01E01-E02.mkv', 'file_extension' => 'mkv',
            'staged_output_id' => 7,
            'staged_outputs_json' => '[{"role":"part","final_path":"/media/Show/Show.S01E01.mkv","start_seconds":0},'
                . '{"role":"part","final_path":"/media/Show/Show.S01E02.mkv","start_seconds":12.5},'
                . '{"role":"original_archive","final_path":"/media/Show/.trash/Show.S01E01-E02.mkv"}]',
        ], ['category' => 'files', 'result_profile' => 'mutation']);

        self::assertSame(2, substr_count($html, 'data-action="preview.open-staged"'));
        self::assertStringContainsString('data-staged-id="7"', $html);
        self::assertStringContainsString('data-index="1"', $html);
        self::assertStringContainsString('Part 2', $html);
        self::assertStringNotContainsString('original_archive', $html);
    }

    /**
     * Each subtitle track a run names in its report is viewed, compared, and edited from the
     * Files menu, whichever task wrote it: read out of the staged video while it waits, where
     * Edit opens Edit Subtitles on the track in the copy, and out of the new version once it is in
     * the library. A track with no text before it, as one read from pictures, has no Compare.
     */
    public function testEachSubtitleTrackTheRunWroteIsViewedComparedAndEditedFromTheFilesMenu(): void
    {
        $report = FileReport::summary('Added 2 SRT tracks')->withSubtitleOutputs([
            new SubtitleOutput(3, 'Subtitle 4, Signs (Converted from ASS)', 2, 'ass'),
            new SubtitleOutput(5, 'Subtitle 6, English (Converted from PGS)'),
        ])->toJson();
        $staged = $this->render([
            'id' => 930, 'media_file_id' => 930, 'status' => 'evaluated', 'effect' => 'staged',
            'file_path' => '/media/Movie/Movie.mkv', 'filename' => 'Movie.mkv', 'file_extension' => 'mkv',
            'staged_output_id' => 8, 'staged_outputs_json' => '[{"role":"replacement","final_path":"/media/Movie/Movie.mkv"}]',
            'report_json' => $report,
        ], ['category' => 'files', 'result_profile' => 'mutation']);

        self::assertSame(2, substr_count($staged, 'data-action="preview.open-subtitle-track"'));
        self::assertStringContainsString('data-url="/ui/staged/8/outputs/0/embedded-subtitle?track=3&amp;format=srt"', $staged);
        self::assertSame(1, substr_count($staged, 'hx-get="/partials/staged/8/outputs/0/subtitle-tracks/compare?before=2&amp;before_format=ass&amp;after=3&amp;'));
        self::assertSame(2, substr_count($staged, 'data-action="subtitle-output.edit"'));
        self::assertStringContainsString('data-staged-id="8" data-track="3"', $staged);
        self::assertStringContainsString('data-staged-id="8" data-track="5"', $staged);
        self::assertStringNotContainsString('aria-disabled="true"', $staged);

        $installed = $this->render([
            'id' => 931, 'media_file_id' => 931, 'new_media_file_id' => 932, 'status' => 'evaluated', 'effect' => 'changed',
            'file_path' => '/media/Movie/Movie.mkv', 'filename' => 'Movie.mkv', 'file_extension' => 'mkv',
            'report_json' => $report,
        ], ['category' => 'files', 'result_profile' => 'mutation']);

        self::assertStringContainsString('data-url="/ui/files/932/embedded-subtitle?track=5&amp;format=srt"', $installed);
        self::assertStringContainsString('hx-get="/partials/files/932/subtitle-tracks/compare?before=2', $installed);
        self::assertSame(2, substr_count($installed, 'data-action="subtitle-output.edit" data-file-id="932"'));
    }

    /**
     * A track a run rewrote in its place, as Clean Embedded Subtitles cleans one, has its text
     * before in the video the run read: the library's video while the output waits, and the
     * original's copy in the trash once the output is in the library. Compare reads that video,
     * and is left out once nothing holds it. A track in ASS is viewed and compared as ASS.
     */
    public function testARewrittenTrackComparesWithTheSameTrackOfTheVideoTheRunRead(): void
    {
        $report = FileReport::summary('Cleaned 2 subtitle tracks')->withSubtitleOutputs([
            new SubtitleOutput(1, 'Subtitle 2, English', 1, 'srt', 'srt', true),
            new SubtitleOutput(2, 'Subtitle 3, Signs', 2, 'ass', 'ass', true),
        ])->toJson();
        $staged = $this->render([
            'id' => 940, 'media_file_id' => 940, 'status' => 'evaluated', 'effect' => 'staged',
            'file_path' => '/media/Movie/Movie.mkv', 'filename' => 'Movie.mkv', 'file_extension' => 'mkv',
            'staged_output_id' => 9, 'staged_outputs_json' => '[{"role":"replacement","final_path":"/media/Movie/Movie.mkv"}]',
            'report_json' => $report,
        ], ['category' => 'files', 'result_profile' => 'mutation']);

        self::assertStringContainsString('hx-get="/partials/staged/9/outputs/0/subtitle-tracks/compare?before=1&amp;before_format=srt&amp;after=1&amp;name=Subtitle+2%2C+English&amp;before_file=940"', $staged);
        self::assertStringContainsString('data-url="/ui/staged/9/outputs/0/embedded-subtitle?track=2&amp;format=ass" data-format="ass"', $staged);
        self::assertStringContainsString('before=2&amp;before_format=ass&amp;after=2&amp;name=Subtitle+3%2C+Signs&amp;after_format=ass&amp;before_file=940"', $staged);

        $copy = $this->createTemporaryFile('rewritten-original', 'Movie.mkv');
        $installed = [
            'id' => 941, 'media_file_id' => 941, 'new_media_file_id' => 942, 'status' => 'evaluated', 'effect' => 'changed',
            'file_path' => '/media/Movie/Movie.mkv', 'filename' => 'Movie.mkv', 'file_extension' => 'mkv',
            'original_deleted_at' => '2026-12-19 00:00:00', 'original_trashed_path' => $copy,
            'report_json' => $report,
        ];
        self::assertSame(2, substr_count($this->render($installed, ['category' => 'files', 'result_profile' => 'mutation']), '&amp;before_file=941"'));

        $gone = $this->render(['original_trashed_path' => '/nonexistent/trash/Movie.mkv'] + $installed, ['category' => 'files', 'result_profile' => 'mutation']);
        self::assertStringNotContainsString('subtitle-tracks/compare', $gone, 'Nothing holds the text before once the original left the trash.');
        self::assertSame(2, substr_count($gone, 'data-action="preview.open-subtitle-track"'));
    }

    /** A file the run added from this row's file, such as an extracted audio track, is previewed from the menu. */
    public function testAnAddedFileIsPreviewedFromTheFilesMenu(): void
    {
        $html = $this->render([
            'id' => 915, 'media_file_id' => 915, 'status' => 'evaluated', 'effect' => 'changed',
            'file_path' => '/media/Movie/Movie.mkv', 'filename' => 'Movie.mkv', 'file_extension' => 'mkv',
            'added_files_json' => '[{"id":916,"path":"/media/Movie/Movie.hin.aac","name":"Movie.hin.aac","extension":"aac"}]',
        ], ['category' => 'files', 'result_profile' => 'mutation']);

        self::assertStringContainsString('data-action="preview.open" data-file-id="916"', $html);
        self::assertStringContainsString('Added <span class="tmr-files-state">', $html);
    }

    /**
     * Each .plexmatch or NFO file a run wrote opens from the Files menu by the event that recorded
     * it, never by its path, so the request names no file of its own. The row's live video keeps
     * its entry, so the row offers a menu rather than one preview button, and a stored entry
     * without an id or a name is left out.
     */
    public function testAWrittenFileIsViewedFromTheFilesMenu(): void
    {
        $html = $this->render([
            'id' => 920, 'media_file_id' => 920, 'status' => 'evaluated', 'effect' => 'changed',
            'file_path' => '/tv/A/S01E01.mkv', 'filename' => 'S01E01.mkv', 'file_extension' => 'mkv',
            'written_files_json' => '[{"id":71,"name":"tvshow.nfo","path":"/tv/A/tvshow.nfo"},{"id":72,"name":".plexmatch","path":"/tv/A/.plexmatch"},{"id":0,"name":"x.nfo","path":"/x.nfo"},{"id":73,"name":"","path":"/y.nfo"}]',
        ], ['category' => 'metadata', 'result_profile' => 'metadata']);

        self::assertStringContainsString('hx-get="/partials/tasks/1/written/71"', $html);
        self::assertStringContainsString('hx-get="/partials/tasks/1/written/72"', $html);
        self::assertSame(2, substr_count($html, '/written/'), 'An entry without an id or a name is left out.');
        self::assertStringContainsString('Written <span class="tmr-files-state"><bdi>tvshow.nfo</bdi></span>', $html);
        self::assertStringContainsString('aria-label="View the written file: .plexmatch"', $html);
        self::assertStringNotContainsString('/tv/A/tvshow.nfo', $html, 'The row never names the path the view opens.');
        self::assertStringContainsString('tmr-files-btn', $html);
        self::assertStringContainsString('<span class="tmr-files-count">3</span>', $html);
    }

    /**
     * A row that stands for a tvshow.nfo or an album.nfo, which is no library file, is the file the
     * run wrote, so its one control views it by the row, and a dry run's row, which wrote nothing,
     * and a row of another file offer no such view.
     */
    public function testARowOfAWrittenSeriesFileViewsItByTheRow(): void
    {
        $row = ['id' => 41, 'media_file_id' => 0, 'status' => 'evaluated', 'effect' => 'changed', 'file_path' => '/tv/Show & Tell/tvshow.nfo'];

        $html = $this->render($row, ['category' => 'metadata', 'result_profile' => 'metadata']);

        self::assertStringContainsString('hx-get="/partials/tasks/1/written-row/41"', $html);
        self::assertStringContainsString('aria-label="View the written file: tvshow.nfo"', $html);
        self::assertStringNotContainsString('tmr-files-btn', $html, 'One written file is one button.');
        self::assertStringNotContainsString('written-row', $this->render([...$row, 'effect' => 'would_change'], ['category' => 'metadata']));
        self::assertStringNotContainsString('written-row', $this->render([...$row, 'file_path' => '/tv/Show/notes.txt'], ['category' => 'metadata']));
    }

    /** Each subtitle track's original appears once, named by its track, language, format, and title. */
    public function testEachTracksOriginalAppearsOnceWithItsTrack(): void
    {
        $html = $this->render([
            'id' => 917, 'media_file_id' => 917, 'status' => 'evaluated', 'effect' => 'changed',
            'file_path' => '/media/m.mkv', 'filename' => 'm.mkv', 'file_extension' => 'mkv',
            'trash_copies_json' => '['
                . '{"id":51,"role":"extracted_subtitle","trash_path":"/t/m.ORIGINAL.ass","track":3,"track_json":"{\"language\":\"eng\",\"format\":\"ass\",\"title\":\"English Dialogue\"}"},'
                . '{"id":52,"role":"extracted_subtitle","trash_path":"/t/m.ORIGINAL.srt","track":3,"track_json":"{\"language\":\"eng\",\"format\":\"srt\"}"},'
                . '{"id":53,"role":"extracted_subtitle","trash_path":"/t/m.ORIGINAL2.ass","track":4,"track_json":"{\"language\":\"spa\",\"format\":\"ass\",\"title\":\"Dialogue\"}"}'
                . ']',
        ], ['category' => 'subtitle']);

        self::assertStringContainsString('Track 3, eng, ASS, English Dialogue', $html);
        self::assertStringContainsString('Track 4, spa, ASS, Dialogue', $html);
        self::assertStringNotContainsString('m.ORIGINAL.srt', $html);
        self::assertSame(2, substr_count($html, 'Extracted subtitle <span'));
    }

    /** The label of a details row and its chips sit in two cells, so the chips of every row line up. */
    public function testADetailsRowPutsItsLabelAndItsChipsInTwoCells(): void
    {
        $report = new FileReport('Unlike the most common audio layout in the season', [
            \App\Tasks\Batch\Results\FileReportDetail::tags('Audio', [['text' => 'eng']], \App\Tasks\Batch\Results\FileReportTagTone::Fact),
        ]);
        $html = $this->render([
            'id' => 918, 'media_file_id' => 918, 'status' => 'evaluated', 'effect' => 'matched', 'matched' => 1,
            'report_json' => $report->toJson(),
            'file_path' => '/media/a.mkv', 'filename' => 'a.mkv', 'file_extension' => 'mkv',
        ], ['category' => 'find', 'result_profile' => 'finder']);

        self::assertMatchesRegularExpression('~<span class="tmr-detail-label">Audio</span>\s*<span class="tmr-detail-items">~', $html);
    }

    /** A row with no report has no details block, so the toggle leaves it one line. */
    public function testARowWithoutAReportHasNoDetails(): void
    {
        $html = $this->render([
            'id' => 18, 'media_file_id' => 803, 'status' => 'evaluated',
            'file_path' => '/media/v.mkv', 'filename' => 'v.mkv', 'file_extension' => 'mkv',
        ]);

        self::assertStringNotContainsString('tmr-details', $html);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $definition
     */
    private function render(array $row, array $definition = ['category' => 'subtitle'], int $inFlightMediaFileId = 0): string
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $prepared = \App\Web\Services\TaskMonitorRowData::fromRow($row)->log(new \App\Core\Utils\ResultHandler(new \Tests\Support\Logging\SpyLogger()), __METHOD__);
        self::assertTrue($prepared->isSuccess());
        $row = $prepared->getValue();

        return $renderer->render('partials/task-monitor-row.php', [
            'row'        => $row,
            'jobId'      => 1,
            'inFlightMediaFileId' => $inFlightMediaFileId,
            'csrfToken'  => 'test-token',
            'definition' => $definition,
        ]);
    }
}
