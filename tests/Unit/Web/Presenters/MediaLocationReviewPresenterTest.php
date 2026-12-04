<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMovePreview;
use App\Library\Libraries\Location\MediaLocationSettingChange;
use App\Library\Libraries\Location\MediaLocationSettingChangeKind;
use App\Web\Presenters\MediaLocationReviewPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

final class MediaLocationReviewPresenterTest extends TestCase
{
    use AssertsResults;

    /** Files and Titles get tiles, every other store adds to Other Records, and a store with no rows is left out. */
    public function testTilesCountFilesAndTitlesAndSumTheRestIntoOtherRecords(): void
    {
        $review = MediaLocationReviewPresenter::present($this->preview([
            'media_files.file_path'                 => 716996,
            'media_titles.title_path'               => 0,
            'library_paths.path'                    => 22,
            'media_file_trash_entries.trashed_path' => 8460,
            'staged_outputs.source_path'            => 1,
        ]));

        self::assertSame([
            ['value' => '716,996', 'label' => 'Files'],
            ['value' => '8,483', 'label' => 'Other Records'],
        ], $review['tiles']);
        self::assertSame('Other records: 22 library paths, 8,460 trash entries, 1 staged file.', $review['others']);
    }

    public function testNoCountedRowsLeavesNoTilesAndNoOtherLine(): void
    {
        $review = MediaLocationReviewPresenter::present($this->preview([]));

        self::assertSame([], $review['tiles']);
        self::assertSame('', $review['others']);
    }

    /** Connections that gain one mapping share a row, a mapping one connection gains keeps its sentence, and the rest follow in order. */
    public function testConnectionsThatGainTheSameMappingShareOneRow(): void
    {
        $added = static fn(string $name, string $remote): MediaLocationSettingChange => new MediaLocationSettingChange(MediaLocationSettingChangeKind::MappingAdded, $name, $remote, to: 'Z:');
        $review = MediaLocationReviewPresenter::present($this->preview([], [
            new MediaLocationSettingChange(MediaLocationSettingChangeKind::SettingMoved, 'trash_dir', to: 'Z:/Trash'),
            $added('Sonarr Main', '/srv/library/media'),
            $added('Plex Main', '/srv/library/media'),
            $added('Radarr Main', '/data'),
            new MediaLocationSettingChange(MediaLocationSettingChangeKind::MountRemoved, 'Z:', to: 'Z:'),
            $added('Emby', '/srv/library/media'),
        ]));

        self::assertSame([
            ['text' => '3 connections gain a path mapping from /srv/library/media to Z:.', 'subjects' => ['Sonarr Main', 'Plex Main', 'Emby']],
            ['text' => 'Radarr Main gains a path mapping from /data to Z:.', 'subjects' => []],
            ['text' => 'The setting trash_dir moves to Z:/Trash.', 'subjects' => []],
            ['text' => 'The display mount Z: is removed, because stored paths already read Z:.', 'subjects' => []],
        ], $review['changes']);
    }

    /** A library path shows the folder it keeps under the new location, and one that is the location itself shows the new location. */
    public function testLibraryPathsAreNamedByTheFolderTheyKeep(): void
    {
        $review = MediaLocationReviewPresenter::present($this->preview([], [], ['/srv/library/media/Series/ANIME', '/srv/library/media']));

        self::assertSame([
            ['name' => 'Series/ANIME', 'title' => '/srv/library/media/Series/ANIME moves to Z:/Series/ANIME'],
            ['name' => 'Z:', 'title' => '/srv/library/media moves to Z:'],
        ], $review['libraryPaths']);
    }

    /**
     * @param array<string, int> $rowCounts
     * @param list<MediaLocationSettingChange> $changes
     * @param list<string> $libraryPaths
     */
    private function preview(array $rowCounts, array $changes = [], array $libraryPaths = []): MediaLocationMovePreview
    {
        $move = self::assertSucceeded(MediaLocationMove::fromInput('/srv/library/media', 'Z:'));

        return new MediaLocationMovePreview($move, $libraryPaths, $rowCounts, 0, 0, [], [], [], $changes, []);
    }
}
