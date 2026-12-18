<?php

declare(strict_types=1);

namespace Tests\Integration\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\SeriesEpisodeLength;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The length of a series' single-episode files, read by its real SQL on the current schema: a
 * series with files of one episode each in season 1 and in season 2, a file named for two
 * episodes in season 1, and one deleted file.
 */
final class SeriesEpisodeLengthTest extends LibraryMutationDatabaseTest
{
    private int $twoEpisodeFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (11, 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00'), (12, 1, 2, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        // Season 1: four single-episode files of 700, 710, 720, and 2000 seconds, one more of 690
        // seconds that is deleted, and the two-episode file of 1400 seconds.
        foreach ([[1, 700.0], [2, 710.0], [3, 720.0], [4, 2000.0]] as [$number, $seconds]) {
            $this->file(11, [$number], $seconds);
        }
        $this->file(11, [5], 690.0, deleted: true);
        $this->twoEpisodeFile = $this->file(11, [6, 7], 1400.0);
        // Season 2: two single-episode files, too few for a median of the season alone.
        $this->file(12, [1], 1300.0);
        $this->file(12, [2], 1310.0);
    }

    public function testTheMedianOfTheSeasonsSingleEpisodeFilesIsTheLength(): void
    {
        $read = $this->lengths()->secondsFor($this->twoEpisodeFile, 1);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        // 700, 710, 720, and 2000: the deleted file and the two-episode file are left out.
        self::assertSame(720.0, $read->getValue());
    }

    public function testASeasonWithTooFewFilesUsesTheWholeSeries(): void
    {
        // All six live single-episode files: 700, 710, 720, 1300, 1310, 2000.
        self::assertSame(1300.0, $this->lengths()->secondsFor($this->twoEpisodeFile, 2)->getValue());
        self::assertSame(1300.0, $this->lengths()->secondsFor($this->twoEpisodeFile, null)->getValue());
    }

    public function testAFileTheLibraryDoesNotKnowGivesNoLength(): void
    {
        $read = $this->lengths()->secondsFor(999, 1);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertNull($read->getValue());
    }

    private function lengths(): SeriesEpisodeLength
    {
        return new SeriesEpisodeLength($this->main, $this->factory, $this->logger);
    }

    /** @param list<int> $episodes */
    private function file(int $volume, array $episodes, float $seconds, bool $deleted = false): int
    {
        $this->exec("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES (1, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $item = (int) $this->db->querySingle('SELECT last_insert_rowid()');
        foreach ($episodes as $position => $number) {
            $this->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ($volume, 1, $number, '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
            $entry = (int) $this->db->querySingle('SELECT last_insert_rowid()');
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ($entry, $item, 1, $position + 1, '2026-01-01 00:00:00')");
        }
        $deletedAt = $deleted ? "'2026-01-02 00:00:00'" : 'NULL';
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                     VALUES ($item, '/tv/Show/$volume-$item.mkv', '$volume-$item.mkv', 'mkv', 1000, 1700000000, '2026-01-01 00:00:00', $deletedAt)");
        $id = (int) $this->db->querySingle('SELECT last_insert_rowid()');
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, duration) VALUES ($id, 1700000000, 1000, 'Matroska', $seconds)");

        return $id;
    }
}
