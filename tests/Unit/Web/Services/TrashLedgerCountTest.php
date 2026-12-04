<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashEmptier;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashRootJudgment;
use App\Library\Cleanup\TrashSurvey;
use App\Library\Cleanup\TrashSurveyAnswer;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashLedgerCopies;
use App\Library\Files\TrashLedgerSource;
use App\Web\Services\TrashEmptyService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Files\InProcessTrashSurvey;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TrashLocationsFactory;
use Tests\Support\Web\TrashFilesystemCalls;

/**
 * The count before a Delete reads recorded sizes and asks no trash folder itself, and the
 * delete in the job checks every copy before it removes one.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TrashLedgerCountTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected function setUp(): void
    {
        require dirname(__DIR__, 3) . '/Support/Web/TrashFilesystemCalls.php';
    }

    /**
     * The request makes no filesystem call: the survey answers for each root, once, and
     * Library Access is asked once per root by spelling. A path both ledgers hold counts once.
     */
    public function testCountUsesRecordedSizesWithoutAnyFilesystemCall(): void
    {
        $base = $this->createTemporaryDirectory('ledger-count');
        $roots = [$base . '/one/.trash', $base . '/two/.trash'];
        foreach ($roots as $root) {
            mkdir($root, 0777, true);
        }
        $missing = $roots[0] . '/missing.mkv';
        $link = $roots[1] . '/link.mkv';
        $directory = $roots[1] . '/directory';
        $outside = $base . '/outside.mkv';
        $repository = self::createMock(TrashLedgerCopies::class);
        $repository->expects(self::once())->method('activeCopies')
            ->with('Show', TrashLedgerSource::All, '', null)
            ->willReturn(Result::successWithArray([
                ['kind' => 'file', 'row_id' => 1, 'trash_path' => $missing, 'file_size' => 100],
                ['kind' => 'file', 'row_id' => 2, 'trash_path' => $missing, 'file_size' => 100],
                ['kind' => 'file', 'row_id' => 3, 'trash_path' => $link, 'file_size' => 50],
                ['kind' => 'file', 'row_id' => 4, 'trash_path' => $directory, 'file_size' => -10],
                ['kind' => 'file', 'row_id' => 5, 'trash_path' => $outside, 'file_size' => 999],
                ...self::backupRows([1 => [$missing, 999], 2 => [$roots[0] . '/backup.srt', 7], 3 => [$roots[1] . '/unknown.srt', null], 4 => [$outside, 999]]),
            ]));
        $policy = self::createMock(WritePolicy::class);
        $policy->expects(self::exactly(2))->method('verdictFor')
            ->willReturnCallback(FixedWritePolicy::readAndWrite()->verdictFor(...));
        $locations = $this->locations();
        $survey = new FixedTrashSurvey($locations, TrashRootJudgment::PRESENT);
        $service = new TrashEmptyService($repository, self::createStub(TrashCopyRepository::class), $locations, $survey, $this->resultHandler(), $policy);
        TrashFilesystemCalls::$calls = [];

        $result = $service->count('Show', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['count' => 5, 'bytes' => 157], $result->getValue());
        self::assertSame([], TrashFilesystemCalls::$calls);
        self::assertSame(1, $survey->calls);
        self::assertCount(2, $survey->roots);
    }

    /** A copy whose root did not answer is left out of the count, and a gone root's copies count with no bytes. */
    public function testCountLeavesOutSilentRootsAndCountsGoneRootsWithNoBytes(): void
    {
        $repository = self::createStub(TrashLedgerCopies::class);
        $repository->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 1, 'trash_path' => '/srv/a/.trash/a.mkv', 'file_size' => 100],
        ]));
        $locations = $this->locations();

        foreach ([TrashSurveyAnswer::SILENT => ['count' => 0, 'bytes' => 0], TrashRootJudgment::OFFLINE => ['count' => 0, 'bytes' => 0], TrashRootJudgment::GONE => ['count' => 1, 'bytes' => 0]] as $state => $expected) {
            $service = new TrashEmptyService($repository, self::createStub(TrashCopyRepository::class), $locations, new FixedTrashSurvey($locations, $state), $this->resultHandler(), FixedWritePolicy::readAndWrite());
            self::assertSame($expected, $service->count('', TrashLedgerSource::All)->getValue(), $state);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function unavailableRoots(): iterable
    {
        yield 'unreachable' => [false];
        yield 'write policy refusal' => [true];
    }

    #[DataProvider('unavailableRoots')]
    public function testCountAndEmptyExcludeUnavailableRoots(bool $refused): void
    {
        $base = $this->createTemporaryDirectory('ledger-unavailable');
        $root = $base . '/.trash';
        $path = $root . '/keep.mkv';
        if ($refused) {
            mkdir($root);
            file_put_contents($path, 'keep');
        }
        $repository = self::createMock(TrashLedgerCopies::class);
        $repository->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 1, 'trash_path' => $path, 'file_size' => 10],
            ...self::backupRows([2 => [$root . '/backup.srt', 20]]),
        ]));
        $copies = self::createMock(TrashCopyRepository::class);
        $repository->expects(self::never())->method('markCopyRemoved');
        $copies->expects(self::never())->method('delete');
        $policy = $refused ? FixedWritePolicy::readOnlyUnder([$base]) : FixedWritePolicy::readAndWrite();
        $locations = $this->locations($base);
        $logger = self::createStub(LoggerInterface::class);
        $service = new TrashEmptyService($repository, $copies, $locations, new InProcessTrashSurvey($locations, $logger), $this->resultHandler(), $policy);
        $emptier = new TrashEmptier($repository, $copies, $locations, $policy, new InProcessTrashSurvey($locations, $logger), $this->resultHandler(), $logger);

        $count = $service->count('', TrashLedgerSource::All);
        self::assertTrue($count->isSuccess());
        self::assertSame(['count' => 0, 'bytes' => 0], $count->getValue());
        $empty = $emptier->empty('', TrashLedgerSource::All);
        self::assertTrue($empty->isSuccess());
        self::assertSame([
            'deleted' => 0, 'missing' => 0, 'outside' => 0, 'failed' => 0,
            'offline' => $refused ? 0 : 2, 'read_only' => $refused ? 2 : 0, 'unrecorded' => 0,
            'offline_folders' => $refused ? [] : [PathNormalizer::normalize($root)],
        ], $empty->getValue());
        if ($refused) {
            self::assertSame('keep', file_get_contents($path));
        }
    }

    public function testEmptyRefusesSymlinksAndCopiesThroughAnEscapingAncestor(): void
    {
        $base = $this->createTemporaryDirectory('ledger-safe-delete');
        $root = $base . '/.trash';
        mkdir($root);
        $outside = $base . '/outside';
        mkdir($outside);
        file_put_contents($outside . '/keep.mkv', 'keep');
        file_put_contents($root . '/keep.mkv', 'keep inside');
        self::assertTrue(symlink($outside . '/keep.mkv', $root . '/link.mkv'));
        self::assertTrue(symlink($root . '/keep.mkv', $root . '/inside-link.mkv'));
        self::assertTrue(symlink($outside, $root . '/escape'));
        $repository = self::createMock(TrashLedgerCopies::class);
        $repository->method('activeCopies')->willReturn(Result::successWithArray([
            ['kind' => 'file', 'row_id' => 1, 'trash_path' => $root . '/link.mkv'],
            ['kind' => 'file', 'row_id' => 2, 'trash_path' => $root . '/escape/keep.mkv'],
            ['kind' => 'file', 'row_id' => 3, 'trash_path' => $outside . '/keep.mkv'],
            ['kind' => 'file', 'row_id' => 4, 'trash_path' => $root . '/inside-link.mkv'],
            ...self::backupRows([5 => [$root . '/link.mkv', null], 6 => [$root . '/escape/keep.mkv', null], 7 => [$root . '/inside-link.mkv', null]]),
        ]));
        $copies = self::createMock(TrashCopyRepository::class);
        $repository->expects(self::never())->method('markCopyRemoved');
        $copies->expects(self::never())->method('delete');
        $logger = self::createStub(LoggerInterface::class);
        $emptier = new TrashEmptier($repository, $copies, $this->locations(), FixedWritePolicy::readAndWrite(), new InProcessTrashSurvey($this->locations(), $logger), $this->resultHandler(), $logger);

        $result = $emptier->empty('', TrashLedgerSource::All);

        self::assertTrue($result->isSuccess());
        self::assertSame(['deleted' => 0, 'missing' => 0, 'outside' => 2, 'failed' => 5, 'offline' => 0, 'read_only' => 0, 'unrecorded' => 0, 'offline_folders' => []], $result->getValue());
        self::assertSame('keep', file_get_contents($outside . '/keep.mkv'));
        self::assertSame('keep inside', file_get_contents($root . '/keep.mkv'));
        unlink($root . '/link.mkv');
    }

    /**
     * The ledger rows of one backup copy per entry, keyed by row id, each a path and the size
     * recorded for it.
     *
     * @param array<int, array{string, int|null}> $copies
     * @return list<array<string, mixed>>
     */
    private static function backupRows(array $copies): array
    {
        $rows = [];
        foreach ($copies as $id => [$path, $size]) {
            $rows[] = ['kind' => 'copy', 'row_id' => $id, 'media_file_id' => 9, 'trash_path' => $path, 'file_size' => $size];
        }

        return $rows;
    }

    /** `$library` names the one library folder configured, so a `.trash` inside it is claimed. */
    private function locations(?string $library = null): TrashLocations
    {
        $config = self::createStub(Config::class);
        $config->method('getTrashDir')->willReturn('');
        $libraries = $library === null ? null : FixedLibraryRegistry::withPaths([new LibraryPath($library, 'movies', 1, null, false)]);

        return TrashLocationsFactory::forConfig($config, $libraries);
    }

    private function resultHandler(): ResultHandler
    {
        return new ResultHandler(self::createStub(LoggerInterface::class));
    }
}

/** A survey that gives every root the one state, and counts the calls and the roots asked. */
final class FixedTrashSurvey extends TrashSurvey
{
    public int $calls = 0;

    /** @var list<string> */
    public array $roots = [];

    public function __construct(TrashLocations $locations, private readonly string $state)
    {
        parent::__construct($locations, new SpyLogger(), ProbeGuardFactory::probesEverything(), [PHP_BINARY]);
    }

    #[\Override]
    public function ask(array $questions): array
    {
        $this->calls++;
        $answers = [];
        foreach ($questions as $key => $question) {
            $this->roots[] = $question['root'];
            $answers[$key] = new TrashSurveyAnswer($this->state);
        }

        return $answers;
    }
}
