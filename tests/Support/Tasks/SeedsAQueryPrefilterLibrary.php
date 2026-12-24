<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\SearchQueryValidator;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\ProcessOutcome;
use PHPUnit\Framework\Assert;
use SQLite3;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A library database from the production {@see SchemaMigrator} for testing a query-mode
 * task's search query against its own per-file check.
 *
 * Each seeded file's MediaInfo is written and read back through {@see MediaInfoRepository},
 * so the query and the check see the same stored rows. {@see assertQueryKeepsEveryActedOnFile()}
 * states the property every prefilter owes its check: a file the check would act on is never
 * left out.
 */
trait SeedsAQueryPrefilterLibrary
{
    use CreatesTemporaryDirectories;

    private MainDatabase $prefilterDatabase;
    private SqliteConnection $prefilterDb;
    private MediaInfoRepository $prefilterMediaInfo;
    private string $prefilterRoot = '';
    /** @var array<string, string> the folder the stored paths of each kind of seeded library are under, which holds no file */
    private static array $prefilterLibraries = [];
    private string $prefilterKind = '';
    private string $prefilterNow = '2026-11-21 10:00:00';

    /**
     * Builds the migrated database. Call it from setUp().
     *
     * @param string $kind the library that `$seed` writes, which names its kept files
     * @param (callable(): void)|null $seed writes the library every test of a class reads, for the first test of a process alone
     */
    private function createPrefilterLibrary(string $kind = '', ?callable $seed = null): void
    {
        $this->prefilterRoot = $this->createTemporaryDirectory('query-prefilter');
        $this->prefilterKind = $kind;
        $files = 'prefilter ' . $kind;
        MigratedDatabaseFiles::putInto($this->prefilterRoot, $files);
        if ($kind !== '') {
            self::$prefilterLibraries[$kind] ??= $this->prefilterRoot;
        }
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->prefilterRoot);
        $logger = self::createStub(LoggerInterface::class);
        $this->prefilterDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $logger);
        $this->prefilterDb = $this->prefilterDatabase->getDb();

        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->prefilterDb);
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $main, $logger, $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();

        $this->prefilterMediaInfo = new MediaInfoRepository(
            $this->prefilterDatabase,
            $logger,
            new ResultHandler($logger),
            new SqliteRunnerFactory(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
        if ($seed !== null && !MigratedDatabaseFiles::holds($files)) {
            $seed();
        }
        MigratedDatabaseFiles::keep($this->prefilterRoot, $this->prefilterDb, $files);
    }

    /** Closes the database so the temporary directory can go. Call it from tearDown(). */
    private function closePrefilterLibrary(): void
    {
        $this->prefilterDatabase->close();
    }

    /**
     * A live file at `$name` under the library root with the MediaInfo `$record` builds for
     * its id, or none when `$record` is null. Returns the media file id.
     *
     * @param (\Closure(int): ?MediaInfoRecord)|null $record
     */
    private function seedPrefilterFile(string $name, ?\Closure $record, int $size = 100000, ?string $deletedAt = null): int
    {
        $path = $this->prefilterPath($name);
        $titlePath = dirname($path);
        $statement = $this->prefilterDb->prepare('INSERT OR IGNORE INTO media_titles (title, title_path, created_at, updated_at) VALUES (:title, :path, :now, :now)');
        Assert::assertNotFalse($statement);
        $statement->bindValue(':title', basename($titlePath));
        $statement->bindValue(':path', $titlePath);
        $statement->bindValue(':now', $this->prefilterNow);
        $statement->execute();
        $titleId = RowCast::int($this->prefilterDb->querySingle("SELECT id FROM media_titles WHERE title_path = '" . SQLite3::escapeString($titlePath) . "'"));
        $this->prefilterDb->exec("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES ({$titleId}, '{$this->prefilterNow}', '{$this->prefilterNow}')");
        $itemId = $this->prefilterDb->lastInsertRowID();

        $statement = $this->prefilterDb->prepare(
            'INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, deleted_at, created_at)
             VALUES (:item, NULL, :path, :name, :ext, :size, 1748000000, :deleted, :now)',
        );
        Assert::assertNotFalse($statement);
        $statement->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $statement->bindValue(':path', $path);
        $statement->bindValue(':name', basename($path));
        $statement->bindValue(':ext', pathinfo($path, PATHINFO_EXTENSION));
        $statement->bindValue(':size', $size, SQLITE3_INTEGER);
        $statement->bindValue(':deleted', $deletedAt);
        $statement->bindValue(':now', $this->prefilterNow);
        $statement->execute();
        $fileId = $this->prefilterDb->lastInsertRowID();

        $built = $record === null ? null : $record($fileId);
        if ($built !== null) {
            $written = $this->prefilterMediaInfo->replaceRecord($built);
            Assert::assertTrue($written->isSuccess(), $written->getMessage());
        }

        return $fileId;
    }

    private function prefilterPath(string $name): string
    {
        return str_replace('\\', '/', self::$prefilterLibraries[$this->prefilterKind] ?? $this->prefilterRoot) . '/library/' . $name;
    }

    private function prefilterFilePath(int $fileId): string
    {
        return RowCast::string($this->prefilterDb->querySingle("SELECT file_path FROM media_files WHERE id = {$fileId}"));
    }

    /** The stored record of a seeded file, as the task's MediaInfo read returns it. */
    private function storedPrefilterRecord(int $fileId): ?MediaInfoRecord
    {
        $read = $this->prefilterMediaInfo->findRecordByMediaFileId($fileId);
        Assert::assertTrue($read->isSuccess(), $read->getMessage());

        return $read->getValue();
    }

    /**
     * A MediaInfoService double answering each seeded path with its stored record, through
     * every read the tasks use. A path with no stored general track fails, as the real read does.
     */
    private function prefilterMediaInfoService(): MediaInfoService
    {
        $answer = function (TaskRunFile $file): Result {
            $id = $this->prefilterDb->querySingle("SELECT id FROM media_files WHERE file_path = '" . SQLite3::escapeString($file->getRealPath()) . "'");
            $record = $id === null ? null : $this->storedPrefilterRecord(RowCast::int($id));

            return $record?->general === null
                ? Result::invalidMetadataFailure('No MediaInfo record found for: ' . $file->getRealPath())
                : Result::successWithObject($record);
        };
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfo')->willReturnCallback($answer);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback($answer);

        return $service;
    }

    /**
     * The paths `$query` selects from the seeded database.
     *
     * @return list<string>
     */
    private function prefilterSelection(?BuiltQuery $query): array
    {
        Assert::assertNotNull($query);
        $accepted = SearchQueryValidator::validate($query->sql);
        Assert::assertTrue($accepted->isSuccess(), 'The search query validator refuses the query: ' . $accepted->getMessage());
        $statement = $this->prefilterDb->prepare($query->sql);
        Assert::assertNotFalse($statement, $this->prefilterDb->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        Assert::assertNotFalse($result, $this->prefilterDb->lastErrorMsg());
        $paths = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $paths[] = RowCast::string($row['file_path']);
        }

        return $paths;
    }

    /**
     * Whether `$result` leaves the file untouched for a reason `$decidable` names. Those are
     * the outcomes a prefilter may decide in the check's place: the nothing-to-do reason, and
     * a refusal the check makes before it reads a track.
     *
     * @param Result<mixed> $result
     * @param list<string> $decidable
     */
    private static function isDecidableByTheQuery(Result $result, array $decidable): bool
    {
        if ($result->isFailure()) {
            return false;
        }
        $outcome = $result->getValue();
        if (!$outcome instanceof ProcessOutcome || $outcome->isFailed() || $outcome->hasEffect()) {
            return false;
        }
        $summary = $outcome->report->summary ?? '';

        return array_any($decidable, static fn(string $reason): bool => str_starts_with($summary, $reason));
    }

    /**
     * Asserts the query keeps every live file whose check in `$check` returns anything but a
     * decidable outcome, and returns how many files the check acted on and the query kept.
     *
     * @param array<string, int> $files Seeded file ids, keyed by a name for the failure message.
     * @param \Closure(string): Result<mixed> $check Runs the task's check on one path.
     * @param string|list<string> $decidable The skip reasons the query may decide, by their opening words.
     * @return array{acted: int, selected: int}
     */
    private function assertQueryKeepsEveryActedOnFile(?BuiltQuery $query, array $files, \Closure $check, string|array $decidable, string $case = ''): array
    {
        $decidable = is_string($decidable) ? [$decidable] : $decidable;
        $selected = array_flip($this->prefilterSelection($query));
        $acted = 0;
        foreach ($files as $name => $id) {
            $path = $this->prefilterFilePath($id);
            $result = $check($path);
            if (self::isDecidableByTheQuery($result, $decidable)) {
                continue;
            }
            $acted++;
            Assert::assertArrayHasKey($path, $selected, sprintf(
                '%sThe check acts on %s (%s), and the query left it out.',
                $case === '' ? '' : $case . ': ',
                $name,
                $result->isFailure() ? $result->getMessage() : self::summaryOf($result),
            ));
        }

        return ['acted' => $acted, 'selected' => count($selected)];
    }

    /** @param Result<mixed> $result */
    private static function summaryOf(Result $result): string
    {
        if ($result->isFailure()) {
            return $result->getMessage();
        }
        $outcome = $result->getValue();

        return $outcome instanceof ProcessOutcome ? ($outcome->report->summary ?? 'no report') : 'no outcome';
    }
}
