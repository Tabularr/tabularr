<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\AbsoluteEpisodeLinks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemKind;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A scan that finds a show named in absolute numbers before Sonarr has numbered its episodes gives each
 * video an item of its own. Once Sonarr's episodes carry the numbers, each such video joins its episodes.
 */
final class AbsoluteEpisodeLinksTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-28 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, '/tv/Ippo', 'series', 'n', 'n'), (2, '/tv/Other', 'series', 'n', 'n')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (10, 1, 0, 'n', 'n'), (11, 1, 1, 'n', 'n'), (20, 2, 1, 'n', 'n')");
        // Sonarr's episodes: S00E01 is absolute 76, S01E75 absolute 75, and the other show's S01E01 also 76.
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, created_at, updated_at) VALUES
            (101, 10, 1, 1, 76, 'n', 'n'), (102, 10, 1, 2, 77, 'n', 'n'), (175, 11, 1, 75, 75, 'n', 'n'), (201, 20, 2, 1, 76, 'n', 'n')");
    }

    public function testAVideoNamedInAbsoluteNumbersJoinsSonarrsEpisodes(): void
    {
        $boxer = $this->video(1, "Hajime no Ippo (2000) - 076 - The Boxer's Fist.mkv");
        $both = $this->video(1, 'Hajime no Ippo (2000) - 075-076 - Two.mkv');
        $road = $this->video(1, 'Hajime no Ippo (2000) - 077 - Champion Road.mkv');
        $unheld = $this->video(1, 'Hajime no Ippo (2000) - 129 - Not in Sonarr.mkv');
        $numbered = $this->video(1, 'Hajime no Ippo (2000) - S01E75 - 075.mkv');

        $linked = $this->links()->linkTitle(1, self::NOW);

        self::assertTrue($linked->isSuccess(), $linked->getMessage());
        self::assertSame([101, 175, 101, 102], $linked->getValue());
        self::assertSame([[$boxer, 101, 1], [$both, 175, 1], [$both, 101, 2], [$road, 102, 1]], array_map(
            static fn(array $row): array => [$row['media_item_id'], $row['media_entry_id'], $row['position']],
            $this->rows('SELECT media_item_id, media_entry_id, position FROM media_entry_items ORDER BY media_item_id, position'),
        ));
        self::assertSame(
            [$boxer => MediaItemKind::ENTRY, $both => MediaItemKind::ENTRY, $road => MediaItemKind::ENTRY, $unheld => MediaItemKind::DEDICATED, $numbered => MediaItemKind::DEDICATED],
            array_column($this->rows('SELECT id, kind FROM media_items ORDER BY id'), 'kind', 'id'),
            'A number no episode holds, and a name that holds its own episode, join nothing here.',
        );
        self::assertSame([], $this->links()->linkTitle(1, self::NOW)->getValue(), 'A second run finds nothing more to join.');
    }

    /**
     * Sonarr numbers the episodes of a long series past 999, so a name in four digits joins the episode Sonarr
     * gave that absolute number, while a year or a resolution in four digits that no episode holds joins nothing.
     */
    public function testAFourDigitNumberJoinsOnlyAnEpisodeSonarrGaveIt(): void
    {
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, absolute_number, created_at, updated_at) VALUES (1001, 11, 1, 76, 1001, 'n', 'n')");
        $long = $this->video(1, 'Hajime no Ippo (2000) - 1001 - The Return.mkv');
        $year = $this->video(1, 'Hajime no Ippo (2000) - 2019 - Title.mkv');
        $resolution = $this->video(1, 'Hajime no Ippo (2000) - 1080 - Title.mkv');

        self::assertSame([1001], $this->links()->linkTitle(1, self::NOW)->getValue());
        self::assertSame(
            [$long => MediaItemKind::ENTRY, $year => MediaItemKind::DEDICATED, $resolution => MediaItemKind::DEDICATED],
            array_column($this->rows('SELECT id, kind FROM media_items ORDER BY id'), 'kind', 'id'),
        );
    }

    public function testANumberTwoEpisodesHoldJoinsNeither(): void
    {
        $this->exec("UPDATE media_entries SET absolute_number = 76 WHERE id = 102");
        $video = $this->video(1, 'Hajime no Ippo (2000) - 076 - Either.mkv');

        self::assertSame([], $this->links()->linkTitle(1, self::NOW)->getValue());
        self::assertSame(MediaItemKind::DEDICATED, $this->rows("SELECT kind FROM media_items WHERE id = {$video}")[0]['kind']);
    }

    private function links(): AbsoluteEpisodeLinks
    {
        return new AbsoluteEpisodeLinks($this->main, $this->logger, $this->factory, new MediaIdentityRepository($this->main, $this->logger, $this->factory));
    }

    private function video(int $titleId, string $name): int
    {
        $this->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ({$titleId}, 'dedicated', 'n', 'n')");
        $item = (int) $this->db->lastInsertRowID();
        $path = str_replace("'", "''", '/tv/Ippo/' . $name);
        $file = str_replace("'", "''", $name);
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$item}, '{$path}', '{$file}', 'mkv', 5, 1, 'n')");
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES ({$item}, '{$path}.old', '{$file}', 'mkv', 5, 1, 'n', 'n')");

        return $item;
    }
}
