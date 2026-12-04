<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata\Cache;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Exercises the remaining metadata cache through its versioned runtime table. */
final class MkvMergeMetadataCacheTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private MkvMergeMetadataCache $cache;
    private TaskRunFile $item;

    /** Each test owns a runtime cache and a file with stable size and modified time. */
    protected function setUp(): void
    {
        $path = $this->createTemporaryFile('mkv-cache', 'sample.mkv');
        file_put_contents($path, 'sample');
        touch($path, 1700000000);
        $this->item = new TaskRunFile($path);
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->cache = new MkvMergeMetadataCache($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    /** The connection closes before temporary files are removed. */
    protected function tearDown(): void
    {
        $this->db->setAuthorizer(null);
        $this->db->close();
    }

    /** Replacing a hit preserves its identity and stores the current metadata. */
    public function testHitAndReplacementKeepTheRowId(): void
    {
        $id = $this->cache->add($this->item, '{"tracks":[1]}')->getValue();
        $replacement = $this->cache->add($this->item, '{"tracks":[2]}');
        if ($replacement->isFailure()) {
            self::fail($replacement->getMessage());
        }
        $row = $this->cache->getCache($this->item)->getValue();
        self::assertSame([$id, $id, $this->item->getRealPath(), 1700000000, 6, '{"tracks":[2]}', true], [
            $replacement->getValue(), $row['id'], $row['path'], $row['modified'], $row['filesize'], $row['json'],
            $this->cache->exists($this->item)->getValue(),
        ]);
    }

    /** Changing either file signature component prevents stale metadata from being returned. */
    #[DataProvider('fileChanges')]
    public function testFileChangesInvalidateHits(string $contents, int $modified): void
    {
        $this->cache->add($this->item, '{"tracks":[1]}')->log(self::createStub(ResultHandler::class));
        $path = $this->item->getRealPath();
        file_put_contents($path, $contents);
        touch($path, $modified);
        clearstatcache(true, $path);
        $changed = new TaskRunFile($path);
        self::assertSame([[], ['value' => null], true], [
            $this->cache->getCache($changed)->getValue(),
            $this->cache->getJsonValue($changed, '$.tracks[0]')->getValue(),
            $this->cache->exists($changed)->getValue(),
        ]);
    }

    /** @return array<string, array{string, int}> */
    public static function fileChanges(): array
    {
        return ['size' => ['longer sample', 1700000000], 'time' => ['sample', 1700000010]];
    }

    /** Absent entries and absent JSON paths remain distinct from a stored language value. */
    public function testMissAndJsonExtraction(): void
    {
        $miss = $this->cache->getCache($this->item)->getValue();
        $absent = $this->cache->exists($this->item)->getValue();
        $this->cache->add($this->item, '{"tracks":[{"language":"en"}]}')->log(self::createStub(ResultHandler::class));
        self::assertSame([[], false, ['value' => 'en'], ['value' => null]], [
            $miss, $absent, $this->cache->getJsonValue($this->item, '$.tracks[0].language')->getValue(),
            $this->cache->getJsonValue($this->item, '$.missing')->getValue(),
        ]);
    }

    /** Malformed cached JSON produces a database failure during extraction. */
    public function testCorruptJsonReturnsADatabaseFailure(): void
    {
        $this->cache->add($this->item, 'broken json')->log(self::createStub(ResultHandler::class));
        self::assertTrue($this->cache->getJsonValue($this->item, '$.tracks')->isDatabaseFailure());
    }

    /** Deleting one path preserves metadata for other paths. */
    public function testDeletePreservesOtherEntries(): void
    {
        $this->cache->add($this->item, '{}')->log(self::createStub(ResultHandler::class));
        $this->db->exec("INSERT INTO runtime.cache_mkvmerge_entries (path, modified, filesize, payload_json) VALUES ('other', 1, 1, '{}')");
        $result = $this->cache->delete($this->item);
        self::assertSame([true, false, 1], [$result->isSuccess(), $this->cache->exists($this->item)->getValue(),
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_mkvmerge_entries')]);
    }

    /** Cleanup removes missing files only when their parent directory remains reachable. */
    public function testOptimizeKeepsPresentAndOfflineFiles(): void
    {
        $this->cache->add($this->item, '{}')->log(self::createStub(ResultHandler::class));
        $missing = dirname($this->item->getRealPath()) . '/missing.mkv';
        $offline = dirname($this->item->getRealPath()) . '/offline/missing.mkv';
        $stmt = $this->db->prepare('INSERT INTO runtime.cache_mkvmerge_entries (path, modified, filesize, payload_json) VALUES (:path, 1, 1, :json)');
        if ($stmt === false) {
            self::createStub(LoggerInterface::class)->error($this->db->lastErrorMsg());
            self::fail($this->db->lastErrorMsg());
        }
        foreach ([$missing => 'missing', $offline => 'offline'] as $path => $json) {
            $stmt->bindValue(':path', $path, SQLITE3_TEXT);
            $stmt->bindValue(':json', $json, SQLITE3_TEXT);
            $insert = $stmt->execute();
            if ($insert === false) {
                self::fail($this->db->lastErrorMsg());
            }
            $insert->finalize();
        }
        $result = $this->cache->optimize();
        self::assertSame([true, 2, 'offline'], [$result->isSuccess(),
            $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_mkvmerge_entries'),
            $this->db->querySingle("SELECT payload_json FROM runtime.cache_mkvmerge_entries WHERE payload_json != '{}'")]);
    }

    /** Invalid writes fail before they can change the cache. */
    #[DataProvider('invalidWrites')]
    public function testInvalidWrites(string $operation): void
    {
        $result = match ($operation) {
            'missing' => $this->cache->add(new TaskRunFile(dirname($this->item->getRealPath()) . '/gone.mkv'), '{}'),
            'empty' => $this->cache->add($this->item, ''),
            'field' => $this->cache->update($this->item, ['path' => 'elsewhere']),
            default => $this->cache->update($this->item, []),
        };
        self::assertSame($operation === 'missing' ? 'file' : 'argument', $result->isFileNotFoundFailure() ? 'file' : ($result->isInvalidArgumentFailure() ? 'argument' : 'unexpected'));
    }

    /** @return array<string, array{string}> */
    public static function invalidWrites(): array
    {
        return array_combine(['missing', 'empty', 'field', 'updates'], array_map(static fn(string $name): array => [$name], ['missing', 'empty', 'field', 'updates']));
    }

    /** An unavailable cache table produces database failures. */
    #[DataProvider('databaseOperations')]
    public function testMissingTableReturnsDatabaseFailures(string $operation): void
    {
        $this->db->exec('DROP TABLE runtime.cache_mkvmerge_entries');
        $result = match ($operation) {
            'add' => $this->cache->add($this->item, '{}'),
            'exists' => $this->cache->exists($this->item),
            'getCache' => $this->cache->getCache($this->item),
            'getJsonValue' => $this->cache->getJsonValue($this->item, '$.tracks'),
            'update' => $this->cache->update($this->item, ['json' => '{}']),
            'delete' => $this->cache->delete($this->item),
            default => $this->cache->optimize(),
        };
        self::assertTrue($result->isDatabaseFailure());
    }

    /** @return array<string, array{string}> */
    public static function databaseOperations(): array
    {
        $names = ['add', 'exists', 'getCache', 'getJsonValue', 'update', 'delete', 'optimize'];
        return array_combine($names, array_map(static fn(string $name): array => [$name], $names));
    }

    /** SQLite write rejections reach the caller as database failures. */
    #[DataProvider('writeOperations')]
    public function testRejectedWritesReturnDatabaseFailures(string $operation): void
    {
        $this->cache->add($this->item, '{}')->log(self::createStub(ResultHandler::class));
        $this->db->exec('CREATE TRIGGER runtime.reject_write BEFORE ' . ($operation === 'insert' ? 'INSERT' : strtoupper($operation)) . " ON cache_mkvmerge_entries BEGIN SELECT RAISE(ABORT, 'rejected'); END");
        $result = match ($operation) {
            'insert' => $this->cache->add(new TaskRunFile($this->createTemporaryFile('cache-insert', 'other.mkv')), '{}'),
            'update' => $this->cache->add($this->item, '{"new":true}'),
            default => $this->cache->delete($this->item),
        };
        self::assertTrue($result->isDatabaseFailure());
    }

    /** @return array<string, array{string}> */
    public static function writeOperations(): array
    {
        return ['insert' => ['insert'], 'update' => ['update'], 'delete' => ['delete']];
    }

    public function testCacheRegeneratesAfterRuntimeReset(): void
    {
        $directory = $this->createTemporaryDirectory('mkvmerge-runtime-cache');
        $path = $directory . '/movie.mkv';
        file_put_contents($path, 'movie');
        $item = new TaskRunFile($path);

        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $cache = new MkvMergeMetadataCache($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());

        self::assertTrue($cache->add($item, '{"tracks":[]}')->isSuccess());
        self::assertSame('{"tracks":[]}', $cache->getCache($item)->getValue()['json']);
        self::assertTrue($db->exec('DELETE FROM runtime.cache_mkvmerge_entries'));
        self::assertSame([], $cache->getCache($item)->getValue());
        self::assertTrue($cache->add($item, '{"tracks":[1]}')->isSuccess());
        self::assertSame('{"tracks":[1]}', $cache->getCache($item)->getValue()['json']);
    }

    public function testReplacingAStaleRowUpdatesItsSourceTimestamp(): void
    {
        $result = $this->cache->add($this->item, '{"tracks":[1]}');
        self::assertTrue($result->isSuccess());
        $id = $result->getValue();
        $path = $this->item->getRealPath();
        touch($path, 1700000010);
        clearstatcache(true, $path);
        $changed = new TaskRunFile($path);
        $replacement = $this->cache->add($changed, '{"tracks":[2]}');
        self::assertTrue($replacement->isSuccess());
        self::assertSame($id, $replacement->getValue());
        $hit = $this->cache->getCache($changed);
        self::assertTrue($hit->isSuccess());
        self::assertSame(1700000010, $hit->getValue()['modified']);
        self::assertSame('{"tracks":[2]}', $hit->getValue()['json']);
    }

    public function testInvalidFieldAfterAllowedFieldRejectsTheEntireUpdate(): void
    {
        self::assertTrue($this->cache->add($this->item, '{"original":true}')->isSuccess());
        $result = $this->cache->update($this->item, ['json' => '{"changed":true}', 'path' => 'elsewhere']);
        self::assertTrue($result->isInvalidArgumentFailure());
        $hit = $this->cache->getCache($this->item);
        self::assertTrue($hit->isSuccess());
        self::assertSame('{"original":true}', $hit->getValue()['json']);
    }

    public function testOptimizeContinuesPastPresentAndOfflineRowsToLaterMissingFiles(): void
    {
        $directory = $this->createTemporaryDirectory('metadata-optimize-order');
        $present = $directory . '/a-present.mkv';
        file_put_contents($present, 'sample');
        $offline = $directory . '/b-offline/missing.mkv';
        $missing = $directory . '/c-missing.mkv';
        $statement = $this->db->prepare('INSERT INTO runtime.cache_mkvmerge_entries (path, modified, filesize, payload_json) VALUES (:path, 1, 1, :json)');
        self::assertNotFalse($statement);
        foreach ([$present, $offline, $missing] as $path) {
            $statement->bindValue(':path', $path, SQLITE3_TEXT);
            $statement->bindValue(':json', '{}', SQLITE3_TEXT);
            $insert = $statement->execute();
            self::assertNotFalse($insert);
            $insert->finalize();
        }
        self::assertTrue($this->cache->optimize()->isSuccess());
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM runtime.cache_mkvmerge_entries WHERE path LIKE '%c-missing.mkv'"));
        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM runtime.cache_mkvmerge_entries'));
    }

    public function testUpdatingOnePathPreservesAnotherCacheRow(): void
    {
        $other = new TaskRunFile($this->createTemporaryFile('metadata-update-other', 'other.mkv'));
        self::assertTrue($this->cache->add($this->item, '{"original":true}')->isSuccess());
        self::assertTrue($this->cache->add($other, '{"other":true}')->isSuccess());
        self::assertTrue($this->cache->update($this->item, ['json' => '{"changed":true}'])->isSuccess());
        $hit = $this->cache->getCache($this->item);
        $otherHit = $this->cache->getCache($other);
        self::assertTrue($hit->isSuccess());
        self::assertTrue($otherHit->isSuccess());
        self::assertSame('{"changed":true}', $hit->getValue()['json']);
        self::assertSame('{"other":true}', $otherHit->getValue()['json']);
    }
}
