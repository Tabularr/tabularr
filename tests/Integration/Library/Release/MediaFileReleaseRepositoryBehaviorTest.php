<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Release;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Models\ResultSubtype;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Release\ReleaseFacts;
use App\Library\Release\ReleaseFactsCorrector;
use App\Library\Release\ReleaseFactsMerger;
use App\Library\Release\ReleaseFactsParser;
use App\Library\Release\ReleaseNameHistoryReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaFileReleaseRepositoryBehaviorTest extends TestCase
{
    use AssertsResults;
    use MediaServerSatelliteDatabase;

    private const string NOW = '2026-10-06 12:00:00';
    private MainDatabase $releaseDatabase;
    private MediaFileReleaseRepository $repository;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->releaseDatabase = $this->mainDatabase();
        $this->repository = new MediaFileReleaseRepository($this->releaseDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new ReleaseFactsParser(), new ReleaseFactsMerger(), new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), new ReleaseFactsCorrector(new ReleaseFactsParser()), new ReleaseNameHistoryReader($this->releaseDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()));
        $this->seedTitleChain(1, '/Media/Show', '/Media/Show/old.mkv');
        $this->seedTitleChain(2, '/Media/Show/New', '/Media/Show/New/current.mkv');
        $this->seedTitleChain(3, '/Media/Show/Restored', '/Media/Show/restored.mkv');
        $this->seedTitleChain(4, '/media/Show', '/media/Show/other.mkv');
        $this->seedTitleChain(5, '/Media/Showcase', '/Media/Showcase/sibling.mkv');
    }

    public function testMovedReleaseCarriesManualFactsAndScopedCleanupProtectsTheCurrentVersion(): void
    {
        $old = 'Show.1080p.WEB-DL-OLD.mkv';
        $new = 'Show.720p.BluRay-NEW.mkv';
        self::assertSucceeded($this->repository->saveEdited([['media_file_id' => 1, 'facts' => (new ReleaseFactsParser())->parse($old)->withChanged(['notes' => 'Keep this note']), 'parsed_from' => $old]], self::NOW));
        self::assertSucceeded($this->repository->carryOverAndMerge(1, 2, $old, $new, '2026-10-06 13:00:00'));
        foreach ([3, 4, 5] as $id) {
            self::assertSucceeded($this->repository->parseAndStoreNew($id, $old, self::NOW));
        }
        $this->db()->exec("UPDATE media_files SET media_item_id = 1 WHERE id = 2");
        $this->db()->exec("UPDATE media_files SET deleted_at = '2026-10-06 13:00:00', deleted_reason = CASE id WHEN 1 THEN 'moved' ELSE 'missing' END WHERE id IN (1, 4, 5)");
        $this->db()->exec("UPDATE media_files SET deleted_at = '2026-10-06 13:00:00', deleted_reason = 'restored_from_missing' WHERE id = 3");

        $loaded = self::assertSucceeded($this->repository->findByMediaFileIds([0, 1, 1, 2, 3, 4, 5, -1]));
        self::assertSame([1, 2, 3, 4, 5], array_keys($loaded));
        $facts = $loaded[2]['facts'];
        self::assertSame(['bluray', 720, 'NEW', 'Keep this note', $new], [$facts->source, $facts->resolution, $facts->releaseGroup, $facts->notes, $loaded[2]['parsed_from']]);
        self::assertSame(self::NOW, $this->scalar('SELECT edited_at FROM media_file_releases WHERE media_file_id = 2'));
        self::assertSame(0, self::assertSucceeded($this->repository->deleteByScope(['\\Media\\Show', '/Media/Show/New'], [])));
        self::assertSame([1, 2, 3, 4, 5], array_keys(self::assertSucceeded($this->repository->findByMediaFileIds([1, 2, 3, 4, 5]))), 'The edited row stays.');
        self::assertSame(1, self::assertSucceeded($this->repository->deleteByScope([], ['/media/Show/other.mkv'])));
        self::assertSame([1, 2, 3, 5], array_keys(self::assertSucceeded($this->repository->findByMediaFileIds([1, 2, 3, 4, 5]))));
    }

    public function testAReleaseWithoutAnOldStoredRowUsesTheOldName(): void
    {
        self::assertSame(1, self::assertSucceeded($this->repository->carryOverAndMerge(1, 2, 'Show.1080p.WEB-DL-OLD.mkv', 'Show.1080p.WEB-DL-NEW.mkv', self::NOW)));
        $loaded = self::assertSucceeded($this->repository->findByMediaFileIds([2]));
        self::assertSame(['webdl', 1080, 'NEW'], [$loaded[2]['facts']->source, $loaded[2]['facts']->resolution, $loaded[2]['facts']->releaseGroup]);
    }

    public function testEmptyRequestsPreserveTheExistingRelease(): void
    {
        self::assertSucceeded($this->repository->parseAndStoreNew(1, 'one.mkv', self::NOW));
        self::assertSame(0, self::assertSucceeded($this->repository->parseAndStoreBackfillPage([], self::NOW)));
        self::assertSame([], self::assertSucceeded($this->repository->findByMediaFileIds([0, -1])));
        self::assertSame(0, self::assertSucceeded($this->repository->saveEdited([], self::NOW)));
        self::assertSame(0, self::assertSucceeded($this->repository->deleteByMediaFileIds([])));
        self::assertSame(0, self::assertSucceeded($this->repository->deleteByScope([' '], [])));
        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM media_file_releases'));
    }

    #[DataProvider('batchOperations')]
    public function testAFailedSecondWriteRollsBackTheWholeBatch(string $operation): void
    {
        $this->db()->exec("CREATE TRIGGER refuse_second_release BEFORE INSERT ON media_file_releases WHEN NEW.media_file_id = 2 BEGIN SELECT RAISE(ABORT, 'second release refused'); END");
        $result = $this->batch($operation);
        self::assertSame([ResultStatus::Failure, ResultSubtype::DatabaseFailure, 0], [$result->getStatus(), $result->getSubtype(), $this->rowCount('SELECT COUNT(*) FROM media_file_releases')]);
    }

    #[DataProvider('batchOperations')]
    public function testAFailedTransactionStartReturnsADatabaseFailure(string $operation): void
    {
        $db = $this->releaseDatabase->getDb();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $result = $this->batch($operation);
            self::assertSame([ResultStatus::Failure, ResultSubtype::DatabaseFailure, 0], [$result->getStatus(), $result->getSubtype(), $this->rowCount('SELECT COUNT(*) FROM media_file_releases')]);
        } finally {
            $db->exec('ROLLBACK');
        }
    }

    #[DataProvider('batchOperations')]
    public function testSuccessfulBatchesReportTheStoredCount(string $operation): void
    {
        self::assertSame(2, self::assertSucceeded($this->batch($operation)));
        self::assertSame('manual', $this->scalar('SELECT parsed_from FROM media_file_releases WHERE media_file_id = 1'));
    }

    /** @return Result<int> */
    private function batch(string $operation): Result
    {
        if ($operation === 'backfill') {
            return $this->repository->parseAndStoreBackfillPage([['id' => 1, 'filename' => 'manual'], ['id' => 2, 'filename' => 'second.mkv']], self::NOW);
        }
        return $this->repository->saveEdited([
            ['media_file_id' => 1, 'facts' => ReleaseFacts::empty(), 'parsed_from' => ''],
            ['media_file_id' => 2, 'facts' => ReleaseFacts::empty(), 'parsed_from' => 'second.mkv'],
        ], self::NOW);
    }

    /** @return iterable<string, array{string}> */
    public static function batchOperations(): iterable
    {
        yield 'backfill' => ['backfill'];
        yield 'edited' => ['edited'];
    }

    /** @return iterable<string, array{string}> */
    public static function failedReads(): iterable
    {
        foreach (['carry', 'page', 'count', 'services', 'find', 'store', 'deleteIds', 'deleteScope'] as $operation) {
            yield $operation => [$operation];
        }
    }

    #[DataProvider('failedReads')]
    public function testMissingReleaseTableReturnsADatabaseFailure(string $operation): void
    {
        $this->releaseDatabase->getDb()->exec('ALTER TABLE media_file_releases RENAME TO unavailable_releases');
        $result = match ($operation) {
            'carry' => $this->repository->carryOverAndMerge(1, 2, 'old.mkv', 'new.mkv', self::NOW),
            'page' => $this->repository->backfillPage(0, 10),
            'count' => $this->repository->backfillCandidateCount(),
            'services' => $this->repository->streamingServices(),
            'find' => $this->repository->findByMediaFileIds([1]),
            'store' => $this->repository->parseAndStoreNew(1, 'one.mkv', self::NOW),
            'deleteIds' => $this->repository->deleteByMediaFileIds([1]),
            default => $this->repository->deleteByScope(['/Media'], []),
        };
        self::assertSame([ResultStatus::Failure, ResultSubtype::DatabaseFailure], [$result->getStatus(), $result->getSubtype()]);
    }

    #[DataProvider('deleteOperations')]
    public function testARejectedDeleteKeepsTheReleaseAndReturnsADatabaseFailure(bool $scoped): void
    {
        self::assertSucceeded($this->repository->parseAndStoreNew(1, 'one.mkv', self::NOW));
        $this->db()->exec("UPDATE media_files SET deleted_at = '2026-10-06 13:00:00', deleted_reason = 'missing' WHERE id = 1");
        $this->db()->exec("CREATE TRIGGER refuse_release_delete BEFORE DELETE ON media_file_releases BEGIN SELECT RAISE(ABORT, 'release delete refused'); END");
        $result = $scoped ? $this->repository->deleteByScope(['/Media'], []) : $this->repository->deleteByMediaFileIds([1]);
        self::assertSame([ResultStatus::Failure, ResultSubtype::DatabaseFailure, 1], [$result->getStatus(), $result->getSubtype(), $this->rowCount('SELECT COUNT(*) FROM media_file_releases')]);
    }

    /** @return iterable<string, array{bool}> */
    public static function deleteOperations(): iterable
    {
        yield 'ids' => [false];
        yield 'scope' => [true];
    }
}
