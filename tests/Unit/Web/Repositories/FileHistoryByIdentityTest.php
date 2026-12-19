<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FileHistoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Web/Repositories/FileHistoryIdentities.php
 *
 * The History of a file lists the file's own line of versions, then the other files of each
 * episode, film, or extra it holds now or held before, as MEDIA_IDENTITY.md "History by identity"
 * says. Each test is a case History by identity changes, and each failed before it did.
 */
final class FileHistoryByIdentityTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private const string THEN = '2026-12-01 10:00:00';

    private const string LATER = '2026-12-05 10:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('history-by-identity');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        self::assertSucceeded((new RuntimeDatabase($logger, $dir))->ensureAttached($this->db));
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (1, 'Show', '/tv/Show', 'series', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Film', '/movies/Film (2001)', 'movie', '" . self::THEN . "', '" . self::THEN . "')");
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (1, 1, 1, '" . self::THEN . "', '" . self::THEN . "')");
        foreach (range(1, 7) as $episode) {
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$episode}, 1, 1, {$episode}, '" . self::THEN . "', '" . self::THEN . "')");
        }
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** 750 S0: a file of three episodes and a single file of its second episode each list the other. */
    public function testAFileOfSeveralEpisodesAndASingleFileOfOneOfThemListEachOther(): void
    {
        $this->item(10, 1, 'media', [4, 5, 6]);
        $this->item(11, 1, 'media', [5]);
        $this->sideFileItem(15, 1, 10, [4, 5, 6]);
        $this->file(100, 10, '/tv/Show/Show - S01E04-E05-E06.mkv');
        $this->file(101, 15, '/tv/Show/Show - S01E04-E05-E06.en.srt');
        $this->file(102, 11, '/tv/Show/Show - S01E05.mkv');

        self::assertSame(['own' => [100], 'entry:4' => [101], 'entry:5' => [102]], $this->lines(100), 'The subtitle has a line of its own, listed with the episodes it holds.');
        self::assertSame(['own' => [102], 'entry:5' => [100, 101]], $this->lines(102));
        self::assertSame([['entry:5', 'episode', 1, 5, false]], $this->identities(102));
    }

    /** 750 S2 and S8: the file a split cut and each of its parts list each other. */
    public function testASplitFileAndItsPartsListEachOther(): void
    {
        $this->item(10, 1, 'media', [1, 2, 3]);
        $this->item(11, 1, 'media', [1]);
        $this->item(12, 1, 'media', [2]);
        $this->item(13, 1, 'media', [3]);
        $this->file(100, 10, '/tv/Show/Show - S01E01-E03.mkv', self::THEN, self::LATER, 'trashed');
        $this->file(101, 11, '/tv/Show/Show - S01E01.mkv', self::LATER);
        $this->file(102, 12, '/tv/Show/Show - S01E02.mkv', self::LATER);
        $this->file(103, 13, '/tv/Show/Show - S01E03.mkv', self::LATER);

        self::assertSame(['own' => [100], 'entry:1' => [101], 'entry:2' => [102], 'entry:3' => [103]], $this->lines(100));
        self::assertSame(['own' => [102], 'entry:2' => [100]], $this->lines(102));
    }

    /** 750 S3: a joined episode lists the second part, which ended joined on the item of part 2. */
    public function testAJoinedEpisodeListsTheSecondPart(): void
    {
        $this->item(10, 1, 'media', [1]);
        $this->item(11, 1, 'media', [1], 2);
        $this->file(100, 10, '/tv/Show/Show - S01E01 pt1.mkv', self::THEN, self::LATER, 'processed');
        $this->file(101, 11, '/tv/Show/Show - S01E01 pt2.mkv', self::THEN, self::LATER, 'joined');
        $this->file(102, 10, '/tv/Show/Show - S01E01.mkv', self::LATER);
        $this->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at) VALUES (100, 102, 'processed', '" . self::LATER . "')");

        self::assertSame(['own' => [100, 102], 'entry:1' => [101]], $this->lines(102));
    }

    /** 750 S3 and S9: a joined film lists the second part, which is the same film. */
    public function testAJoinedFilmListsTheSecondPart(): void
    {
        $this->item(20, 2, 'media', []);
        $this->item(21, 2, 'media', [], 2);
        $this->file(200, 20, '/movies/Film (2001)/Film (2001) - cd1.mkv', self::THEN, self::LATER, 'processed');
        $this->file(201, 21, '/movies/Film (2001)/Film (2001) - cd2.mkv', self::THEN, self::LATER, 'joined');
        $this->file(202, 20, '/movies/Film (2001)/Film (2001).mkv', self::LATER);
        $this->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, kind, created_at) VALUES (200, 202, 'processed', '" . self::LATER . "')");

        self::assertSame(['own' => [200, 202], 'film:2' => [201]], $this->lines(202));
        self::assertSame([['film:2', 'film', null, null, false]], $this->identities(202));
    }

    /** 750 S4: a file a scan found renamed to another episode lists its earlier version as its own. */
    public function testAFileAScanFoundRenamedToAnotherEpisodeListsItsEarlierVersion(): void
    {
        $this->item(10, 1, 'media', [2]);
        $this->item(11, 1, 'media', [3]);
        $this->file(100, 10, '/tv/Show/Show - S01E02 - Two.mkv', self::THEN, self::LATER, 'renamed', 'cc', 800);
        $this->file(101, 11, '/tv/Show/Show - S01E03 - Two.mkv', self::LATER, null, null, 'cc', 800);

        self::assertSame(['own' => [100, 101]], $this->lines(101));
        self::assertSame(['own' => [100, 101]], $this->lines(100));
    }

    /** 750 S5 and S5b: a file of two episodes replaced by single files, which a file of both replaced again. */
    public function testSingleFilesAndTheFilesOfTwoEpisodesTheyReplacedListEachOther(): void
    {
        $this->item(10, 1, 'media', [3, 4]);
        $this->item(11, 1, 'media', [3]);
        $this->item(12, 1, 'media', [4]);
        $this->file(100, 10, '/tv/Show/Show - S01E03-E04.mkv', self::THEN, '2026-12-02 10:00:00', 'missing');
        $this->file(101, 11, '/tv/Show/Show - S01E03.mkv', '2026-12-02 10:00:00', self::LATER, 'missing');
        $this->file(102, 12, '/tv/Show/Show - S01E04.mkv', '2026-12-02 10:00:00', self::LATER, 'missing');
        $this->file(103, 10, '/tv/Show/Show - S01E03-E04 REPACK.mkv', self::LATER);

        self::assertSame(['own' => [101], 'entry:3' => [100, 103]], $this->lines(101));
        self::assertSame(['own' => [100, 103], 'entry:3' => [101], 'entry:4' => [102]], $this->lines(103));
    }

    /**
     * The same subtitle beside two episodes, renamed with both in the same second, gives each old
     * row two new ones of the same bytes. Each old row continues on the one of its own episode, so
     * neither episode's History lists the other's files by their checksum alone.
     */
    public function testTwoSubtitlesOfTheSameBytesRenamedInOneSecondEachContinueOnTheirOwnEpisode(): void
    {
        $this->item(10, 1, 'media', [1]);
        $this->item(11, 1, 'media', [2]);
        $this->item(12, 1, 'media', [1]);
        $this->item(13, 1, 'media', [2]);
        $this->sideFileItem(20, 1, 10, [1]);
        $this->sideFileItem(21, 1, 11, [2]);
        $this->sideFileItem(22, 1, 12, [1]);
        $this->sideFileItem(23, 1, 13, [2]);
        $this->file(100, 10, '/tv/Show/Show - S01E01 x264.mkv', self::THEN, self::LATER, 'missing', 'a1', 900);
        $this->file(101, 11, '/tv/Show/Show - S01E02 x264.mkv', self::THEN, self::LATER, 'missing', 'a2', 901);
        $this->file(200, 20, '/tv/Show/Show - S01E01 x264.en.srt', self::THEN, self::LATER, 'renamed', '5b', 50);
        $this->file(201, 21, '/tv/Show/Show - S01E02 x264.en.srt', self::THEN, self::LATER, 'renamed', '5b', 50);
        $this->file(120, 12, '/tv/Show/Show - S01E01 x265.mkv', self::LATER, null, null, 'b1', 500);
        $this->file(130, 13, '/tv/Show/Show - S01E02 x265.mkv', self::LATER, null, null, 'b2', 501);
        $this->file(220, 22, '/tv/Show/Show - S01E01 x265.en.srt', self::LATER, null, null, '5b', 50);
        $this->file(230, 23, '/tv/Show/Show - S01E02 x265.en.srt', self::LATER, null, null, '5b', 50);

        self::assertSame(['own' => [200, 220], 'entry:1' => [100, 120]], $this->lines(200));
        self::assertSame(['own' => [201, 230], 'entry:2' => [101, 130]], $this->lines(230));
    }

    /** The link history: a line that held episode 6 before lists that episode's other files, after the episodes it holds now. */
    public function testALineListsTheOtherFilesOfAnEpisodeItHeldBefore(): void
    {
        $this->item(10, 1, 'media', [7]);
        $this->item(11, 1, 'media', [6]);
        $this->file(100, 10, '/tv/Show/Show - S01E07.mkv');
        $this->file(101, 11, '/tv/Show/Show - S01E06.mkv');
        $this->exec("INSERT INTO media_entry_item_spans (media_entry_id, media_item_id, position, started_at, ended_at) VALUES (6, 10, 1, '" . self::THEN . "', '" . self::LATER . "')");

        self::assertSame(['own' => [100], 'entry:6' => [101]], $this->lines(100));
        self::assertSame([['entry:6', 'episode', 1, 6, true]], $this->identities(100));
        self::assertSame(['own' => [101], 'entry:6' => [100]], $this->lines(101));
    }

    /**
     * The file IDs of each line of a file's History in ID order, the file's own line first.
     *
     * @return array<string, list<int>>
     */
    private function lines(int $fileId): array
    {
        $payload = $this->history($fileId);
        $lines = [];
        foreach ($payload['files'] as $file) {
            $lines[$file['line']][] = $file['id'];
        }
        foreach ($lines as $line => $ids) {
            sort($ids);
            $lines[$line] = $ids;
        }
        uksort($lines, static fn(string $a, string $b): int => [$a !== 'own', $a] <=> [$b !== 'own', $b]);

        return $lines;
    }

    /** @return list<array{string, string, int|null, int|null, bool}> */
    private function identities(int $fileId): array
    {
        return array_map(
            static fn(array $identity): array => [$identity['key'], $identity['kind'], $identity['volume'], $identity['number'], $identity['held_before']],
            $this->history($fileId)['identities'],
        );
    }

    /** @return array{files: list<array{id: int, line: string}>, identities: list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}>} */
    private function history(int $fileId): array
    {
        $repository = new FileHistoryRepository(new SystemMonotonicClock(), $this->main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new FileHistoryIdentities($this->main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()));
        $result = $repository->fetchFileHistoryByMediaFileId($fileId);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var array{files: list<array{id: int, line: string}>, identities: list<array{key: string, kind: string, volume: int|null, number: int|null, held_before: bool, file_ids: list<int>}>} $payload */
        $payload = $result->getValue();

        return $payload;
    }

    /** @param list<int> $entries */
    private function item(int $id, int $title, string $kind, array $entries, int $part = 1): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES ({$id}, {$title}, {$part}, '{$kind}', '" . self::THEN . "', '" . self::THEN . "')");
        foreach ($entries as $index => $entry) {
            $this->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (' . $entry . ", {$id}, {$title}, " . ($index + 1) . ", '" . self::THEN . "')");
        }
    }

    /**
     * A side file's line, which names the line of its video and holds the video's episodes.
     *
     * @param list<int> $entries
     */
    private function sideFileItem(int $id, int $title, int $video, array $entries): void
    {
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, video_item_id, created_at, updated_at) VALUES ({$id}, {$title}, 'companion', {$video}, '" . self::THEN . "', '" . self::THEN . "')");
        foreach ($entries as $index => $entry) {
            $this->exec('INSERT OR IGNORE INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES (' . $entry . ", {$id}, {$title}, " . ($index + 1) . ", '" . self::THEN . "')");
        }
    }

    private function file(int $id, int $item, string $path, string $created = self::THEN, ?string $deleted = null, ?string $reason = null, ?string $hash = null, int $size = 0): void
    {
        $name = basename($path);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, edge_hash, created_at, deleted_at, deleted_reason)
            VALUES ({$id}, {$item}, '{$path}', '{$name}', '{$extension}', " . ($size > 0 ? $size : $id) . ', 1, ' . ($hash === null ? 'NULL' : "X'{$hash}'") . ", '{$created}', "
            . ($deleted === null ? 'NULL' : "'{$deleted}'") . ', ' . ($reason === null ? 'NULL' : "'{$reason}'") . ')');
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $sql . ' ' . $this->db->lastErrorMsg());
    }
}
