<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Services;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\InProcessPathAnswerProbe;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\PathAnswers;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use App\MediaInfo\Services\FfprobeFallbackProber;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\SilentShareBudget;
use App\MediaInfo\Worker\MediaInfoReadPool;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FixedHeldFileProbe;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaInfo\MediaInfoReadPoolFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * Read Detailed MediaInfo reads many files through the read pool, as many at once as MediaInfo
 * Workers allows and at the pace Automatic finds, and stores each read as a single detailed
 * read would. A PHP script stands in for mediainfo: a file named `<ms>-<name>` takes that
 * long, one whose name holds `hang` never answers, and one whose name holds `nothing` answers
 * with a General track and nothing else, as mediainfo does for a file it cannot read. One whose
 * name holds `leaves` answers the same and is at another name by then.
 */
final class MediaInfoServiceDetailedReadsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string STAND_IN = <<<'PHP'
        <?php
        $path = $argv[count($argv) - 1];
        $name = basename($path);
        if (str_contains($name, 'slowonce') && !is_file('__RECORDS__/' . $name . '.1.started')) {
            // Its first read outlasts its deadline only once the other files are read, so the
            // deadline the test's clock passes ends this read alone.
            for ($wait = 0; $wait < 200 && !is_file('__RECORDS__/reads.log'); $wait++) {
                usleep(50000);
            }
            usleep(500000);
            touch('__RECORDS__/' . $name . '.1.started');
            sleep(30);
            exit(0);
        }
        if (str_contains($name, 'slowalways')) {
            $n = 1;
            while (is_file('__RECORDS__/' . $name . '.' . $n . '.started')) {
                $n++;
            }
            touch('__RECORDS__/' . $name . '.' . $n . '.started');
            sleep(30);
            exit(0);
        }
        if (str_contains($name, 'hang')) {
            sleep(30);
            exit(0);
        }
        $began = microtime(true);
        if (preg_match('/^(\d+)-/', $name, $match) === 1) {
            usleep(1000 * (int) $match[1]);
        }
        file_put_contents('__RECORDS__/reads.log', sprintf("%s %.6f %.6f %s\n", $name, $began, microtime(true), json_encode(array_slice($argv, 1))), FILE_APPEND | LOCK_EX);
        if (str_contains($name, 'leaves')) {
            rename($path, dirname($path) . '/moved-' . $name);
        }
        if (str_contains($name, 'nothing') || str_contains($name, 'leaves')) {
            echo '{"media":{"track":[{"@type":"General"}]}}';
            exit(0);
        }
        echo file_get_contents('__FIXTURE__');
        PHP;

    private string $directory;

    private string $records;

    private SqliteConnection $db;

    private MediaInfoRepository $repository;

    private SpyLogger $logger;

    /** @var array<int, string> The library's files by id. */
    private array $files = [];

    /** @var list<array{int, Result<mixed>}> Each file's outcome, in the order it was handed over. */
    private array $outcomes = [];

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('detailed-reads');
        $this->records = $this->directory . '/records';
        mkdir($this->records);
        mkdir($this->directory . '/Films');
        $this->logger = new SpyLogger();
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $this->logger)))->create();
        $this->repository = new MediaInfoRepository(
            $main,
            $this->logger,
            new ResultHandler($this->logger),
            new SqliteRunnerFactory(),
            self::createStub(ScanExclusionPolicyFactory::class),
        );
    }

    /**
     * Files are read side by side, up to the number MediaInfo Workers names, and each is stored
     * as a detailed read. Each read takes most of a second, so a loaded machine still starts a
     * second read while the first runs.
     */
    public function testFilesAreReadInDetailSeveralAtOnceUpToTheWorkers(): void
    {
        $this->library(['800-a.mkv', '800-b.mkv', '800-c.mkv', '800-d.mkv', '800-e.mkv', '800-f.mkv']);

        $service = $this->service(3, false);

        $ran = $this->readWith($service);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        $most = $this->mostAtOnce();
        self::assertGreaterThanOrEqual(2, $most);
        self::assertLessThanOrEqual(3, $most);
        self::assertSame(array_keys($this->files), $this->sortedReadIds(true));
        foreach (array_keys($this->files) as $id) {
            self::assertSame(MediaInfoParseSpeed::detailed(), $this->stored($id)?->parseSpeed, 'File ' . $id . ' is stored as a detailed read.');
        }
        foreach ($this->loggedArguments() as $arguments) {
            self::assertNotContains('--ParseSpeed=0', $arguments, 'Every read is the detailed one, though the setting reads fast.');
        }
        self::assertSame('3 reads at once', $service->detailedReadsNote());
    }

    /**
     * While MediaInfo Workers is Automatic the reads follow the pace, which starts at its first
     * number rather than at the most the processor allows, so a single spinning drive that gets
     * slower with more reads can still settle on fewer.
     */
    public function testUnderAutomaticTheReadsStartAtThePacesNumber(): void
    {
        $this->library(['700-a.mkv', '700-b.mkv', '700-c.mkv', '700-d.mkv', '700-e.mkv', '700-f.mkv']);
        $service = $this->service(8, true);

        $ran = $this->readWith($service);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(SettingsRegistry::MEDIAINFO_READS_AUTO_START, $this->mostAtOnce());
        self::assertSame('measuring with ' . SettingsRegistry::MEDIAINFO_READS_AUTO_START . ' reads at once', $service->detailedReadsNote());
    }

    /**
     * A stop, as when a library scan starts, ends the reads that run and starts no more, so the
     * scan has the drives to itself. The files not read keep their fast rows and get no mark,
     * so the next run reads them. The pool asks about the stop once a second, so every file
     * after the first never answers, and the run ends only because the stop ended its reads.
     */
    public function testAStopEndsTheRunningReadsAndLeavesTheOtherFilesForTheNextRun(): void
    {
        $this->temporaryDirectoriesMayOutliveThisTest('On Windows a read the stop ended can still hold the stand-in script while it exits.');
        $this->library(['a.mkv', 'b-hang.mkv', 'c-hang.mkv', 'd-hang.mkv', 'e-hang.mkv']);
        $started = hrtime(true);

        $ran = $this->read(workers: 3, automatic: false, stopAfter: 1);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertLessThan(20.0, (hrtime(true) - $started) / 1e9, 'The hanging reads were ended rather than waited for.');
        self::assertSame([1], array_column($this->outcomes, 0), 'Only the file read before the stop is handed over.');
        foreach ([2, 3, 4, 5] as $id) {
            self::assertSame(MediaInfoParseSpeed::Fast, $this->stored($id)?->parseSpeed);
        }
        self::assertSame([2, 3, 4, 5], $this->waiting());
    }

    /**
     * A file mediainfo describes nothing of keeps its fast row and is marked, as a single
     * detailed read marks it, and the files beside it are stored.
     */
    public function testAFileTheReadDescribesNothingOfIsMarkedAndTheOthersAreStored(): void
    {
        $this->library(['a.mkv', 'b-nothing.mkv', 'c.mkv']);

        $ran = $this->read(workers: 2, automatic: false);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([1, 3], $this->sortedReadIds(true));
        $failed = array_values(array_filter($this->outcomes, static fn(array $outcome): bool => $outcome[1]->isFailure()));
        self::assertSame([2], array_column($failed, 0));
        self::assertSame([], $this->waiting(), 'The marked file no longer waits for a detailed read.');
        self::assertSame(MediaInfoParseSpeed::Fast, $this->stored(2)?->parseSpeed);
    }

    /**
     * A file that a task moves or renames while it is read answers nothing at the place it left, which
     * is no fault of the file. Its stored MediaInfo follows it to the new place, so a mark on it would
     * keep the file from ever being read in detail there.
     */
    public function testAFileThatLeftWhileItWasReadIsNotMarked(): void
    {
        $this->library(['a.mkv', 'b-leaves.mkv']);

        $ran = $this->read(workers: 2, automatic: false);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([1], $this->sortedReadIds(true));
        self::assertSame([2], $this->waiting(), 'The file still waits for its detailed read.');
        $left = array_values(array_filter($this->outcomes, static fn(array $outcome): bool => $outcome[0] === 2));
        self::assertTrue($left[0][1]->isFileNotFoundFailure(), $left[0][1]->getMessage());
    }

    /**
     * A scan that names its files as ones to read in detail, as one that finds up to 100 new
     * files under Automatic does, reads them side by side through the pool, in detail, rather
     * than one at a time.
     */
    public function testAScanReadsTheFilesItNamesInDetailSeveralAtOnce(): void
    {
        $this->library(['800-a.mkv', '800-b.mkv', '800-c.mkv', '800-d.mkv']);
        $this->db->exec('DELETE FROM mediainfo_general_tracks');

        $stats = $this->service(3, false)->populateForMediaFileIds(array_keys($this->files), null, null, array_keys($this->files));

        self::assertSame(4, $stats['refreshed']);
        self::assertGreaterThanOrEqual(2, $this->mostAtOnce());
        foreach (array_keys($this->files) as $id) {
            self::assertSame(MediaInfoParseSpeed::detailed(), $this->stored($id)?->parseSpeed);
        }
        foreach ($this->loggedArguments() as $arguments) {
            self::assertNotContains('--ParseSpeed=0', $arguments);
        }
    }

    /** A file on a share the run gave up is handed over as a failure without a read. */
    public function testAFileOnAShareTheRunGaveUpIsNotRead(): void
    {
        $this->library(['a.mkv', 'b.mkv']);
        $shares = new SilentShareBudget(mounts: [], asksBeforeStat: false);
        $shares->giveUp($shares->shareOf($this->files[1]));

        $ran = $this->readWith($this->service(2, false), $shares);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([[1, true], [2, true]], array_map(static fn(array $outcome): array => [$outcome[0], $outcome[1]->isFailure()], $this->outcomes));
        self::assertFileDoesNotExist($this->records . '/reads.log', 'Nothing was read.');
    }

    /**
     * A read that passes its deadline while other reads run beside it may have been slowed by
     * them, as several reads at once share a slow link, so the file is read once more alone,
     * as a library scan reads such a file, and its detailed read is stored. A file whose read
     * passed its deadline was marked unreadable at once, so no later run read it again until
     * the file changed.
     */
    public function testAFileWhoseReadPassedItsDeadlineBesideOthersIsReadOnceMoreAlone(): void
    {
        $this->temporaryDirectoriesMayOutliveThisTest('On Windows a read the deadline ended can still hold the stand-in script while it exits.');
        $this->library(['a.mkv', 'b-slowonce.mkv']);

        $ran = $this->readWith($this->service(2, false, $this->clockPassingTheDeadlineAtEachSlowRead()));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([1, 2], $this->sortedReadIds(true), 'Both files are stored as detailed reads.');
        self::assertSame(MediaInfoParseSpeed::detailed(), $this->stored(2)?->parseSpeed);
        self::assertSame([], $this->waiting());
    }

    /**
     * A file whose read passes its deadline again when it is read alone, while its folder
     * answers, is marked as one whose detailed read fails, so the background read does not try
     * it on every run.
     */
    public function testAFileWhoseReadPassesItsDeadlineAloneTooIsMarked(): void
    {
        $this->temporaryDirectoriesMayOutliveThisTest('On Windows a read the deadline ended can still hold the stand-in script while it exits.');
        $this->library(['a-slowalways.mkv']);

        $ran = $this->readWith($this->service(2, false, $this->clockPassingTheDeadlineAtEachSlowRead()));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([[1, true]], array_map(static fn(array $outcome): array => [$outcome[0], $outcome[1]->isFailure()], $this->outcomes));
        self::assertFileExists($this->records . '/a-slowalways.mkv.2.started', 'The file was read a second time.');
        self::assertSame([], $this->waiting(), 'The marked file no longer waits for a detailed read.');
        self::assertSame(MediaInfoParseSpeed::Fast, $this->stored(1)?->parseSpeed);
    }

    /**
     * A share that answers late because the run's own reads fill its link is still answering,
     * so a wait in which a read on that share ended costs nothing of its silent-share budget.
     * Each read here runs 4 s, so the pool asks the share after 3 s, and the share answers each
     * question after 6 s of reported silence while the reads beside it end. The probe answers
     * only once a read has ended, because on a busy machine the stand-in can take longer to
     * start than the 3 s before the first question. Two such waits came to 12 s, past the 10 s
     * budget, and the third file was left for the next run with the line that the share stopped
     * answering.
     */
    public function testAShareThatAnswersLateWhileAReadOnItEndsIsNotChargedSilence(): void
    {
        $this->library(['4000-a.mkv', '4000-b.mkv', '4000-c.mkv']);
        $shares = new SilentShareBudget(limitSeconds: 10.0, mounts: [], asksBeforeStat: false);

        $ran = $this->readWith($this->service(2, false, null, $this->lateProbe(3.0, true)), $shares);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([1, 2, 3], $this->sortedReadIds(true), 'Every file is read in detail.');
        self::assertSame([], $shares->silentShareSentences());
        self::assertSame(10.0, $shares->remainingSeconds($shares->shareOf($this->files[1])));
    }

    /**
     * Two reads at once on a slow link end together every half minute or so, while each wait on
     * the share lasts a few seconds, so most waits see no read end. A read on the share that
     * ended within the time one read may take still shows the share serves its files. Here the
     * first read ends after 1 s and the second runs 7 s, so the pool asks the share after 3 s and
     * 6 s, and each answer comes after 6 s of reported silence with no read ending during the
     * wait. The probe answers only once the first read has ended, because on a busy machine the
     * stand-in can take longer to start than the 3 s before the first question. Charged, the two
     * came to 12 s, past the 10 s budget, and the second file was left.
     */
    public function testALateAnswerSoonAfterAReadOnTheShareEndedIsNotChargedSilence(): void
    {
        $this->library(['1000-a.mkv', '7000-b.mkv']);
        $shares = new SilentShareBudget(limitSeconds: 10.0, mounts: [], asksBeforeStat: false);

        $ran = $this->readWith($this->service(2, false, null, $this->lateProbe(0.1, true)), $shares);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([1, 2], $this->sortedReadIds(true), 'Every file is read in detail.');
        self::assertSame([], $shares->silentShareSentences());
        self::assertSame(10.0, $shares->remainingSeconds($shares->shareOf($this->files[2])));
    }

    /**
     * A late answer while no read on the share ends is silence all the same, because nothing
     * says the share still serves its files. One read that never ends is asked about every 3 s,
     * each answer comes after 6 s of reported silence, and the second runs past the 10 s budget.
     */
    public function testALateAnswerWhileNoReadOnTheShareEndsIsChargedAsSilence(): void
    {
        $this->temporaryDirectoriesMayOutliveThisTest('On Windows a read the give-up ended can still hold the stand-in script while it exits.');
        $this->library(['a-hang.mkv']);
        $shares = new SilentShareBudget(limitSeconds: 10.0, mounts: [], asksBeforeStat: false);

        $ran = $this->readWith($this->service(2, false, null, $this->lateProbe(0.1)), $shares);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([[1, true]], array_map(static fn(array $outcome): array => [$outcome[0], $outcome[1]->isFailure()], $this->outcomes));
        self::assertTrue($shares->holds($this->files[1]), 'The share was given up.');
        self::assertSame(0.0, $shares->remainingSeconds($shares->shareOf($this->files[1])));
    }

    /**
     * A run the pool could not start says why in its own message, so a failure names the pool's
     * reason. The message said only that MediaInfo could not be started, and the gate's
     * rejections on 2026-12-03 named no cause.
     */
    public function testARunThePoolCouldNotStartNamesThePoolsReason(): void
    {
        $this->library(['a.mkv']);
        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn(2);
        $config->method('settingString')->willReturn('');
        $pool = MediaInfoReadPoolFactory::withoutMediaInfo($config, $this->logger);
        $reason = $pool->run([], 1)->getMessage();
        self::assertNotSame('', $reason);

        $ran = $this->readWith($this->service(2, false, pool: $pool));

        self::assertTrue($ran->isFailure());
        self::assertStringContainsString(NameMark::fromStars('MediaInfo could not be started, so no *Detailed MediaInfo* was read'), $ran->getMessage());
        self::assertStringContainsString($reason, $ran->getMessage());
    }

    /**
     * A probe whose every path answers after `$waitSeconds` of real time, reported as 6 s of
     * silence, or is given up when the caller stops waiting. With `$afterARead` it also waits,
     * for up to 30 s, until a read of the stand-in has ended, and then 1 s more for its process
     * to exit.
     */
    private function lateProbe(float $waitSeconds, bool $afterARead = false): PathAnswerProbe
    {
        return new class ($waitSeconds, $afterARead ? $this->records . '/reads.log' : null) implements PathAnswerProbe {
            public function __construct(private readonly float $waitSeconds, private readonly ?string $readsLog) {}

            #[\Override]
            public function await(array $paths, float $patienceSeconds, \Closure $onSilence, float $startSeconds = SettingsRegistry::CHILD_START_SECONDS): PathAnswers
            {
                if ($paths === []) {
                    return PathAnswers::answered();
                }
                usleep((int) ($this->waitSeconds * 1e6));
                if ($this->readsLog !== null && !is_file($this->readsLog)) {
                    for ($wait = 0; $wait < 600 && !is_file($this->readsLog); $wait++) {
                        usleep(50000);
                    }
                    usleep(1000000);
                }

                return $onSilence($paths[0], 6.0) ? PathAnswers::answered() : PathAnswers::silent($paths);
            }
        };
    }

    /**
     * A clock that runs with the system's, and moves a deadline and more ahead each time a slow
     * read of the stand-in starts, so that read passes its deadline and no other does.
     */
    private function clockPassingTheDeadlineAtEachSlowRead(): MonotonicClock
    {
        $records = $this->records;

        return new class ($records) implements MonotonicClock {
            public function __construct(private readonly string $records) {}

            #[\Override]
            public function now(): float
            {
                $started = count(glob($this->records . '/*.started') ?: []);

                return hrtime(true) / 1e9 + $started * (SettingsRegistry::MEDIAINFO_COMMAND_TIMEOUT_MAX_SECONDS + 10.0);
            }
        };
    }

    /**
     * Creates the files under one folder, each with a fast row.
     *
     * @param list<string> $names
     */
    private function library(array $names): void
    {
        $insert = $this->db->prepare("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:id, :path, :name, 'mkv', 1, 1, '2026-12-02 00:00:00')");
        self::assertNotFalse($insert);
        /** @var array<string, mixed> $json */
        $json = json_decode($this->fixture(), true, 512, JSON_THROW_ON_ERROR);
        $parser = new MediaInfoJsonParser($this->logger, new LanguageUtils(), new MusicTagNormalizer());
        foreach ($names as $index => $name) {
            $id = $index + 1;
            $path = $this->directory . '/Films/' . $name;
            file_put_contents($path, 'a film ' . $name);
            $this->files[$id] = $path;
            $insert->reset();
            $insert->bindValue(':id', $id, SQLITE3_INTEGER);
            $insert->bindValue(':path', $path, SQLITE3_TEXT);
            $insert->bindValue(':name', $name, SQLITE3_TEXT);
            self::assertNotFalse($insert->execute());
            $record = $parser->parse($json, $id, (int) filemtime($path), (int) filesize($path))->withParseSpeed(MediaInfoParseSpeed::Fast);
            self::assertTrue($this->repository->replaceRecord($record)->isSuccess());
        }
    }

    /** @return Result<mixed> */
    private function read(int $workers, bool $automatic, ?int $stopAfter = null): Result
    {
        return $this->readWith($this->service($workers, $automatic), null, $stopAfter);
    }

    /** @return Result<mixed> */
    private function readWith(MediaInfoService $service, ?SilentShareBudget $shares = null, ?int $stopAfter = null): Result
    {
        $handed = false;

        return $service->readDetailedFiles(
            function () use (&$handed): array {
                if ($handed) {
                    return [];
                }
                $handed = true;

                return $this->files;
            },
            count($this->files),
            $shares ?? new SilentShareBudget(mounts: [], asksBeforeStat: false),
            function (int $id, string $path, Result $result): void {
                self::assertSame($this->files[$id], $path);
                $this->outcomes[] = [$id, $result];
            },
            fn(): bool => $stopAfter !== null && count($this->outcomes) >= $stopAfter,
        );
    }

    private function service(int $workers, bool $automatic, ?MonotonicClock $poolClock = null, ?PathAnswerProbe $probe = null, ?MediaInfoReadPool $pool = null): MediaInfoService
    {
        $config = self::createStub(Config::class);
        $config->method('getMediaInfoWorkers')->willReturn($workers);
        $config->method('mediaInfoWorkersAreAutomatic')->willReturn($automatic);
        $config->method('settingString')->willReturn('');
        $script = $this->directory . '/fake-mediainfo.php';
        file_put_contents($script, strtr(self::STAND_IN, [
            '__RECORDS__' => addslashes($this->records),
            '__FIXTURE__' => addslashes(dirname(__DIR__, 3) . '/Fixtures/MediaInfo/truncated-matroska.json'),
        ]));
        $program = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($script);

        return new MediaInfoService(
            new SystemMonotonicClock(),
            $config,
            $this->logger,
            new ResultHandler($this->logger),
            $this->repository,
            new MediaInfoJsonParser($this->logger, new LanguageUtils(), new MusicTagNormalizer()),
            self::createStub(CommandRunner::class),
            $pool ?? MediaInfoReadPoolFactory::reading($config, $this->logger, $program, $poolClock),
            ToolPaths::offPath(),
            self::createStub(FfprobeFallbackProber::class),
            self::createStub(ScanExclusionPolicyFactory::class),
            new PathAnswerWait($probe ?? new InProcessPathAnswerProbe(), self::createStub(LoggerInterface::class)),
            new FixedHeldFileProbe(),
            new \Tests\Support\Realtime\RecordingMercurePublisher(),
            \Tests\Support\MediaInfo\StatisticsWriterReaders::off(self::createStub(\App\Core\Process\CommandRunner::class)),
        );
    }

    /**
     * The ids handed over with a stored read, or with another outcome, in id order.
     *
     * @return list<int>
     */
    private function sortedReadIds(bool $stored): array
    {
        $ids = [];
        foreach ($this->outcomes as [$id, $result]) {
            if ($result->isSuccess() && $result->getValue() === true) {
                if ($stored) {
                    $ids[] = $id;
                }
            } elseif (!$stored) {
                $ids[] = $id;
            }
        }
        sort($ids);

        return $ids;
    }

    private function stored(int $id): ?MediaInfoGeneral
    {
        $found = $this->repository->findGeneralByMediaFileId($id);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $general = $found->getValue();

        return $general instanceof MediaInfoGeneral ? $general : null;
    }

    /** @return list<int> The files whose stored read is still a fast one that waits. */
    private function waiting(): array
    {
        $listed = $this->repository->fastReadMediaFileIds();
        self::assertTrue($listed->isSuccess(), $listed->getMessage());
        /** @var list<int> $ids */
        $ids = $listed->getValue();
        sort($ids);

        return $ids;
    }

    /** The most reads that ran at one moment, from the stand-in's log. */
    private function mostAtOnce(): int
    {
        $events = [];
        foreach ($this->logLines() as [, $began, $ended]) {
            $events[] = [$began, 1];
            $events[] = [$ended, -1];
        }
        // An end sorts before a start at the same instant, so touching reads do not overlap.
        usort($events, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $running = 0;
        $most = 0;
        foreach ($events as [, $change]) {
            $running += $change;
            $most = max($most, $running);
        }

        return $most;
    }

    /** @return list<list<string>> The arguments of each read the stand-in logged. */
    private function loggedArguments(): array
    {
        return array_map(static fn(array $line): array => $line[3], $this->logLines());
    }

    /** @return list<array{string, float, float, list<string>}> */
    private function logLines(): array
    {
        $lines = [];
        foreach (file($this->records . '/reads.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [$name, $began, $ended, $arguments] = explode(' ', $line, 4);
            /** @var list<string> $decoded */
            $decoded = json_decode($arguments, true, 512, JSON_THROW_ON_ERROR);
            $lines[] = [$name, (float) $began, (float) $ended, $decoded];
        }

        return $lines;
    }

    private function fixture(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/Fixtures/MediaInfo/truncated-matroska.json');
    }
}
