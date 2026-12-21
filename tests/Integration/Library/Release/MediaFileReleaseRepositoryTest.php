<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Release;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Release\ReleaseFacts;
use App\Library\Release\ReleaseFactsCorrector;
use App\Library\Release\ReleaseFactsMerger;
use App\Library\Release\ReleaseFactsParser;
use App\Library\Release\ReleaseNameHistoryReader;
use PHPUnit\Framework\TestCase;

final class MediaFileReleaseRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private MediaFileReleaseRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('PRAGMA foreign_keys = ON');
        $this->db->exec(
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY,
                file_path TEXT NOT NULL,
                filename TEXT NOT NULL,
                deleted_at TEXT,
                deleted_reason TEXT
            )',
        );
        // The scoped purge names this index, as it does on the schema an install builds.
        $this->db->exec('CREATE INDEX idx_media_files_path_range ON media_files(file_path)');
        $this->db->exec('CREATE TABLE media_file_events (media_file_id INTEGER NOT NULL, new_media_file_id INTEGER)');
        foreach (CurrentSchema::mediaFileReleaseStatements() as $statement) {
            self::assertTrue($this->db->exec($statement));
        }

        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        $this->repository = new MediaFileReleaseRepository(
            $library,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
            new ReleaseFactsParser(),
            new ReleaseFactsMerger(),
            new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)),
            new ReleaseFactsCorrector(new ReleaseFactsParser()),
            new ReleaseNameHistoryReader($library, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItParsesAndStoresANewFile(): void
    {
        $this->insertFile(1, '/media/show/episode.mkv', 'Show.S01E01.1080p.DSNP.WEB-DL-LAZY.mkv');

        $result = $this->repository->parseAndStoreNew(
            1,
            'Show.S01E01.1080p.DSNP.WEB-DL-LAZY.mkv',
            '2026-09-19 10:00:00',
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $row = $this->releaseRow(1);
        self::assertSame('webdl', $row['source']);
        self::assertSame(1080, $row['resolution']);
        self::assertSame('WEBDL-1080p', $row['quality_name']);
        self::assertSame('dsnp', $row['streaming_service']);
        self::assertSame('LAZY', $row['release_group']);
        self::assertSame(ReleaseFactsParser::VERSION, $row['parser_version']);
    }

    public function testNotesAndOverrideResetsRoundTripThroughStorage(): void
    {
        $this->insertFile(1, '/media/one.mkv', 'one.mkv');
        $facts = ReleaseFacts::empty()->withChanged(['notes' => "Private\nnotes", 'release_group' => null, 'revision_real' => 3]);
        $facts = $facts->withoutOverrides(['release_group']);
        self::assertTrue($this->repository->saveEdited(
            [['media_file_id' => 1, 'facts' => $facts, 'parsed_from' => 'one.mkv']],
            '2026-10-03 10:00:00',
        )->isSuccess());
        $loaded = $this->repository->findByMediaFileIds([1])->getValue()[1]['facts'];
        self::assertSame("Private\nnotes", $loaded->notes);
        self::assertSame(3, $loaded->revisionReal);
        self::assertSame(['notes', 'revision_real'], $loaded->overrides);
    }

    public function testStreamingServicesCountLiveFilesMostUsedFirst(): void
    {
        $files = [
            1 => 'Show.S01E01.1080p.NF.WEB-DL-LAZY.mkv',
            2 => 'Show.S01E02.1080p.AMZN.WEB-DL-LAZY.mkv',
            3 => 'Show.S01E03.1080p.AMZN.WEB-DL-LAZY.mkv',
            4 => 'Show.S01E04.1080p.NF.WEB-DL-LAZY.mkv',
            5 => 'Show.S01E05.1080p.NF.WEB-DL-LAZY.mkv',
            6 => 'Show.S01E06.1080p.BluRay-LAZY.mkv',
        ];
        foreach ($files as $id => $filename) {
            $this->insertFile($id, '/media/show/' . $filename, $filename, $id === 4 || $id === 5 ? '2026-10-03 10:00:00' : null);
            self::assertTrue($this->repository->parseAndStoreNew($id, $filename, '2026-10-03 10:00:00')->isSuccess());
        }

        $services = $this->repository->streamingServices();

        self::assertTrue($services->isSuccess(), $services->getMessage());
        self::assertSame(['amzn', 'nf'], $services->getValue());
    }

    public function testSaveEditedStampsEditedAtAndClearsAField(): void
    {
        $this->insertFile(1, '/media/show/episode.mkv', 'Show.WEBDL-LAZY.mkv');
        self::assertTrue($this->repository->parseAndStoreNew(
            1,
            'Show.WEBDL-LAZY.mkv',
            '2026-09-19 10:00:00',
        )->isSuccess());

        $loaded = $this->repository->findByMediaFileIds([1]);
        self::assertTrue($loaded->isSuccess(), $loaded->getMessage());
        $row = $loaded->getValue()[1];
        $facts = $row['facts']->withChanged(['release_group' => null]);

        $saved = $this->repository->saveEdited([
            [
                'media_file_id' => 1,
                'facts' => $facts,
                'parsed_from' => $row['parsed_from'],
            ],
        ], '2026-09-19 11:00:00');

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $stored = $this->releaseRow(1);
        self::assertNull($stored['release_group']);
        self::assertSame('webdl', $stored['source']);
        self::assertSame('2026-09-19 11:00:00', $stored['edited_at']);
    }

    public function testSaveEditedInsertsARowWhenNoneExists(): void
    {
        $this->insertFile(1, '/media/show/episode.mkv', 'Show.mkv');

        $saved = $this->repository->saveEdited([
            [
                'media_file_id' => 1,
                'facts' => ReleaseFacts::empty()->withChanged(['release_group' => 'FOO']),
                'parsed_from' => 'Show.mkv',
            ],
        ], '2026-09-19 11:00:00');

        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        $stored = $this->releaseRow(1);
        self::assertSame('FOO', $stored['release_group']);
        self::assertSame('2026-09-19 11:00:00', $stored['edited_at']);
        self::assertSame('Show.mkv', $stored['parsed_from']);
    }

    public function testRenameCarriesEditsAndOnlyAppliesFactsChangedByTheName(): void
    {
        $oldName = 'Show.S01E01.1080p.WEB-DL-LAZY.mkv';
        $newName = 'Show.S01E01.DVD-LAZY.mkv';
        $this->insertFile(1, '/media/show/old.mkv', $oldName);
        $this->insertFile(2, '/media/show/new.mkv', $newName);
        self::assertTrue($this->repository->parseAndStoreNew(1, $oldName, '2026-09-19 10:00:00')->isSuccess());
        self::assertTrue($this->db->exec(
            "UPDATE media_file_releases
                SET release_group = 'MANUAL', edited_at = '2026-09-19 10:05:00'
              WHERE media_file_id = 1",
        ));

        $result = $this->repository->carryOverAndMerge(
            1,
            2,
            $oldName,
            $newName,
            '2026-09-19 10:10:00',
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $row = $this->releaseRow(2);
        self::assertSame('dvd', $row['source']);
        self::assertSame('DVD', $row['quality_name']);
        self::assertSame('MANUAL', $row['release_group']);
        self::assertSame('2026-09-19 10:05:00', $row['edited_at']);
        self::assertSame($newName, $row['parsed_from']);
    }

    public function testBackfillUsesAKeysetAndSkipsLiveEditsAndDeletedFiles(): void
    {
        $this->insertFile(1, '/media/one.mkv', 'One.1080p.WEB-DL-A.mkv');
        $this->insertFile(2, '/media/two.mkv', 'Two.720p.WEBRip-B.mkv');
        $this->insertFile(3, '/media/deleted.mkv', 'Deleted.1080p.WEB-DL-C.mkv', '2026-09-19 09:00:00');
        $this->insertFile(4, '/media/four.mkv', 'Four.2160p.Bluray-D.mkv');
        $this->insertFile(5, '/media/five.mkv', 'Five.1080p.WEB-DL-E.mkv');

        self::assertTrue($this->repository->parseAndStoreNew(1, 'One.1080p.WEB-DL-A.mkv', '2026-09-19 10:00:00')->isSuccess());
        $this->insertStaleRelease(4, null);
        $this->insertStaleRelease(5, '2026-09-19 10:05:00');

        $page = $this->repository->backfillPage(0, 10);
        self::assertTrue($page->isSuccess(), $page->getMessage());
        self::assertSame(
            [
                ['id' => 2, 'filename' => 'Two.720p.WEBRip-B.mkv'],
                ['id' => 4, 'filename' => 'Four.2160p.Bluray-D.mkv'],
            ],
            $page->getValue(),
        );
        self::assertSame(2, $this->repository->backfillCandidateCount()->getValue());
        self::assertSame(
            [['id' => 4, 'filename' => 'Four.2160p.Bluray-D.mkv']],
            $this->repository->backfillPage(2, 10)->getValue(),
        );
    }

    public function testTierOneDeletesWorkByIdAndScope(): void
    {
        $this->insertFile(1, '/media/show/one.mkv', 'One.WEB-DL-A.mkv', '2026-09-19 09:00:00');
        $this->insertFile(2, '/else/two.mkv', 'Two.WEB-DL-B.mkv', '2026-09-19 09:00:00');
        self::assertTrue($this->repository->parseAndStoreNew(1, 'One.WEB-DL-A.mkv', '2026-09-19 10:00:00')->isSuccess());
        self::assertTrue($this->repository->parseAndStoreNew(2, 'Two.WEB-DL-B.mkv', '2026-09-19 10:00:00')->isSuccess());

        $scopeResult = $this->repository->deleteByScope(['/media'], []);
        self::assertTrue($scopeResult->isSuccess(), $scopeResult->getMessage());
        self::assertSame(1, $scopeResult->getValue());
        self::assertNull($this->releaseRowOrNull(1));
        self::assertNotNull($this->releaseRowOrNull(2));

        $idResult = $this->repository->deleteByMediaFileIds([2]);
        self::assertTrue($idResult->isSuccess(), $idResult->getMessage());
        self::assertSame(1, $idResult->getValue());
        self::assertNull($this->releaseRowOrNull(2));
    }

    private function insertFile(
        int $id,
        string $path,
        string $filename,
        ?string $deletedAt = null,
    ): void {
        $stmt = $this->db->prepare(
            'INSERT INTO media_files (id, file_path, filename, deleted_at, deleted_reason)
             VALUES (:id, :file_path, :filename, :deleted_at, :deleted_reason)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $stmt->bindValue(':file_path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':filename', $filename, SQLITE3_TEXT);
        $stmt->bindValue(':deleted_at', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':deleted_reason', $deletedAt === null ? null : 'missing', $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }

    private function insertStaleRelease(int $mediaFileId, ?string $editedAt): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_file_releases (
                media_file_id, proper, repack, parsed_from, parser_version,
                edited_at, created_at, updated_at
             ) VALUES (
                :media_file_id, 0, 0, :parsed_from, 0,
                :edited_at, :created_at, :updated_at
             )',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $stmt->bindValue(':parsed_from', 'old.mkv', SQLITE3_TEXT);
        $stmt->bindValue(':edited_at', $editedAt, $editedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':created_at', '2026-09-19 09:00:00', SQLITE3_TEXT);
        $stmt->bindValue(':updated_at', '2026-09-19 09:00:00', SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }

    /** @return array<string, mixed> */
    private function releaseRow(int $mediaFileId): array
    {
        $row = $this->releaseRowOrNull($mediaFileId);
        self::assertNotNull($row);

        return $row;
    }

    /** @return array<string, mixed>|null */
    private function releaseRowOrNull(int $mediaFileId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM media_file_releases WHERE media_file_id = :media_file_id',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':media_file_id', $mediaFileId, SQLITE3_INTEGER);
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);

        return is_array($row) ? $row : null;
    }
}
