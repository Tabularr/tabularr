<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Downloads;

use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleRequestName;
use App\MediaProcessing\Subtitles\Downloads\SubtitleRequestNames;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The name the toast of a failed request to the subtitle manager gives its subtitle: the
 * language, the end of the file name that the New Subtitles row shows after the video's name, and
 * the title with its season and episode, so two failures at once are told apart.
 */
final class SubtitleRequestNamesTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title_path, title, release_year, kind, created_at, updated_at) VALUES (1, '/tv/Show', 'Show', 2019, 'series', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, 2, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (1, 1, 1, 1, '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, 1, '/tv/Show/Show - S01E02.mkv', 'Show - S01E02.mkv', 'mkv', 1, 1, '2026-01-01 00:00:00'),
                   (2, 1, '/tv/Show/Show - S01E02.en.hi.srt', 'Show - S01E02.en.hi.srt', 'srt', 1, 1, '2026-01-01 00:00:00'),
                   (3, 1, '/tv/Show/Show - S01E02.en.srt', 'Show - S01E02.en.srt', 'srt', 1, 1, '2026-01-01 00:00:00'),
                   (4, 1, '/tv/Show/Other name.srt', 'Other name.srt', 'srt', 1, 1, '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_new_subtitles (id, media_item_id, media_file_id, subtitle_hash, source_kind, reason_kind, listed_at, language)
            VALUES (1, 1, 2, 'hash-a', 'bazarr', 'new', datetime('now'), 'en'),
                   (2, 1, 4, 'hash-b', 'bazarr', 'new', datetime('now'), NULL)");
    }

    /**
     * The end of the file name follows the video's name, not the name of another subtitle of the
     * same video that the file's name also starts with.
     */
    public function testAnEpisodesSubtitleIsNamedByItsLanguageItsFileNamesEndAndItsEpisode(): void
    {
        self::assertSame('the English subtitle file ending in .en.hi.srt of Show (2019), Season 1, Episode 2', $this->names()->nameOf(1));
    }

    /** A file that is not named after its video is named whole, and a subtitle with no language names none. */
    public function testAFileNotNamedAfterItsVideoIsNamedWhole(): void
    {
        self::assertSame('the subtitle file Other name.srt of Show (2019), Season 1, Episode 2', $this->names()->nameOf(2));
    }

    public function testARowThatIsGoneHasNoName(): void
    {
        self::assertSame('', $this->names()->nameOf(99));
    }

    public function testAMoviesSubtitleIsNamedByItsTitleAlone(): void
    {
        $listing = new NewSubtitleListing(
            id: 5,
            mediaFileId: 9,
            trackNumber: null,
            fileName: 'Copper Valley (2019).en.srt',
            filePath: '/movies/Copper Valley (2019)/Copper Valley (2019).en.srt',
            source: NewSubtitleSource::Bazarr,
            reason: NewSubtitleReason::New,
            listedAt: '2026-12-12 02:00:00',
            checkedAt: null,
            titleId: 2,
            title: 'Copper Valley',
            year: 2019,
            titleKind: 'movie',
            season: null,
            episode: null,
        );

        self::assertSame('the English subtitle file ending in .en.srt of Copper Valley (2019)', SubtitleRequestName::of($listing, 'English', '.en.srt'));
    }

    private function names(): SubtitleRequestNames
    {
        return new SubtitleRequestNames(
            new SubtitleCheckRepository($this->main, $this->logger, $this->factory),
            new SubtitleDownloadRepository($this->main, $this->logger, $this->factory),
            new LanguageUtils(),
            new ResultHandler($this->logger),
        );
    }
}
