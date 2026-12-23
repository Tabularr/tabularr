<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Files;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ResultStatus;
use App\Core\Models\ResultSubtype;
use App\Library\Files\MediaFileScopeRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaFileScopeRepositoryBehaviorTest extends TestCase
{
    use AssertsResults;
    use MediaServerSatelliteDatabase;

    /** On Windows a backslash separates names. On Linux and macOS it is part of a name, so such a path is another one. */
    private const bool BACKSLASH_SEPARATES = DIRECTORY_SEPARATOR === '\\';

    private MainDatabase $scopeDatabase;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->scopeDatabase = $this->mainDatabase();
        $this->seedTitleChain(1, '/Media/Show', '/Media/Show/Season/one.mkv');
        $this->seedTitleChain(2, '/Media/Other', '/Media/Other/two.mkv');
        $this->seedTitleChain(3, '/media/Show', '/media/Show/case.mkv');
        $this->seedTitleChain(4, '/Media/Showcase', '/Media/Showcase/sibling.mkv');
        $this->seedTitleChain(5, '/Media/Show/Gone', '/Media/Show/Gone/deleted.mkv');
        $this->db()->exec("UPDATE media_files SET deleted_at = '2026-10-06 00:00:00', deleted_reason = 'missing' WHERE id = 5");
    }

    private function scope(): MediaFileScopeRepository
    {
        return new MediaFileScopeRepository($this->scopeDatabase, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    /**
     * A dialog reads the first videos of a selection of the whole Media table, whose first rows
     * are music, in one statement: in the selection's order, each file once, a live file alone
     * unless the caller follows replaced files, and no more than it asks for.
     */
    public function testTheFirstIdsWithAnExtensionComeInTheSelectionsOrderEachOnce(): void
    {
        $now = '2026-07-10 00:00:00';
        $this->db()->exec('BEGIN');
        for ($id = 100; $id < 1100; $id++) {
            $this->db()->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '/Music/{$id}.mp3', '{$id}.mp3', 'mp3', 1, 1, '{$now}')");
        }
        $this->db()->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (2000, '/Media/Upper.MKV', 'Upper.MKV', 'MKV', 1, 1, '{$now}')");
        $this->db()->exec('COMMIT');
        $selection = [...range(100, 1099), '3', 3, 2000, 'bad', 0, 2, 5, 1, 4];
        $scope = $this->scope();

        self::assertSame([3, 2000, 2], $scope->firstIdsWithExtension($selection, ['mkv'], 3));
        self::assertSame([3, 2000, 2, 1, 4], $scope->firstIdsWithExtension($selection, ['mkv'], 10));
        self::assertSame([3, 2000, 2, 5, 1, 4], $scope->firstIdsWithExtension($selection, ['mkv'], 10, liveOnly: false));
        self::assertSame([100, 101], $scope->firstIdsWithExtension($selection, null, 2));
        self::assertSame([], $scope->firstIdsWithExtension($selection, ['avi'], 2));
        self::assertSame([], $scope->firstIdsWithExtension([], ['mkv'], 2));
    }

    public function testNestedScopesAcrossChunksDeliverEachLiveFileOnce(): void
    {
        $paths = array_merge(['/Media'], array_map(static fn(int $id): string => '/absent/' . $id, range(1, 200)), ['\\Media\\Show\\Season', '/Media/Show']);
        $delivered = [];
        $ok = $this->scope()->streamLiveFilesByFolderPaths($paths, static function (int $id, string $path) use (&$delivered): bool {
            $delivered[] = [$id, $path];
            return true;
        });
        sort($delivered);

        self::assertSame([true, [[1, '/Media/Show/Season/one.mkv'], [2, '/Media/Other/two.mkv'], [4, '/Media/Showcase/sibling.mkv']]], [$ok, $delivered]);
    }

    public function testDirectoryCountsAndPrefixMapsKeepCaseAndPathBoundaries(): void
    {
        $scope = $this->scope();
        self::assertSame(self::BACKSLASH_SEPARATES ? 1 : 0, self::assertSucceeded($scope->countLiveFilesByPathPrefix('\\Media\\Show\\')));
        $map = self::assertSucceeded($scope->findLiveFilesByPathPrefix('/Media/Show'));
        self::assertSame(['/Media/Show/Season/one.mkv'], array_keys($map));
        self::assertSame([1, '/Media/Show'], [$map['/Media/Show/Season/one.mkv']['media_file_id'], $map['/Media/Show/Season/one.mkv']['title_path']]);
        self::assertSame(self::BACKSLASH_SEPARATES ? 2 : 1, self::assertSucceeded($scope->countLiveFilesUnderPaths(['/Media/Show', '\\media\\Show', ' '])));
        self::assertSame(false, self::assertSucceeded($scope->hasLiveFilesUnderPath('/Media/show')));
        self::assertSame(false, self::assertSucceeded($scope->hasLiveFilesUnderPath(' ')));
        self::assertSame(self::BACKSLASH_SEPARATES, self::assertSucceeded($scope->hasLiveFilesUnderPath('\\Media\\Show')));
        self::assertSame(0, self::assertSucceeded($scope->countLiveFilesUnderPaths(['/'])));
        self::assertSame(false, self::assertSucceeded($scope->hasLiveFilesUnderPath('/')));
    }

    /**
     * The rows of a page's file IDs come in the shape the prefix read gives, each once, with no
     * row for a deleted file, an unknown ID, or an ID below one, and a page past 500 IDs is read
     * in parts.
     */
    public function testIdentityRowsByIdMatchThePrefixReadOfTheSameFiles(): void
    {
        $scope = $this->scope();
        $prefix = self::assertSucceeded($scope->findLiveFilesByPathPrefix('/Media/Show'));
        $byId = self::assertSucceeded($scope->findLiveFilesByIds([1, 1, 5, 0, -3, 999, ...range(1000, 1600)]));
        self::assertSame($prefix, $byId);
        self::assertSame(['/Media/Show/Season/one.mkv', '/Media/Other/two.mkv'], array_keys(self::assertSucceeded($scope->findLiveFilesByIds([1, 2]))));
        self::assertSame([], self::assertSucceeded($scope->findLiveFilesByIds([])));
    }

    /**
     * A row stored at exactly the path is a file, in the stored case and the system's separators, and a row a
     * move or a deletion closed still is, because a loose film a task renamed leaves only that row.
     */
    public function testAStoredFileIsAnExactStoredPath(): void
    {
        $scope = $this->scope();
        self::assertSame(true, self::assertSucceeded($scope->isStoredFile('/Media/Show/Season/one.mkv')));
        self::assertSame(self::BACKSLASH_SEPARATES, self::assertSucceeded($scope->isStoredFile('\Media\Show\Season\one.mkv')));
        self::assertSame(false, self::assertSucceeded($scope->isStoredFile('/Media/Show/Season/ONE.mkv')));
        self::assertSame(false, self::assertSucceeded($scope->isStoredFile('/Media/Show')));
        self::assertSame(true, self::assertSucceeded($scope->isStoredFile('/Media/Show/Gone/deleted.mkv')));
        self::assertSame(false, self::assertSucceeded($scope->isStoredFile(' ')));
    }

    /** A spread sample keeps path boundaries and case, skips deleted rows and reaches the last title. */
    public function testASpreadSampleReachesAcrossTheFolder(): void
    {
        for ($id = 10; $id < 30; $id++) {
            $this->seedTitleChain($id, '/Share/Title ' . $id, '/Share/Title ' . $id . '/file.mkv');
        }
        $scope = $this->scope();

        $sample = self::assertSucceeded($scope->spreadLiveFilePathsUnderPath('/Share', 4));
        self::assertSame(['/Share/Title 10/file.mkv', '/Share/Title 15/file.mkv', '/Share/Title 20/file.mkv', '/Share/Title 25/file.mkv'], $sample);
        self::assertSame(self::BACKSLASH_SEPARATES ? ['/Media/Show/Season/one.mkv'] : [], self::assertSucceeded($scope->spreadLiveFilePathsUnderPath('\Media\Show', 16)));
        self::assertSame([], self::assertSucceeded($scope->spreadLiveFilePathsUnderPath('/Media/Show/Gone', 16)));
        self::assertSame([], self::assertSucceeded($scope->spreadLiveFilePathsUnderPath(' ', 16)));
        self::assertSame([], self::assertSucceeded($scope->spreadLiveFilePathsUnderPath('/Share', 0)));
    }

    public function testSummariesKeepIndependentNestedCountsAndClampTheSample(): void
    {
        self::assertSame([
            '/Media' => ['count' => 3, 'minPath' => '/Media/Other/two.mkv', 'maxPath' => '/Media/Showcase/sibling.mkv', 'sample' => ['/Media/Other/two.mkv']],
            ...(self::BACKSLASH_SEPARATES ? [] : ['\\Media\\Show\\' => ['count' => 0, 'minPath' => '', 'maxPath' => '', 'sample' => []]]),
            '/Media/Show' => ['count' => 1, 'minPath' => '/Media/Show/Season/one.mkv', 'maxPath' => '/Media/Show/Season/one.mkv', 'sample' => ['/Media/Show/Season/one.mkv']],
            '/Media/show' => ['count' => 0, 'minPath' => '', 'maxPath' => '', 'sample' => []],
        ], self::assertSucceeded($this->scope()->summarizeLiveFilesByFolderPaths(['/Media', '\\Media\\Show\\', '/Media/Show', '/Media/show'], 0)));
    }

    public function testUnparsedFilesDeduplicateNestedScopesAcrossChunks(): void
    {
        $this->db()->exec("UPDATE media_items SET kind = 'media' WHERE id IN (1, 3, 4, 5)");
        $paths = array_merge(['/Media/Show'], array_map(static fn(int $id): string => '/absent/' . $id, range(1, 200)), ['/Media/Show/Season']);
        self::assertSame([['id' => 1, 'file_path' => '/Media/Show/Season/one.mkv', 'file_extension' => 'mkv', 'media_item_id' => 1, 'media_title_id' => 1]], self::assertSucceeded($this->scope()->findUnparsedFilesUnderPaths($paths)));
    }

    public function testFolderAndIdStreamsStopBeforeTheNextChunk(): void
    {
        $scope = $this->scope();
        foreach (['folder', 'id'] as $kind) {
            $delivered = [];
            $callback = static function (int $id, string $path) use (&$delivered): bool {
                $delivered[] = [$id, $path];
                return false;
            };
            $ok = $kind === 'folder'
                ? $scope->streamLiveFilesByFolderPaths(array_merge(['/Media/Show'], array_map(static fn(int $id): string => '/absent/' . $id, range(1, 200)), ['/Media/Other']), $callback)
                : $scope->streamLiveFilesByIds(array_merge([1], range(100, 598), [2]), $callback);
            self::assertSame([true, [[1, '/Media/Show/Season/one.mkv']]], [$ok, $delivered]);
        }
    }

    /**
     * An id stream reads each positive id once, in the chunk of its first place, so a list with
     * repeats, zeros, and negative ids delivers each live file once.
     */
    public function testAnIdStreamDeliversEachLiveFileOnce(): void
    {
        $delivered = [];
        $ok = $this->scope()->streamLiveFilesByIds([2, 0, -1, 2, 1, 4, 1, 5], static function (int $id, string $path) use (&$delivered): bool {
            $delivered[] = $id;
            return true;
        });
        sort($delivered);

        self::assertSame([true, [1, 2, 4]], [$ok, $delivered]);
    }

    /**
     * An id stream that its reader stops after the first chunk never copies the rest of a long
     * list, so Edit Tracks refuses a selection of every file of a large library without running
     * out of memory: a list of 700,000 ids holds 11 MB, and the stream takes less than 2 MB more.
     */
    public function testAnIdStreamStoppedEarlyTakesNoCopyOfTheWholeList(): void
    {
        $ids = range(1, 700_000);
        $delivered = 0;
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->scope()->streamLiveFilesByIds($ids, static function () use (&$delivered): bool {
            $delivered++;
            return false;
        });
        $taken = memory_get_peak_usage() - $before;

        self::assertSame(1, $delivered);
        self::assertLessThan(2_000_000, $taken, 'The stream took ' . $taken . ' bytes over the list it was given.');
    }

    /** @return iterable<string, array{string}> */
    public static function resultReads(): iterable
    {
        foreach (['prefixCount', 'prefixMap', 'idMap', 'pathsCount', 'exists', 'storedFile', 'spread', 'liveCount', 'libraryCount', 'unparsed', 'summary', 'folderIds'] as $operation) {
            yield $operation => [$operation];
        }
    }

    #[DataProvider('resultReads')]
    public function testReadFailuresReturnDatabaseFailures(string $operation): void
    {
        $this->db()->exec('ALTER TABLE media_files RENAME TO unavailable_files');
        $scope = $this->scope();
        $result = match ($operation) {
            'prefixCount' => $scope->countLiveFilesByPathPrefix('/Media'),
            'prefixMap' => $scope->findLiveFilesByPathPrefix('/Media'),
            'idMap' => $scope->findLiveFilesByIds([1]),
            'pathsCount' => $scope->countLiveFilesUnderPaths(['/Media']),
            'exists' => $scope->hasLiveFilesUnderPath('/Media'),
            'storedFile' => $scope->isStoredFile('/Media/Show/Season/one.mkv'),
            'spread' => $scope->spreadLiveFilePathsUnderPath('/Media', 4),
            'liveCount' => $scope->countLiveFiles(),
            'libraryCount' => $scope->countLibraryFiles(),
            'summary' => $scope->summarizeLiveFilesByFolderPaths(['/Media'], 1),
            'folderIds' => $scope->findLiveFileIdsByFolderPath('/Media'),
            default => $scope->findUnparsedFilesUnderPaths(['/Media']),
        };
        self::assertSame([ResultStatus::Failure, ResultSubtype::DatabaseFailure], [$result->getStatus(), $result->getSubtype()]);
    }

    public function testAnEmptyUnparsedScopeIsAnInvalidArgument(): void
    {
        $result = $this->scope()->findUnparsedFilesUnderPaths([' ', '']);
        self::assertSame([ResultStatus::Failure, ResultSubtype::InvalidArgumentFailure], [$result->getStatus(), $result->getSubtype()]);
    }

    public function testFailedStreamsDoNotDeliverFiles(): void
    {
        $this->db()->exec('ALTER TABLE media_files RENAME TO unavailable_files');
        $delivered = [];
        $callback = static function (int $id, string $path) use (&$delivered): bool {
            $delivered[] = [$id, $path];
            return true;
        };
        self::assertSame([false, false, []], [$this->scope()->streamLiveFilesByFolderPaths(['/Media'], $callback), $this->scope()->streamLiveFilesByIds([1], $callback), $delivered]);
    }

    #[DataProvider('summaryFailures')]
    public function testAFailedSummaryIsADatabaseFailureNotAnEmptyFolder(bool $sample): void
    {
        $db = $this->scopeDatabase->getDb();
        $context = 'summarizeLiveFilesByFolderPaths ' . ($sample ? 'sample' : 'aggregates');
        $db->setAuthorizer(static function (int $action) use ($context): int {
            if ($action !== 21) {
                return \SQLite3::OK;
            }
            foreach (debug_backtrace() as $frame) {
                if (($frame['class'] ?? '') === \App\Core\Database\SqliteStatementRunner::class && ($frame['args'][2] ?? null) === $context) {
                    return \SQLite3::DENY;
                }
            }
            return \SQLite3::OK;
        });
        try {
            $result = $this->scope()->summarizeLiveFilesByFolderPaths(['/Media'], 1);
            self::assertSame([ResultStatus::Failure, ResultSubtype::DatabaseFailure], [$result->getStatus(), $result->getSubtype()]);
        } finally {
            $db->setAuthorizer(null);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function summaryFailures(): iterable
    {
        yield 'aggregate' => [false];
        yield 'sample' => [true];
    }
}
