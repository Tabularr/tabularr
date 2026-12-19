<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\MediaKind;
use App\Core\Utils\LanguageUtils;
use App\Library\TitleTags\Models\EffectiveTitleTag;
use App\Web\Presenters\MediaComparisonTable;
use App\Web\Presenters\MediaFolderFilesTable;
use App\Web\Presenters\MediaTrackTotals;
use App\Web\Presenters\TitleTagGroups;
use App\Web\Repositories\MediaComparisonFile;
use App\Web\Repositories\MediaComparisonTrack;
use App\Web\Repositories\MediaFolderFile;
use PHPUnit\Framework\TestCase;

/**
 * The sheet's fetched panes: a comparison table with its volume control and marks, a folder's
 * track totals, and the Tags pane's groups.
 */
final class MediaDetailComparisonPartialsTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/partials/media-detail/';

    /**
     * The panel's own file is the selected row, the odd value is marked with the usual one in its
     * title, and the volume control names each season with its count in a box of its own.
     */
    public function testAComparisonMarksTheOddValueAndSelectsTheCurrentFile(): void
    {
        $files = [
            self::file(1, 1, 'HEVC 1080p'),
            self::file(2, 1, 'HEVC 1080p'),
            self::file(3, 1, 'AVC 1080p'),
        ];
        $html = $this->comparison($files, [
            ['volume' => 1, 'label' => 'Season 1', 'count' => 3],
            ['volume' => 2, 'label' => 'Season 2', 'count' => 1208],
        ]);

        self::assertStringContainsString('data-comparison-source="/partials/title/12/files?file=2&amp;kind=series"', $html);
        self::assertSame(1, preg_match('/is-active"\s+aria-pressed="true"\s+data-action="media-panel\.volume" data-volume="1">Season 1 <span class="segmented-control__count">3<\/span><\/button>/u', $html));
        self::assertStringContainsString('data-volume="2">Season 2 <span class="segmented-control__count">1,208</span></button>', $html);
        self::assertStringContainsString('A marked value is unlike most of these files.', $html);
        self::assertStringContainsString('<tr class="is-selected" aria-current="true" data-file-id="2">', $html);
        self::assertStringContainsString('<td class="media-detail__odd" data-tooltip="Most of these: HEVC 1080p">AVC 1080p</td>', $html);
        self::assertSame(1, substr_count($html, 'media-detail__odd'));
        self::assertStringContainsString('<th>Ep</th>', $html);
        self::assertStringContainsString('<td>E03</td>', $html);
    }

    /**
     * Above the songs of each release other than the album's own, a row that spans the table names
     * the release, and two releases of one name each have their own row.
     */
    public function testTheSongsOfAnotherReleaseHaveARowThatNamesIt(): void
    {
        $songs = [
            self::song(1, '', ''),
            self::song(2, '', ''),
            self::song(3, 'deluxe-id', 'Surface <Deluxe> & "More"'),
            self::song(4, 'deluxe-id', 'Surface <Deluxe> & "More"'),
            self::song(5, 'demo-id', 'demo-id'),
            self::song(6, 'live-id', 'Surface'),
            self::song(7, 'other-id', 'Surface'),
        ];
        $html = self::render('comparison.php', [
            'files' => $songs,
            'columns' => MediaComparisonTable::chosenColumns('runtime,size'),
            'currentFileId' => 1,
            'kind' => MediaKind::Music,
            'volumes' => [],
            'volume' => '1',
            'source' => '/partials/title/12/files?file=1&kind=music',
        ]);

        self::assertSame(4, substr_count($html, '<tr class="data-table__group">'));
        self::assertSame(1, preg_match(
            '#data-file-id="2">.*?</tr>\s*<tr class="data-table__group">\s*<th scope="colgroup" colspan="4"><bdi>Surface &lt;Deluxe&gt; &amp; &quot;More&quot;</bdi></th>\s*</tr>\s*<tr data-file-id="3">#s',
            $html,
        ));
        self::assertSame(1, preg_match('#data-file-id="4">.*?</tr>\s*<tr class="data-table__group">\s*<th scope="colgroup" colspan="4"><bdi>demo-id</bdi></th>\s*</tr>\s*<tr data-file-id="5">#s', $html));
        self::assertSame(1, preg_match('#data-file-id="6">.*?</tr>\s*<tr class="data-table__group">\s*<th scope="colgroup" colspan="4"><bdi>Surface</bdi></th>\s*</tr>\s*<tr data-file-id="7">#s', $html));
        self::assertSame(1, preg_match('#<tbody>\s*<tr class="is-selected" aria-current="true" data-file-id="1">#', $html), 'the album\'s own songs come first with no row above them');
    }

    /** A title's comparison opens each row's file, and the row's title takes the keyboard. */
    public function testATitlesComparisonOpensEachRowsFile(): void
    {
        $html = self::render('comparison.php', [
            'files' => [self::file(1, 1, 'HEVC 1080p'), self::file(2, 1, 'HEVC 1080p')],
            'columns' => MediaComparisonTable::chosenColumns('video'),
            'currentFileId' => 2,
            'kind' => MediaKind::Series,
            'volumes' => [],
            'volume' => '1',
            'source' => '/partials/title/12/files?file=2&kind=series',
            'opensFiles' => true,
        ]);

        self::assertStringContainsString('<table class="data-table data-table--sm data-table--pan data-table--sticky data-table--hover data-table--select">', $html);
        self::assertStringContainsString('<tr data-file-id="1" data-action="media-panel.open-file">', $html);
        self::assertStringContainsString('<tr class="is-selected" aria-current="true" data-file-id="2" data-action="media-panel.open-file">', $html);
        self::assertStringContainsString('<td><button type="button" class="media-detail__file-open" data-tooltip="Show this file\'s details"><bdi>Episode 1</bdi></button></td>', $html);
    }

    /**
     * With nothing marked and one volume, the row over the table holds the Columns button alone,
     * at its end, for the episode columns' menu.
     */
    public function testAnEvenComparisonKeepsItsRowForColumns(): void
    {
        $html = $this->comparison([self::file(1, 1, 'HEVC 1080p'), self::file(2, 1, 'HEVC 1080p')], []);

        self::assertSame(1, preg_match('#<div class="media-detail__filters">\s*<button type="button" class="btn btn--sm media-detail__filters-end" data-action="media-panel.toggle-columns"\s+aria-haspopup="dialog" aria-expanded="false" aria-controls="media-panel-columns"#', $html));
        self::assertStringNotContainsString('media-detail__note', $html);
        self::assertStringNotContainsString('segmented-control', $html);
        self::assertStringNotContainsString('media-detail__odd', $html);
    }

    /** The selection's comparison opens the selection's own Columns menu. */
    public function testASelectionsComparisonOpensItsOwnColumnsMenu(): void
    {
        $html = self::render('comparison.php', [
            'files' => [self::file(1, 1, 'HEVC 1080p')],
            'columns' => MediaComparisonTable::chosenColumns('video'),
            'currentFileId' => 0,
            'kind' => null,
            'volumes' => [],
            'volume' => '',
            'source' => '',
            'columnsMenu' => 'media-panel-selection-columns',
        ]);

        self::assertStringContainsString('aria-controls="media-panel-selection-columns"', $html);
    }

    /**
     * A folder's Files list every file, each with its kind for the filter, its full path to copy
     * and the Files pane's own Columns menu, with a chip per kind and a subfolder control.
     */
    public function testAFoldersFilesListEveryFileWithItsKind(): void
    {
        $html = self::render('folder-files.php', [
            'files' => [
                new MediaFolderFile(1, '/tv/Show/Season 01/E01.mkv', 'E01.mkv', 'mkv', 2048, 1700000000, '2026-10-28 00:00:00'),
                new MediaFolderFile(2, '/tv/Show/Season 01/E01.en.srt', 'E01.en.srt', 'srt', 10, 1700000000, '2026-10-28 00:00:00'),
            ],
            'columns' => MediaFolderFilesTable::chosenColumns('type,subtitle_files'),
            'base' => '/tv/Show/Season 01',
            'groups' => [['key' => '.', 'label' => 'This Folder', 'count' => 1], ['key' => 'Season 01', 'label' => 'Season 01', 'count' => 2]],
            'group' => 'Season 01',
            'source' => '/partials/title/12/files?folder=%2Ftv%2FShow&view=files',
        ]);

        self::assertStringContainsString('data-comparison-source="/partials/title/12/files?folder=%2Ftv%2FShow&amp;view=files" data-file-filter="all"', $html);
        self::assertStringContainsString('data-volume="Season 01">Season 01 <span class="segmented-control__count">2</span></button>', $html);
        self::assertStringContainsString('<span class="segmented-control segmented-control--sm media-detail__volumes" role="group" aria-label="Folder">', $html);
        self::assertStringContainsString('class="segmented-control__item is-active" aria-pressed="true" data-action="media-panel.file-filter" data-filter="all">All <span class="segmented-control__count">2</span></button>', $html);
        self::assertStringContainsString('data-filter="subtitle">Subtitles <span class="segmented-control__count">1</span></button>', $html);
        self::assertStringContainsString('aria-controls="media-panel-files-columns"', $html);
        self::assertStringContainsString('<tr data-file-id="1" data-file-kind="video" data-action="media-panel.open-file">', $html);
        self::assertStringContainsString('<button type="button" class="media-detail__file-open" title="/tv/Show/Season 01/E01.mkv" data-title-value>', $html);
        self::assertStringContainsString('data-copy-text="/tv/Show/Season 01/E01.mkv" data-tooltip="Copy the full path"', $html);
        self::assertSame(1, preg_match('#<th class="data-table__name">Name</th>\s*<th class="media-detail__fit">Type</th>\s*<th class="media-detail__fit media-detail__capped">Subtitle Files</th>#', $html));
        self::assertStringContainsString('<td class="media-detail__fit media-detail__capped media-detail__cut" data-tooltip="en.srt"><span class="data-table__cut"><span class="data-table__cut-tail">en.srt</span></span></td>', $html);
    }

    /**
     * Every column of a folder's Files keeps its values on one line at the width they need, so
     * Folder and Modified never wrap. Subtitle Files does so up to a cap, and Full Path shares what
     * is left with the name. A value either can cut names itself whole in its tooltip, and a marked
     * one adds what most files hold.
     */
    public function testAFoldersFilesKeepShortColumnsOnOneLineAndCutTheLongOnes(): void
    {
        $name = 'Show - S01E01 - A Very Long Episode Name';
        $html = self::render('folder-files.php', [
            'files' => [
                new MediaFolderFile(1, '/tv/Show/Season 01/' . $name . '.mkv', $name . '.mkv', 'mkv', 2048, 1700000000, '2026-10-28 00:00:00'),
                new MediaFolderFile(2, '/tv/Show/Season 01/' . $name . '.en.sdh.srt', $name . '.en.sdh.srt', 'srt', 10, 1700000000, '2026-10-28 00:00:00'),
                new MediaFolderFile(3, '/tv/Show/Season 01/E02.mkv', 'E02.mkv', 'mkv', 2048, 1700000000, '2026-10-28 00:00:00'),
                new MediaFolderFile(4, '/tv/Show/Season 01/E02.en.sdh.srt', 'E02.en.sdh.srt', 'srt', 10, 1700000000, '2026-10-28 00:00:00'),
                new MediaFolderFile(5, '/tv/Show/Season 01/E03.mkv', 'E03.mkv', 'mkv', 2048, 1700000000, '2026-10-28 00:00:00'),
                new MediaFolderFile(6, '/tv/Show/Season 01/E04.mkv', 'E04.mkv', 'mkv', 2048, 1700000000, '2026-10-28 00:00:00'),
                new MediaFolderFile(7, '/tv/Show/Season 01/E04.en.srt', 'E04.en.srt', 'srt', 10, 1700000000, '2026-10-28 00:00:00'),
            ],
            'columns' => array_keys(MediaFolderFilesTable::COLUMNS),
            'base' => '/tv/Show',
            'groups' => [],
            'group' => '',
            'source' => '/files',
        ]);

        self::assertStringContainsString('<table class="data-table data-table--sm data-table--pan data-table--sticky data-table--hover data-table--select media-detail__files media-detail__files--shared">', $html);
        foreach (['Folder', 'Type', 'Extension', 'Size', 'Modified', 'Added', 'Format', 'Size in Bytes'] as $label) {
            self::assertMatchesRegularExpression('#<th class="(data-table__num )?media-detail__fit( data-table__empty)?">' . preg_quote($label, '#') . '</th>#', $html, $label . ' keeps one line.');
        }
        self::assertStringContainsString('<th class="media-detail__fit media-detail__capped">Subtitle Files</th>', $html);
        self::assertStringContainsString('<th class="media-detail__shared">Full Path</th>', $html);
        self::assertStringContainsString('<td class="media-detail__fit">Season 01/</td>', $html);
        self::assertStringContainsString('<td class="media-detail__shared media-detail__cut" data-tooltip="/tv/Show/Season 01/' . $name . '.mkv"><span class="data-table__cut">', $html);
        self::assertStringContainsString('<td class="media-detail__fit media-detail__capped media-detail__cut" data-tooltip="en.sdh.srt"><span class="data-table__cut">', $html);
        self::assertStringContainsString('<td class="media-detail__fit media-detail__capped media-detail__odd" data-tooltip="Most of these: en.sdh.srt"></td>', $html);
        self::assertStringContainsString('<button type="button" class="media-detail__file-open" title="/tv/Show/Season 01/' . $name . '.mkv" data-title-value><span class="data-table__cut">', $html);
        // A marked value that is cut shares one line with its dot, which the panel draws on a span of its own.
        self::assertMatchesRegularExpression('#<td class="media-detail__fit media-detail__capped media-detail__cut media-detail__odd" data-tooltip="en\.srt\s+Most of these: en\.sdh\.srt"><span class="media-detail__odd-cut"><span class="data-table__cut">#', $html);
    }

    /** Full Path takes its share of the row only while a row holds a value in it. */
    public function testAFoldersFilesShareTheRowOnlyWithAFullPathShown(): void
    {
        $render = static fn(array $columns): string => self::render('folder-files.php', [
            'files' => [new MediaFolderFile(1, '/tv/Show/E01.mkv', 'E01.mkv', 'mkv', 2048, 1700000000, '')],
            'columns' => $columns,
            'base' => '/tv/Show',
            'groups' => [],
            'group' => '',
            'source' => '/files',
        ]);

        self::assertStringContainsString('media-detail__files">', $render(['folder', 'size', 'subtitle_files']));
        self::assertStringContainsString('media-detail__files media-detail__files--shared">', $render(['size', 'path']));
    }

    /** A column no row has a value in is marked for a narrow view to leave out, and one row with a value keeps it. */
    public function testAColumnEmptyInEveryRowIsMarked(): void
    {
        $video = static fn(int $id, string $path): MediaFolderFile => new MediaFolderFile($id, $path, basename($path), 'mkv', 10, 0, '');
        $render = static fn(array $files): string => self::render('folder-files.php', [
            'files' => $files,
            'columns' => ['folder', 'type', 'subtitle_files'],
            'base' => '/tv/Show',
            'groups' => [],
            'group' => '',
            'source' => '/files',
        ]);

        $flat = $render([$video(1, '/tv/Show/E01.mkv'), $video(2, '/tv/Show/E02.mkv')]);
        $nested = $render([$video(1, '/tv/Show/E01.mkv'), $video(2, '/tv/Show/Extras/E02.mkv')]);

        self::assertStringContainsString('data-empty-columns="folder,subtitle_files"', $flat);
        self::assertStringContainsString('<th class="media-detail__fit data-table__empty">Folder</th>', $flat);
        self::assertSame(2, substr_count($flat, '<td class="media-detail__fit data-table__empty">'));
        self::assertSame(2, substr_count($flat, '<td class="media-detail__fit media-detail__capped data-table__empty">'));
        self::assertStringContainsString('data-empty-columns="subtitle_files"', $nested);
        self::assertStringContainsString('<th class="media-detail__fit">Folder</th>', $nested);
    }

    public function testNoFilesSayIt(): void
    {
        self::assertStringContainsString('No files to compare.', $this->comparison([], []));
    }

    /** Totals lead with how many files carry each track, and mark the ones fewer files carry. */
    public function testTotalsCountTheFilesCarryingEachTrack(): void
    {
        $english = new MediaComparisonTrack(MediaComparisonTrack::AUDIO, 'EN', 'EAC3 5.1', '', true, false);
        $commentary = new MediaComparisonTrack(MediaComparisonTrack::AUDIO, 'EN', 'AAC 2.0', 'Commentary', false, false);
        $totals = MediaTrackTotals::build([
            self::file(1, 1, '', [$english, $commentary]),
            self::file(2, 1, '', [$english]),
        ], new LanguageUtils());

        $html = self::render('totals.php', ['totals' => $totals]);

        self::assertStringContainsString('Totals across 2 files', $html);
        self::assertStringContainsString('<td>2 files</td>', $html);
        self::assertStringContainsString('<td class="media-detail__odd">1 file</td>', $html);
        self::assertStringContainsString('EN <bdi>English</bdi>', $html);
        self::assertStringContainsString('<td class="data-table__wrap"><bdi>Commentary</bdi></td>', $html);
        self::assertStringContainsString('<td class="data-table__wrap"><span class="data-table__none">None</span></td>', $html);
    }

    /**
     * A selection's totals give a release group a row with no language or track title to
     * miss, and say when they read only the first of the selected files.
     */
    public function testASelectionsTotalsNameTheReleaseGroupsAndTheCap(): void
    {
        $file = new MediaComparisonFile(1, '/f1.mkv', 'f1.mkv', 1, 0, 1, [], '', null, null, 'NTb', []);
        $totals = MediaTrackTotals::build([$file], new LanguageUtils(), withReleaseGroups: true);

        $html = self::render('totals.php', ['totals' => $totals, 'capNote' => 'The first 500 of 812 selected files, in table order.']);

        self::assertStringContainsString('<span class="media-detail__note">The first 500 of 812 selected files, in table order.</span>', $html);
        self::assertSame(1, preg_match('#<td>Release group</td>\s*<td></td>\s*<td>NTb</td>\s*<td class="data-table__wrap"></td>#u', $html));
        self::assertStringNotContainsString('data-table__none', $html);
    }

    /** The selection's Files pane codes each row with its season, and names a cap over the table. */
    public function testASelectionsComparisonCodesTheSeasonAndNamesTheCap(): void
    {
        $html = self::render('comparison.php', [
            'files' => [self::file(1, 2, 'HEVC 1080p'), self::file(2, 3, 'HEVC 1080p')],
            'columns' => MediaComparisonTable::chosenColumns('video'),
            'currentFileId' => 0,
            'kind' => MediaKind::Series,
            'volumes' => [],
            'volume' => '',
            'source' => '',
            'withVolume' => true,
            'capNote' => 'The first 500 of 812 selected files, in table order.',
        ]);

        self::assertStringContainsString('The first 500 of 812 selected files, in table order.', $html);
        self::assertStringContainsString('<td>S02E01</td>', $html);
        self::assertStringContainsString('<td>S03E02</td>', $html);
        self::assertStringNotContainsString('is-selected', $html);
        // The selection band holds the panel, so its rows open nothing.
        self::assertStringNotContainsString('media-panel.open-file', $html);
        self::assertStringNotContainsString('data-table--select', $html);
    }

    public function testTotalsWithoutMediaInfoSayIt(): void
    {
        $html = self::render('totals.php', ['totals' => MediaTrackTotals::build([self::file(1, 1, '')], new LanguageUtils())]);

        self::assertStringContainsString('Totals across 1 file', $html);
        self::assertStringContainsString('No file here has been read by MediaInfo yet.', $html);
    }

    /**
     * Your Tags carries Edit, a mapped tag is a chip that filters the table, and an unmapped one a
     * plain badge. No line repeats which tags the band shows, since the band shows them.
     */
    public function testTagGroupsShowChipsBadgesNotesAndEdit(): void
    {
        $favorite = EffectiveTitleTag::fromRow(['id' => 1, 'tag_key' => 'favorite', 'label' => 'Favorite', 'source_kind' => 'person', 'source_key' => '']);
        $uhd = EffectiveTitleTag::fromRow(['id' => 3, 'tag_key' => '4k', 'label' => '4K', 'source_kind' => 'connection', 'source_key' => '4', 'source_type' => 'plex']);
        $link = ['mapping_id' => 1, 'tag_id' => 3, 'direction' => 'inbound', 'enabled' => true, 'hidden' => false];
        $option = static fn(string $key, ?int $linked): array => ['remote_key' => $key, 'remote_name' => $key, 'label' => $key, 'color' => '', 'icon' => '',
            'current' => true, 'linked_tag' => $linked, 'links' => $linked === null ? [] : [$link], 'add_warnings' => [], 'remove_warnings' => [], 'hide' => []];
        $groups = TitleTagGroups::build([$favorite, $uhd], [[
            'connection_id' => 4, 'name' => 'Plex Main', 'type' => 'plex', 'tag_noun' => 'label', 'normalize_names' => false,
            'current_tags' => [$option('4K', 3), $option('Kids', null)], 'options' => [], 'hidden_tags' => [], 'refused_pushes' => [], 'waiting_sends' => [], 'settings_url' => '', 'note' => '', 'tag_links' => [], 'tag_titles' => [], 'save_sends' => 500,
        ]]);

        $html = self::render('tags.php', ['groups' => $groups, 'mediaTitleId' => 12]);

        self::assertStringContainsString('data-tag-group="manual"', $html);
        self::assertStringContainsString('data-action="media-panel.edit-tags" data-title-id="12"', $html);
        self::assertSame(1, substr_count($html, 'data-action="media-panel.edit-tags"'));
        self::assertStringContainsString('data-tag-group="connection:4"', $html);
        self::assertStringContainsString('Plex Main Labels', $html);
        self::assertStringContainsString('--state-dot-color: var(--plex, var(--accent))', $html);
        self::assertStringContainsString('>Kids<', $html);
        self::assertStringContainsString('Pulled from Plex Main. A change made there comes here, and nothing here is sent there. The plain ones are read from Plex Main and are not linked to a title tag, so nothing syncs them.', $html);
        self::assertStringNotContainsString('On the band', $html);
    }

    /**
     * @param list<MediaComparisonFile> $files
     * @param list<array{volume: int|null, label: string, count: int}> $volumes
     */
    private function comparison(array $files, array $volumes): string
    {
        return self::render('comparison.php', [
            'files' => $files,
            'columns' => MediaComparisonTable::chosenColumns('video,subtitles'),
            'currentFileId' => 2,
            'kind' => MediaKind::Series,
            'volumes' => $volumes,
            'volume' => '1',
            'source' => '/partials/title/12/files?file=2&kind=series',
        ]);
    }

    /** @param list<MediaComparisonTrack> $tracks */
    private static function file(int $id, ?int $volume, string $video, array $tracks = []): MediaComparisonFile
    {
        if ($video !== '') {
            $tracks[] = new MediaComparisonTrack(MediaComparisonTrack::VIDEO, '', $video, '', true, false);
        }

        return new MediaComparisonFile($id, '/f' . $id . '.mkv', 'f' . $id . '.mkv', 1, 0, $volume, [['number' => $id, 'name' => 'Episode ' . $id]], '', null, null, '', $tracks);
    }

    private static function song(int $id, string $edition, string $release): MediaComparisonFile
    {
        return new MediaComparisonFile($id, '/s' . $id . '.flac', 's' . $id . '.flac', 1, 0, 1, [['number' => $id, 'name' => 'Song ' . $id]], '', null, null, '', [], release: $release, releaseEdition: $edition);
    }

    /** @param array<string, mixed> $vars */
    private static function render(string $partial, array $vars): string
    {
        $render = static function (string $__file, array $__vars): string {
            extract($__vars);
            ob_start();
            try {
                include $__file;
            } finally {
                $html = (string) ob_get_clean();
            }

            return $html;
        };

        return $render(self::VIEWS . $partial, $vars);
    }
}
