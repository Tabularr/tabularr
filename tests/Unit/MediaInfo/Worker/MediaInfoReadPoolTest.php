<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Worker;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\ProcessReadBytes;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\TempPathProvider;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Worker\MediaInfoReadCommand;
use App\MediaInfo\Worker\MediaInfoReadPace;
use App\MediaInfo\Worker\MediaInfoReadPool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\ClockJumpingWhenReady;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaInfo\PrefixWorkHold;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;
use Tests\Support\ToolPaths;

/**
 * The read pool against a PHP script standing in for mediainfo. The script prints its
 * arguments as JSON, and the folder a path is under picks another answer: it hangs for 30 s,
 * as a read on a share that stopped answering does, prints nothing, fails, prints 2 MB, or one
 * of the shapes {@see STAND_IN} lists.
 */
final class MediaInfoReadPoolTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The stand-in. `/silent/` leaves a `<name>.started` mark and hangs, `/gated/` answers once
     * `<name>.go` exists, `/timed/<ms>-<name>` sleeps that long and logs when it ran, `/pid/`
     * records its process id and hangs, and `/tree/` starts a child of its own before it hangs.
     * `__RECORDS__` is the folder it logs to, and every mark is renamed into place whole.
     */
    private const string STAND_IN = <<<'PHP'
        <?php
        $path = $argv[count($argv) - 1];
        $records = '__RECORDS__';
        $name = basename($path);
        $mark = static function (string $file, string $content = ''): void {
            file_put_contents($file . '.tmp', $content);
            rename($file . '.tmp', $file);
        };
        if (str_contains($path, '/silent/')) {
            $mark($records . '/' . $name . '.started');
            sleep(30);
            exit(0);
        }
        if (str_contains($path, '/empty/')) {
            exit(0);
        }
        if (str_contains($path, '/broken/')) {
            exit(3);
        }
        if (str_contains($path, '/garbage/')) {
            echo "mediainfo: this is not JSON {\n";
            exit(0);
        }
        if (str_contains($path, '/padded/')) {
            echo "\r\n  {\"media\":{\"@ref\":\"padded\"}}  \r\n\n";
            exit(0);
        }
        if (str_contains($path, '/unicode/')) {
            echo '{"media":{"@ref":"x","Title":"Amélie 日本語 ✓"}}';
            exit(0);
        }
        if (str_contains($path, '/partial/')) {
            echo '{"media":{"@ref":';
            fflush(STDOUT);
            $mark($records . '/' . $name . '.started');
            sleep(30);
            exit(0);
        }
        if (str_contains($path, '/pid/')) {
            $mark($records . '/' . $name . '.pid', (string) getmypid());
            sleep(30);
            exit(0);
        }
        if (str_contains($path, '/tree/')) {
            $childPid = $records . '/grandchild.pid';
            $child = proc_open(
                [PHP_BINARY, '-r', 'file_put_contents($argv[1] . ".tmp", (string) getmypid()); rename($argv[1] . ".tmp", $argv[1]); sleep(30);', '--', $childPid],
                [],
                $pipes,
                null,
                null,
                ['bypass_shell' => true],
            );
            for ($tries = 0; $tries < 500 && !is_file($childPid); $tries++) {
                usleep(10000);
            }
            $mark($records . '/stand-in.pid', (string) getmypid());
            sleep(30);
            exit(0);
        }
        if (str_contains($path, '/gated/')) {
            for ($tries = 0; $tries < 3000 && !is_file($records . '/' . $name . '.go'); $tries++) {
                usleep(10000);
            }
        }
        $stdin = null;
        if (str_contains($path, '/stdin/')) {
            $stdin = stream_get_contents(STDIN);
        }
        if (str_contains($path, '/chatty/')) {
            fwrite(STDERR, str_repeat("mediainfo: a warning on the error output\n", 30000));
        }
        if (str_contains($path, '/timed/')) {
            $began = microtime(true);
            usleep(1000 * (int) $name);
            file_put_contents($records . '/timed.log', sprintf("%s %.6f %.6f\n", $name, $began, microtime(true)), FILE_APPEND | LOCK_EX);
        }
        if (str_contains($path, '/endless/')) {
            while (true) {
                echo str_repeat('x', 65536);
            }
        }
        if (str_contains($path, '/toomuch/')) {
            echo str_repeat('x', 9 * 1024 * 1024);
            exit(0);
        }
        $padding = str_contains($path, '/big/') ? str_repeat('x', 2 * 1024 * 1024) : '';
        echo json_encode(['media' => ['@ref' => $path], 'args' => array_slice($argv, 1), 'padding' => $padding, 'stdin' => $stdin]), "\n";
        PHP;

    /**
     * How long a killed Windows child may take to close the files it held. The pool waits 2 s
     * for each process it ends, and a loaded machine took longer on 2026-11-22.
     */
    private const int CHILD_EXIT_PATIENCE_SECONDS = 60;

    private string $directory;

    private string $script;

    private string $records;

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('read-pool');
        $this->records = $this->directory . '/records';
        mkdir($this->records);
        $this->script = $this->directory . '/fake-mediainfo.php';
        file_put_contents($this->script, str_replace('__RECORDS__', addslashes($this->records), self::STAND_IN));
    }

    /**
     * On Windows, waits for each file a killed child still holds before the trait's leak check
     * runs. The script and an output file stay listed until the child, or a child it started
     * with its handles, has exited, and a delete before then does not take.
     */
    protected function tearDown(): void
    {
        if (HostPlatform::current() === HostPlatform::Windows) {
            self::removeOnceReleased($this->directory, hrtime(true) + self::CHILD_EXIT_PATIENCE_SECONDS * 1_000_000_000);
        }
    }

    public function testEachFileComesBackRefreshedWithItsJsonAndTheParseSpeedItWasReadAt(): void
    {
        $paths = [];
        for ($id = 1; $id <= 6; $id++) {
            $paths[$id] = '/films/' . $id . '.mkv';
        }

        [$payloads] = $this->runPool($paths, 3, parseSpeed: MediaInfoParseSpeed::Fast);

        self::assertSame(array_keys($paths), array_keys($payloads));
        foreach ($payloads as $id => $payload) {
            self::assertSame('refreshed', $payload['status']);
            self::assertSame($paths[$id], $payload['filePath']);
            self::assertSame([$id * 10, $id * 100], [$payload['sourceSize'], $payload['sourceMtime']]);
            self::assertSame('0', $payload['parseSpeed']);
            $json = json_decode(Cast::toString($payload['mediainfoJson']), true);
            self::assertIsArray($json);
            self::assertSame(['--Output=JSON', '--ParseSpeed=0', $paths[$id]], $json['args']);
        }
    }

    /** A pipe that is not drained while the child writes would hang it at the pipe's buffer. */
    public function testAnOutputLargerThanAPipeBufferArrivesWhole(): void
    {
        [$payloads] = $this->runPool([1 => '/big/a.mkv', 2 => '/big/b.mkv'], 2);

        foreach ($payloads as $payload) {
            self::assertSame('refreshed', $payload['status']);
            self::assertGreaterThan(2 * 1024 * 1024, strlen(Cast::toString($payload['mediainfoJson'])));
        }
    }

    /** The output-file shape Windows uses reads whole outputs and leaves none of its files behind. */
    public function testTheOutputFileShapeReadsEveryOutputAndLeavesNoFile(): void
    {
        [$payloads] = $this->runPool([1 => '/films/a.mkv', 2 => '/big/b.mkv', 3 => '/empty/c.mkv'], 2, platform: HostPlatform::Windows);

        self::assertSame(['refreshed', 'refreshed', 'failed'], array_column($payloads, 'status'));
        self::assertGreaterThan(2 * 1024 * 1024, strlen(Cast::toString($payloads[2]['mediainfoJson'])));
        self::assertSame([], glob($this->directory . '/temp/mediainfo-read-*') ?: []);
    }

    public function testAnEmptyOutputAndANonZeroExitFailTheRead(): void
    {
        [$payloads] = $this->runPool([1 => '/empty/a.mkv', 2 => '/broken/b.mkv'], 2);

        self::assertSame('failed', $payloads[1]['status']);
        self::assertSame('MediaInfo produced empty output, exit=0.', $payloads[1]['error']);
        self::assertSame('failed', $payloads[2]['status']);
        self::assertSame('MediaInfo produced empty output, exit=3.', $payloads[2]['error']);
    }

    /**
     * A read past its deadline is ended and its file comes back unreadable, with the stats the
     * read began from. The clock passes the deadline once the hung read has started, and stands
     * still while the good read runs, however long a loaded machine takes to start it.
     */
    public function testAReadPastItsDeadlineIsEndedAndItsFileIsUnreadable(): void
    {
        $clock = $this->clockJumpingOnceStarted(['/silent/a.mkv'], MediaInfoReadPool::deadlineSeconds(1) + 1.0);

        [$payloads, $seconds] = $this->runPool([1 => '/silent/a.mkv', 2 => '/films/b.mkv'], 1, clock: $clock);

        self::assertSame('unreadable', $payloads[1]['status']);
        self::assertSame('MediaInfo timed out after 45 s', $payloads[1]['error']);
        self::assertSame([10, 100], [$payloads[1]['sourceSize'], $payloads[1]['sourceMtime']]);
        self::assertSame('refreshed', $payloads[2]['status']);
        self::assertLessThan(15.0, $seconds, 'the hung read was ended, not waited out');
    }

    /** A held file is never started, and comes back as held. */
    /** @return iterable<string, array{HostPlatform, string}> */
    public static function readsThatWriteTooMuch(): iterable
    {
        yield 'without end, to a pipe' => [HostPlatform::Linux, '/lib/endless/a.mkv'];
        yield 'without end, to a file' => [HostPlatform::Windows, '/lib/endless/a.mkv'];
        yield 'and ends, to a pipe' => [HostPlatform::Linux, '/lib/toomuch/a.mkv'];
        yield 'and ends, to a file' => [HostPlatform::Windows, '/lib/toomuch/a.mkv'];
    }

    /** The answer describes nothing, so the caller asks ffprobe and keeps no verdict of its own. */
    #[DataProvider('readsThatWriteTooMuch')]
    public function testAReadThatWritesTooMuchIsEndedAndDescribesNothing(HostPlatform $platform, string $path): void
    {
        if (!$platform->isWindows() && HostPlatform::current()->isWindows()) {
            self::markTestSkipped('A Windows pipe cannot be read without waiting.');
        }
        [$payloads, $seconds] = $this->runPool([1 => $path], 1, platform: $platform);

        self::assertSame('refreshed', $payloads[1]['status']);
        self::assertSame(MediaInfoReadCommand::NOTHING_READ, $payloads[1]['mediainfoJson']);
        self::assertLessThan(40.0, $seconds);
        self::assertSame([], glob($this->directory . '/temp/*'));
    }

    public function testAFileThatNamesOthersIsNotGivenToMediaInfoOnWindows(): void
    {
        $path = $this->directory . '/playlist.mkv';
        file_put_contents($path, "#EXTM3U\nsegment.ts\n");
        $commands = new MediaInfoReadCommand(
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured([]),
            $this->config(MediaInfoParseSpeed::Standard),
            CommandLine::fromPrefix(PhpCliCommand::prefix())->with($this->script),
            HostPlatform::Windows,
        );
        $payloads = [];
        $run = $this->pool($commands, platform: HostPlatform::Windows)->run([$this->item(1, $path)], 1, function (array $given) use (&$payloads): void {
            $payloads = [...$payloads, ...$given];
        });

        self::assertTrue($run->isSuccess());
        self::assertSame([MediaInfoReadCommand::NOTHING_READ], array_column($payloads, 'mediainfoJson'));
        self::assertSame([], glob($this->records . '/*'));
    }

    /** Looking into a file that is not given to mediainfo takes time, and the reads beside it go on. */
    public function testARunningReadIsLookedAtBetweenTwoFilesThatAreNotGivenToMediaInfo(): void
    {
        $items = [$this->item(1, '/gated/1.mkv')];
        foreach ([2, 3, 4] as $id) {
            $path = $this->directory . '/' . $id . '.mkv';
            file_put_contents($path, "#EXTM3U\nsegment.ts\n");
            $items[] = $this->item($id, $path);
        }
        $commands = new MediaInfoReadCommand(
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured([]),
            $this->config(MediaInfoParseSpeed::Standard),
            CommandLine::fromPrefix(PhpCliCommand::prefix())->with($this->script),
            HostPlatform::Windows,
        );
        $handOvers = [];
        $records = $this->records;
        $result = $this->pool($commands, platform: HostPlatform::Windows)->run($items, 2, static function (array $batch, int $running) use (&$handOvers, $records): void {
            $handOvers[] = [array_column($batch, 'mediaFileId'), $running];
            touch($records . '/1.mkv.go');
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[2], 1], $handOvers[0]);
        $ids = array_merge(...array_column($handOvers, 0));
        sort($ids);
        self::assertSame([1, 2, 3, 4], $ids);
    }

    public function testAFileTheHoldCoversIsNotStarted(): void
    {
        $hold = new PrefixWorkHold();
        $hold->holdUnder('/silent/');

        [$payloads, $seconds] = $this->runPool([1 => '/films/a.mkv', 2 => '/silent/b.mkv', 3 => '/films/c.mkv'], 1, $hold);

        self::assertSame(['refreshed', 'held', 'refreshed'], array_column($payloads, 'status'));
        self::assertLessThan(15.0, $seconds);
    }

    /**
     * A hold that grows while a read waits on a file it now covers ends that read without
     * waiting. Its file comes back held, a queued file it covers is not started, and the rest
     * are read, each once.
     */
    public function testAReadOfAFileTheHoldComesToCoverIsEndedAndTheOtherFilesRead(): void
    {
        $hold = new PrefixWorkHold();
        $onPayload = static function (array $payload) use ($hold): void {
            if ($payload['mediaFileId'] === 1) {
                $hold->holdUnder('/silent/');
            }
        };

        [$payloads, $seconds] = $this->runPool(
            [1 => '/films/a.mkv', 2 => '/silent/b.mkv', 3 => '/films/c.mkv', 4 => '/silent/d.mkv'],
            1,
            $hold,
            $onPayload,
        );

        // One at a time, so file 2 is running when file 1's payload grows the hold.
        self::assertSame(['refreshed', 'held', 'refreshed', 'held'], array_column($payloads, 'status'));
        self::assertLessThan(15.0, $seconds);
    }

    /**
     * A read that has not answered within a patience is handed to the quiet hook, which can
     * grow the hold and so end it. The clock passes the patience once the hung read has started,
     * and stands still while the good read runs, so a slow start is never counted as quiet.
     */
    public function testAQuietReadIsHandedToTheHookAndAHoldTheHookGrowsEndsIt(): void
    {
        $hold = new PrefixWorkHold();
        $asked = [];
        $onQuiet = static function (string $filePath) use ($hold, &$asked): void {
            $asked[] = $filePath;
            $hold->holdUnder('/silent/');
        };

        $clock = $this->clockJumpingOnceStarted(['/silent/a.mkv'], SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS + 1.0);

        [$payloads] = $this->runPool([1 => '/silent/a.mkv', 2 => '/films/b.mkv'], 1, $hold, null, $onQuiet, $clock);

        self::assertSame([['held', 'refreshed'], ['/silent/a.mkv']], [array_column($payloads, 'status'), $asked]);
    }

    /** The producer is asked for more files until it answers nothing, and not after that. */
    public function testTheProducerTopsUpTheQueueUntilItAnswersNothing(): void
    {
        $batches = [[$this->item(3, '/films/c.mkv')], [$this->item(4, '/films/d.mkv'), $this->item(5, '/films/e.mkv')], []];
        $asks = 0;
        $more = static function () use (&$batches, &$asks): array {
            $asks++;

            return array_shift($batches) ?? [];
        };

        [$payloads] = $this->runPool([1 => '/films/a.mkv', 2 => '/films/b.mkv'], 2, moreWorkItems: $more);

        self::assertSame([1, 2, 3, 4, 5], array_keys($payloads));
        self::assertSame(3, $asks, 'it is not asked again after it answers nothing');
    }

    /**
     * The producer is asked for the next files while the queue still holds some, a few files at
     * a time, so the files are checked while the ones before them are read and a read that ends
     * starts the next file at once. The pool asked only once its queue was empty, so no read
     * started while each batch was checked. Each ask is told how many files to check, and the
     * queue never holds more than a batch.
     */
    public function testTheProducerIsAskedForTheNextFilesWhileTheQueueStillHoldsSome(): void
    {
        $left = [];
        for ($id = 3; $id <= 40; $id++) {
            $left[] = $this->item($id, '/timed/60-f' . $id . '.mkv');
        }
        $handedOut = 2;
        $delivered = 0;
        /** @var list<array{int, int}> $asks Each ask's files asked for and the files queued or read at that moment. */
        $asks = [];
        $more = static function (int $most = SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH) use (&$left, &$handedOut, &$delivered, &$asks): array {
            $asks[] = [$most, $handedOut - $delivered];
            $files = array_splice($left, 0, $most);
            $handedOut += count($files);

            return $files;
        };

        [$payloads] = $this->runPool(
            [1 => '/timed/60-f1.mkv', 2 => '/timed/60-f2.mkv'],
            2,
            onPayload: static function () use (&$delivered): void {
                $delivered++;
            },
            moreWorkItems: $more,
        );

        self::assertCount(40, $payloads);
        $whileQueued = array_filter($asks, static fn(array $ask): bool => $ask[1] > 2);
        self::assertNotSame([], $whileQueued, 'The producer was asked while files waited in the queue beyond the two being read.');
        self::assertLessThanOrEqual(SettingsRegistry::MEDIAINFO_STAT_ASK_BATCH + 2, max([0, ...array_column($asks, 1)]), 'The queue holds no more than a batch.');
        self::assertLessThanOrEqual(SettingsRegistry::MEDIAINFO_STAT_TOP_UP_FILES, max([0, ...array_column($asks, 0)]), 'Each ask is for a few files.');
    }

    /** A missing mediainfo fails the run before anything starts, and the caller counts the files. */
    public function testAMissingMediaInfoFailsTheRunBeforeAnyReadStarts(): void
    {
        $commands = new MediaInfoReadCommand(
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured(['mediainfo' => __DIR__ . '/no-such-directory/mediainfo']),
            $this->config(MediaInfoParseSpeed::Standard),
        );
        $handed = 0;

        $result = $this->pool($commands)->run([$this->item(1, '/films/a.mkv')], 2, static function () use (&$handed): void {
            $handed++;
        });

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('MediaInfo', $result->getMessage());
        self::assertSame(0, $handed);
    }

    public function testTheDeadlineGrowsWithConcurrencyBetweenTheBaseAndTheCeiling(): void
    {
        self::assertSame(
            [45, 45, 48, 60, 60],
            array_map(MediaInfoReadPool::deadlineSeconds(...), [1, 3, 4, 5, 32]),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function storedPaths(): iterable
    {
        yield 'spaces and brackets' => ['/films/A Film [1080p] (2019)/A Film {edition-Director}.mkv'];
        yield 'shell operators' => ['/films/It\'s $(echo) `x` & y; z | w > v.mkv'];
        yield 'Windows command characters' => ['/films/100% ^caret! %PATH% (a,b).mkv'];
        yield 'non-ASCII' => ['/films/Amélie 日本語 Ærø ✓.mkv'];
    }

    /**
     * Each layer between the scan and mediainfo, the shell that closes descriptors on Linux
     * and the command line Windows parses, is a place a path can be torn or run. Real
     * filenames in a library carry all of these.
     */
    #[DataProvider('storedPaths')]
    public function testAPathArrivesAtMediaInfoExactlyAsStored(string $path): void
    {
        [$payloads] = $this->runPool([1 => $path], 1);

        self::assertSame('refreshed', $payloads[1]['status']);
        $json = json_decode(Cast::toString($payloads[1]['mediainfoJson']), true);
        self::assertIsArray($json);
        self::assertSame(['--Output=JSON', $path], $json['args']);
    }

    /** What mediainfo writes reaches the caller byte for byte, accents and other scripts included. */
    public function testNonAsciiOutputArrivesByteForByte(): void
    {
        [$payloads] = $this->runPool([1 => '/unicode/a.mkv'], 1);

        self::assertSame('{"media":{"@ref":"x","Title":"Amélie 日本語 ✓"}}', $payloads[1]['mediainfoJson']);
    }

    /** The line breaks and spaces around the JSON are not part of it. */
    public function testTheOutputIsTrimmedOfTheWhitespaceAroundIt(): void
    {
        [$payloads] = $this->runPool([1 => '/padded/a.mkv'], 1);

        self::assertSame('{"media":{"@ref":"padded"}}', $payloads[1]['mediainfoJson']);
    }

    /**
     * The pool hands over what mediainfo printed without judging it. Whether it is JSON with
     * a media section is the service's question, which it answers with the ffprobe fallback.
     */
    public function testOutputThatIsNotJsonIsHandedOverAsPrinted(): void
    {
        [$payloads] = $this->runPool([1 => '/garbage/a.mkv'], 1);

        self::assertSame('refreshed', $payloads[1]['status']);
        self::assertSame('mediainfo: this is not JSON {', $payloads[1]['mediainfoJson']);
    }

    /** The Detailed MediaInfo setting is read as each read starts, so a change reaches the reads started after it. */
    public function testASpeedChangedDuringARunReachesTheReadsStartedAfterIt(): void
    {
        $modes = [DetailedMediaInfoMode::Automatic->value, DetailedMediaInfoMode::DuringTheScan->value];
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(static function () use (&$modes): string {
            return array_shift($modes) ?? DetailedMediaInfoMode::DuringTheScan->value;
        });

        [$payloads] = $this->runPool([1 => '/films/a.mkv', 2 => '/films/b.mkv'], 1, config: $config);

        self::assertSame(['0', '0.5'], array_column($payloads, 'parseSpeed'));
        $args = array_map(static fn(array $payload): mixed => self::printed($payload)['args'] ?? null, $payloads);
        self::assertSame([1 => ['--Output=JSON', '--ParseSpeed=0', '/films/a.mkv'], 2 => ['--Output=JSON', '/films/b.mkv']], $args);
    }

    /**
     * A run given a speed reads every file at it, whatever the Detailed MediaInfo setting says,
     * which is how Read Detailed MediaInfo reads many files at once in detail.
     */
    public function testARunGivenASpeedReadsEveryFileAtItWhateverTheSettingSays(): void
    {
        [$payloads] = $this->runPool([1 => '/films/a.mkv', 2 => '/films/b.mkv', 3 => '/films/c.mkv'], 2, parseSpeed: MediaInfoParseSpeed::Fast, runSpeed: MediaInfoParseSpeed::detailed());

        self::assertSame(['0.5', '0.5', '0.5'], array_values(array_column($payloads, 'parseSpeed')));
        $args = array_map(static fn(array $payload): mixed => self::printed($payload)['args'] ?? null, $payloads);
        self::assertSame([1 => ['--Output=JSON', '/films/a.mkv'], 2 => ['--Output=JSON', '/films/b.mkv'], 3 => ['--Output=JSON', '/films/c.mkv']], $args);
    }

    /** A read that fails takes nothing from the reads that ran beside it. */
    public function testAFailedReadLeavesTheReadsBesideItRefreshed(): void
    {
        [$payloads] = $this->runPool(
            [1 => '/films/a.mkv', 2 => '/empty/b.mkv', 3 => '/films/c.mkv', 4 => '/broken/d.mkv', 5 => '/films/e.mkv'],
            3,
        );

        self::assertSame(['refreshed', 'failed', 'refreshed', 'failed', 'refreshed'], array_column($payloads, 'status'));
        foreach ([1 => '/films/a.mkv', 3 => '/films/c.mkv', 5 => '/films/e.mkv'] as $id => $path) {
            self::assertSame(['--Output=JSON', $path], self::printed($payloads[$id])['args'] ?? null);
        }
    }

    /** @return iterable<string, array{int}> */
    public static function hungPositions(): iterable
    {
        yield 'first' => [1];
        yield 'middle' => [3];
        yield 'last' => [5];
    }

    /**
     * A read past its deadline is charged to its own file, wherever it was queued, and the
     * files read beside it keep their answers. The clock stands still until the hung read has
     * started and every other file has answered, and then passes the deadline.
     */
    #[DataProvider('hungPositions')]
    public function testATimedOutReadIsChargedToItsOwnFileWhereverItIsQueued(int $hung): void
    {
        $paths = [];
        for ($id = 1; $id <= 5; $id++) {
            $paths[$id] = ($id === $hung ? '/silent/' : '/films/') . $id . '.mkv';
        }
        $answered = 0;
        $onPayload = static function () use (&$answered): void {
            $answered++;
        };
        $clock = $this->clockJumpingOnceStarted(
            [$paths[$hung]],
            MediaInfoReadPool::deadlineSeconds(3) + 1.0,
            static function () use (&$answered): bool {
                return $answered === 4;
            },
        );

        [$payloads] = $this->runPool($paths, 3, onPayload: $onPayload, clock: $clock);

        foreach ($payloads as $id => $payload) {
            self::assertSame($id === $hung ? 'unreadable' : 'refreshed', $payload['status'], 'file ' . $id);
            self::assertSame($paths[$id], $payload['filePath']);
        }
    }

    /**
     * What a read wrote before its deadline ended it is not an answer, and is not stored as one.
     * The clock passes the deadline once the read has written its first bytes.
     */
    public function testAReadPastItsDeadlineIsUnreadableEvenWhenItHadWrittenOutput(): void
    {
        $clock = $this->clockJumpingOnceStarted(['/partial/a.mkv'], MediaInfoReadPool::deadlineSeconds(1) + 1.0);

        [$payloads] = $this->runPool([1 => '/partial/a.mkv'], 1, clock: $clock);

        self::assertSame('unreadable', $payloads[1]['status']);
        self::assertArrayNotHasKey('mediainfoJson', $payloads[1]);
    }

    /** @return iterable<string, array{int}> */
    public static function outsideEnds(): iterable
    {
        yield 'killed, as by the OOM killer' => [9];
        yield 'terminated by another hand' => [15];
    }

    /**
     * A read ended from outside before its deadline is a failure of this run, read again by
     * the next scan, and not the file's unreadable verdict. The quiet hook ends it once it has
     * recorded its process id. Windows has no signals, so there `taskkill` ends it and it exits
     * 1. The clock passes the patience once the process id is recorded, and never the deadline.
     */
    #[DataProvider('outsideEnds')]
    public function testAReadEndedFromOutsideBeforeItsDeadlineFailsRatherThanTimingOut(int $signal): void
    {
        $pidFile = $this->records . '/a.mkv.pid';
        $onQuiet = static function () use ($pidFile, $signal): void {
            if (!is_file($pidFile)) {
                return;
            }
            $pid = (int) file_get_contents($pidFile);
            if (PHP_OS_FAMILY === 'Windows') {
                exec('taskkill /F /PID ' . $pid . ' >NUL 2>&1');
            } elseif (function_exists('posix_kill')) {
                posix_kill($pid, $signal);
            } else {
                exec('kill -' . $signal . ' ' . $pid);
            }
        };

        $clock = new ClockJumpingWhenReady(
            static fn(): bool => is_file($pidFile),
            SettingsRegistry::PATH_ANSWER_PATIENCE_SECONDS + 1.0,
        );

        [$payloads] = $this->runPool([1 => '/pid/a.mkv'], 1, onQuiet: $onQuiet, clock: $clock);

        self::assertSame('failed', $payloads[1]['status']);
        $expected = PHP_OS_FAMILY === 'Windows'
            ? 'MediaInfo produced empty output, exit=1.'
            : 'MediaInfo was ended by signal ' . $signal . ' after ';
        self::assertStringStartsWith($expected, Cast::toString($payloads[1]['error']));
    }

    /**
     * A read that does not end at its deadline is ended without waiting it out, and nothing
     * it is made of outlives the run. On Linux the stand-in ignores TERM, so KILL follows
     * after the grace. On Windows it has started a child of its own, and the whole tree ends.
     * The clock passes the deadline once the stand-in has recorded its process id, and then
     * runs in real time, so the grace is 5 s.
     */
    public function testAReadThatOutlivesItsDeadlineIsEndedProcessAndAll(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $program = null;
            $path = '/tree/a.mkv';
            $pidFiles = [$this->records . '/stand-in.pid', $this->records . '/grandchild.pid'];
        } else {
            $pidFiles = [$this->records . '/stand-in.pid'];
            $program = CommandLine::create('sh')->with('-c', 'echo $$ > "$0"; trap "" TERM; exec sleep 30', $pidFiles[0]);
            $path = '/films/a.mkv';
        }

        $clock = new ClockJumpingWhenReady(
            static fn(): bool => is_file($pidFiles[0]),
            MediaInfoReadPool::deadlineSeconds(1) + 1.0,
            runsOn: true,
        );

        [$payloads, $seconds] = $this->runPool([1 => $path], 1, clock: $clock, program: $program);

        self::assertSame('unreadable', $payloads[1]['status']);
        self::assertLessThan(20.0, $seconds, 'the read was ended, not waited out');
        foreach ($pidFiles as $pidFile) {
            self::assertFileExists($pidFile);
            $pid = (int) file_get_contents($pidFile);
            self::assertFalse(ProcessUtils::isAlive($pid), basename($pidFile) . ' ' . $pid . ' outlived the run');
        }
    }

    /** A read's input is the null device, so one that reads it sees nothing rather than waiting on the scan's. */
    public function testAReadThatReadsItsInputSeesItEmpty(): void
    {
        [$payloads] = $this->runPool([1 => '/stdin/a.mkv'], 1);

        self::assertSame('refreshed', $payloads[1]['status']);
        self::assertSame('', self::printed($payloads[1])['stdin'] ?? null);
    }

    /**
     * A read's error output is the null device, so warnings neither reach the JSON nor fill a
     * pipe nobody reads, which would hang the read.
     */
    public function testWhatAReadWritesToItsErrorOutputNeitherBlocksItNorReachesTheJson(): void
    {
        [$payloads, $seconds] = $this->runPool([1 => '/chatty/a.mkv'], 1);

        self::assertSame('refreshed', $payloads[1]['status']);
        self::assertStringNotContainsString('warning', Cast::toString($payloads[1]['mediainfoJson']));
        self::assertIsArray(json_decode(Cast::toString($payloads[1]['mediainfoJson']), true));
        self::assertLessThan(15.0, $seconds);
    }

    /** A run with nothing to read hands nothing over and asks the producer once. */
    public function testARunWithNothingToReadHandsNothingOver(): void
    {
        $handed = 0;
        $asks = 0;

        $result = $this->pool($this->standInCommands())->run(
            [],
            4,
            static function () use (&$handed): void {
                $handed++;
            },
            static function () use (&$asks): array {
                $asks++;

                return [];
            },
        );

        self::assertSame([true, 0, 0, 1], [$result->isSuccess(), $result->getValue(), $handed, $asks]);
    }

    /**
     * Reads run side by side, and never more at once than the concurrency. Each takes a second,
     * so even a loaded machine starts a second read while the first runs.
     */
    public function testReadsRunSideBySideUpToTheConcurrencyAndNoFurther(): void
    {
        $paths = [];
        for ($id = 1; $id <= 6; $id++) {
            $paths[$id] = '/timed/1000-' . $id . '.mkv';
        }

        $this->runPool($paths, 3);

        $most = $this->mostAtOnce();
        self::assertLessThanOrEqual(3, $most);
        self::assertGreaterThanOrEqual(2, $most);
    }

    /**
     * A run with a pace starts at the pace's number of reads, not at the ceiling the processor
     * allows, because nothing is measured yet.
     */
    public function testARunWithAPaceStartsAtThePacesNumberAndNotAtTheCeiling(): void
    {
        $paths = [];
        for ($id = 1; $id <= 8; $id++) {
            $paths[$id] = '/timed/700-' . $id . '.mkv';
        }
        $pace = new MediaInfoReadPace(8, false);

        [$payloads] = $this->runPool($paths, 8, pace: $pace);

        self::assertCount(8, $payloads);
        self::assertSame(SettingsRegistry::MEDIAINFO_READS_AUTO_START, $this->mostAtOnce());
    }

    /**
     * The pool tells the pace what finished, so the pace ends its steps and moves, and the
     * reads never pass the ceiling. The clock moves a tenth of a second ahead for each read that
     * has ended, on top of the real time, so a step's seconds pass with its reads on a machine of
     * any speed. A clock that ran faster than real time, as one 20 times as fast did, took the
     * read deadline and the stall time down with it, to a few real seconds, so a read that a busy
     * machine started late was ended as unreadable.
     */
    public function testThePoolFeedsThePaceWhichMovesWithinItsCeiling(): void
    {
        $paths = [];
        for ($id = 1; $id <= 150; $id++) {
            $paths[$id] = '/timed/20-' . $id . '.mkv';
        }
        $pace = new MediaInfoReadPace(3, ProcessReadBytes::isAvailable());
        $real = new SystemMonotonicClock();
        // A read of the log while a stand-in appends to it is refused on Windows, and the clock
        // then keeps the count it read last, so it never goes back.
        $fast = new class ($real, $this->records . '/timed.log') implements MonotonicClock {
            private int $ended = 0;

            public function __construct(private readonly MonotonicClock $real, private readonly string $log) {}

            public function now(): float
            {
                $lines = is_file($this->log) ? @file($this->log, FILE_SKIP_EMPTY_LINES) : false;
                if ($lines !== false) {
                    $this->ended = max($this->ended, count($lines));
                }

                return $this->real->now() + $this->ended / 10;
            }
        };
        $logger = new SpyLogger();

        [$payloads] = $this->runPool($paths, 3, clock: $fast, pace: $pace, logger: $logger);

        self::assertCount(150, $payloads);
        self::assertSame(array_fill(0, 150, 'refreshed'), array_values(array_column($payloads, 'status')));
        self::assertLessThanOrEqual(3, $this->mostAtOnce());
        self::assertNotSame([], array_filter(
            $logger->messagesAt(LogLevel::Verbose),
            static fn(string $line): bool => str_contains($line, 'Automatic measured'),
        ), 'The pace ended at least one step.');
    }

    /** A concurrency below one still reads, one file at a time. */
    public function testAConcurrencyBelowOneReadsOneFileAtATime(): void
    {
        [$payloads] = $this->runPool([1 => '/timed/200-1.mkv', 2 => '/timed/200-2.mkv', 3 => '/timed/200-3.mkv'], 0);

        self::assertSame(['refreshed', 'refreshed', 'refreshed'], array_column($payloads, 'status'));
        self::assertSame(1, $this->mostAtOnce());
    }

    /** Each hand-over carries how many reads are still running, and the last one none. */
    public function testEachHandOverCarriesTheNumberOfReadsStillRunning(): void
    {
        $items = [$this->item(1, '/films/1.mkv'), $this->item(2, '/gated/2.mkv'), $this->item(3, '/gated/3.mkv')];
        $handOvers = [];
        $records = $this->records;

        // The gated reads answer only once the first hand-over has let them.
        $result = $this->pool($this->standInCommands())->run($items, 3, static function (array $batch, int $running) use (&$handOvers, $records): void {
            $handOvers[] = [array_column($batch, 'mediaFileId'), $running];
            touch($records . '/2.mkv.go');
            touch($records . '/3.mkv.go');
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[1], 2], $handOvers[0]);
        self::assertSame(0, $handOvers[count($handOvers) - 1][1]);
        $ids = array_merge(...array_column($handOvers, 0));
        sort($ids);
        self::assertSame([1, 2, 3], $ids);
    }

    /**
     * The pool starts the next read before it hands over the answers that came back, because the
     * caller writes each answer and a write waits while a lane writes. With one read at a time the
     * hand-over of the first file finds the second file's read running, so the read slot does not
     * stand empty for the write.
     */
    public function testTheNextReadStartsBeforeTheAnswersAreHandedOver(): void
    {
        $items = [$this->item(1, '/films/1.mkv'), $this->item(2, '/films/2.mkv')];
        $runningAtHandOver = [];

        $result = $this->pool($this->standInCommands())->run($items, 1, static function (array $batch, int $running) use (&$runningAtHandOver): void {
            foreach ($batch as $payload) {
                $runningAtHandOver[Cast::toInt($payload['mediaFileId'] ?? 0)] = $running;
            }
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([1 => 1, 2 => 0], $runningAtHandOver);
    }

    /** @return iterable<string, array{array<int, string>, list<string>, bool}> */
    public static function windowsEndings(): iterable
    {
        yield 'past its deadline' => [[1 => '/silent/a.mkv'], ['unreadable'], false];
        yield 'held while running' => [[1 => '/films/a.mkv', 2 => '/silent/b.mkv'], ['refreshed', 'held'], true];
        yield 'failed' => [[1 => '/broken/a.mkv'], ['failed'], false];
    }

    /**
     * Windows output files never outlive their read, however it ended. A file left behind on
     * each timeout would fill the temp directory over a scan of a share that keeps stalling.
     * The clock passes the deadline once a hung read has started, and a held one never starts.
     *
     * @param array<int, string> $paths
     * @param list<string> $statuses
     */
    #[DataProvider('windowsEndings')]
    public function testTheWindowsOutputFileIsRemovedHoweverTheReadEnds(array $paths, array $statuses, bool $holdAfterFirst): void
    {
        $hold = new PrefixWorkHold();
        $onPayload = $holdAfterFirst
            ? static function (array $payload) use ($hold): void {
                if ($payload['mediaFileId'] === 1) {
                    $hold->holdUnder('/silent/');
                }
            }
        : null;

        $silent = array_values(array_filter($paths, static fn(string $path): bool => str_contains($path, '/silent/')));
        $clock = $this->clockJumpingOnceStarted($silent, MediaInfoReadPool::deadlineSeconds(1) + 1.0);

        [$payloads] = $this->runPool($paths, 1, $hold, $onPayload, clock: $clock, platform: HostPlatform::Windows);

        self::assertSame($statuses, array_column($payloads, 'status'));
        self::assertSame([], glob($this->directory . '/temp/mediainfo-read-*') ?: []);
    }

    /**
     * A caller whose consumer throws, as the service's parallel run does before it falls back
     * to reading one file at a time, leaves no read running behind it.
     */
    public function testAConsumerThatThrowsEndsEveryRunningReadBeforeTheErrorLeavesTheRun(): void
    {
        $items = [$this->item(1, '/timed/3000-1.mkv'), $this->item(2, '/pid/b.mkv')];
        $consumer = self::createStub(\Countable::class);
        $consumer->method('count')->willThrowException(new \RuntimeException('the consumer gave up'));
        $this->expectExceptionMessage('the consumer gave up');

        try {
            $result = $this->pool($this->standInCommands())->run($items, 2, static function () use ($consumer): void {
                $consumer->count();
            });
            self::fail('The run kept the error and returned ' . ($result->isSuccess() ? 'a success.' : 'a failure: ' . $result->getMessage()));
        } finally {
            // Checked while the error is on its way out, once the run has let it go.
            $pidFile = $this->records . '/b.mkv.pid';
            self::assertFileExists($pidFile, 'the hanging read had started');
            $pid = (int) file_get_contents($pidFile);
            self::assertFalse(ProcessUtils::isAlive($pid), 'read ' . $pid . ' outlived the run');
        }
    }

    /**
     * @param array<int, string> $paths
     * @param (\Closure(array<string, mixed>): void)|null $onPayload
     * @param (\Closure(string): void)|null $onQuiet
     * @param (callable(): array<int, array<string, mixed>>)|null $moreWorkItems
     * @return array{array<int, array<string, mixed>>, float}
     */
    private function runPool(
        array $paths,
        int $concurrency,
        ?PrefixWorkHold $hold = null,
        ?\Closure $onPayload = null,
        ?\Closure $onQuiet = null,
        ?MonotonicClock $clock = null,
        MediaInfoParseSpeed $parseSpeed = MediaInfoParseSpeed::Standard,
        ?HostPlatform $platform = null,
        ?callable $moreWorkItems = null,
        ?Config $config = null,
        ?CommandLine $program = null,
        ?MediaInfoReadPace $pace = null,
        ?SpyLogger $logger = null,
        ?MediaInfoParseSpeed $runSpeed = null,
    ): array {
        $commands = $this->standInCommands($config ?? $this->config($parseSpeed), $program);
        $items = [];
        foreach ($paths as $id => $path) {
            $items[] = $this->item($id, $path);
        }
        $payloads = [];
        $started = hrtime(true);

        $result = $this->pool($commands, $clock, $platform, $logger)->run(
            $items,
            $concurrency,
            static function (array $batch) use (&$payloads, $onPayload): void {
                foreach ($batch as $payload) {
                    $id = Cast::toInt($payload['mediaFileId'] ?? 0);
                    self::assertArrayNotHasKey($id, $payloads, 'Each file has one payload.');
                    $payloads[$id] = $payload;
                    if ($onPayload !== null) {
                        $onPayload($payload);
                    }
                }
            },
            $moreWorkItems,
            $hold,
            $onQuiet,
            $pace,
            $runSpeed,
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(count($payloads), $result->getValue());
        ksort($payloads);

        return [$payloads, (hrtime(true) - $started) / 1e9];
    }

    /** The read command over the stand-in, or over `$program` when one is given. */
    private function standInCommands(?Config $config = null, ?CommandLine $program = null): MediaInfoReadCommand
    {
        return new MediaInfoReadCommand(
            ToolPaths::offPath(),
            ToolAvailabilityFactory::configured([]),
            $config ?? $this->config(MediaInfoParseSpeed::Standard),
            $program ?? CommandLine::fromPrefix(PhpCliCommand::prefix())->with($this->script),
        );
    }

    /**
     * What the stand-in printed for a payload, decoded.
     *
     * @param array<string, mixed> $payload
     * @return array<array-key, mixed>
     */
    private static function printed(array $payload): array
    {
        $json = json_decode(Cast::toString($payload['mediainfoJson'] ?? ''), true);
        self::assertIsArray($json);

        return $json;
    }

    /** The most `/timed/` reads that were running at one moment, from the stand-in's log. */
    private function mostAtOnce(): int
    {
        $events = [];
        foreach (file($this->records . '/timed.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            [, $began, $ended] = explode(' ', $line);
            $events[] = [(float) $began, 1];
            $events[] = [(float) $ended, -1];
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

    private function pool(MediaInfoReadCommand $commands, ?MonotonicClock $clock = null, ?HostPlatform $platform = null, ?SpyLogger $logger = null): MediaInfoReadPool
    {
        $tempPaths = self::createStub(TempPathProvider::class);
        $tempDirectory = $this->directory . '/temp';
        if (!is_dir($tempDirectory)) {
            mkdir($tempDirectory);
        }
        $tempPaths->method('getProcessTempDir')->willReturn($tempDirectory);

        return new MediaInfoReadPool($clock ?? new SystemMonotonicClock(), $logger ?? new SpyLogger(), $commands, $tempPaths, $platform);
    }

    private function config(MediaInfoParseSpeed $parseSpeed): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturn(($parseSpeed === MediaInfoParseSpeed::Standard ? DetailedMediaInfoMode::DuringTheScan : DetailedMediaInfoMode::Automatic)->value);

        return $config;
    }

    /** @return array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int} */
    private function item(int $id, string $path): array
    {
        return ['mediaFileId' => $id, 'filePath' => $path, 'sourceSize' => $id * 10, 'sourceMtime' => $id * 100];
    }

    /**
     * A clock that stands still until each read of `$paths` has left its `<name>.started` mark
     * and `$also` holds, and then reads `$seconds` later. Until then no deadline or patience
     * passes for any read.
     *
     * @param list<string> $paths
     * @param (\Closure(): bool)|null $also
     */
    private function clockJumpingOnceStarted(array $paths, float $seconds, ?\Closure $also = null): ClockJumpingWhenReady
    {
        $marks = array_map(fn(string $path): string => $this->records . '/' . basename($path) . '.started', $paths);

        return new ClockJumpingWhenReady(
            static function () use ($marks, $also): bool {
                foreach ($marks as $mark) {
                    if (!is_file($mark)) {
                        return false;
                    }
                }

                return $also === null || $also();
            },
            $seconds,
        );
    }

    /**
     * Deletes every file under `$folder` and waits, until `$deadline` in `hrtime()`
     * nanoseconds, for each to leave its folder listing. A file deleted while a process holds
     * it stays listed, and `unlink()` answers true all the same.
     */
    private static function removeOnceReleased(string $folder, int $deadline): void
    {
        foreach (scandir($folder) ?: [] as $name) {
            $path = $folder . '/' . $name;
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (is_dir($path)) {
                self::removeOnceReleased($path, $deadline);
                continue;
            }
            while (in_array($name, scandir($folder) ?: [], true) && hrtime(true) < $deadline) {
                @unlink($path);
                usleep(50_000);
            }
        }
    }
}
