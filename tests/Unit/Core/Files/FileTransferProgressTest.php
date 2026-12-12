<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeTempFileRegistry;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Throwable;

/**
 * What a slow copy says while it is happening, and. More importantly. What a fast one
 * does not say.
 *
 *  The throttle is the point. Frequent real-time updates have slowed task processing in
 * this app before, so the engine holds its tongue until a transfer has proved it is going
 * to be slow, and then speaks at most once per interval. A test that only checked "does it
 * report" would pass with a callback fired per 8 MiB chunk, which is the failure mode.
 *
 * A fake clock rather than a wait: the silence window is five seconds and the floor two,
 * and a test that spent seven seconds proving it would be a test nobody runs.
 */
final class FileTransferProgressTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $sourceDir;
    private string $destinationDir;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('progress') . '/progress';
        $this->sourceDir = $root . '/source';
        $this->destinationDir = $root . '/destination';
        mkdir($this->sourceDir, 0777, true);
        mkdir($this->destinationDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ([$this->destinationDir . '/.tmp', $this->destinationDir, $this->sourceDir] as $dir) {
            foreach ((array) glob($dir . '/*') as $file) {
                @unlink((string) $file);
            }
        }
        @rmdir(dirname($this->sourceDir));
    }

    /**
     * Nothing at all for the first {@see SettingsRegistry::TRANSFER_PROGRESS_AFTER_SECONDS},
     * then no more than one report per
     * {@see SettingsRegistry::TRANSFER_PROGRESS_MIN_INTERVAL_SECONDS}.
     */
    public function testTheFirstSecondsAreSilentAndTheRestAreRationed(): void
    {
        $clock = new SteppedClock(1.0);
        $reports = [];

        // 80 MiB at an 8 MiB chunk is ten writes, and the clock advances a second per
        // write. Seconds 1. 4 fall inside the silence window; from second 5 the two-second
        // floor lets through every other one.
        $result = $this->transfer($clock, $reports)->move(
            $this->writeSource(80 * 1024 * 1024),
            $this->destinationDir . '/movie.mkv',
            new TransferOptions(
                progress: static function (int $done, int $total) use (&$reports): void {
                    $reports[] = $done;
                },
                label: 'move-task',
            ),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertCount(3, $reports, 'one at 5s, then 7s and 9s — never one per chunk');
    }

    public function testATransferThatFinishesInsideTheSilenceWindowSaysNothing(): void
    {
        $clock = new SteppedClock(0.1);
        $reports = [];

        $result = $this->transfer($clock, $reports)->move(
            $this->writeSource(24 * 1024 * 1024),
            $this->destinationDir . '/movie.mkv',
            new TransferOptions(
                progress: static function (int $done, int $total) use (&$reports): void {
                    $reports[] = $done;
                },
                label: 'move-task',
            ),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $reports, 'a copy nobody waited for is not worth a single event');
    }

    /**
     * The job log gets quarters, not chunks: three lines leave a long copy legible after
     * the fact, where a line per chunk would bury the rest of the job.
     */
    public function testTheJobLogGetsOneLinePerQuarterAndNotOnePerChunk(): void
    {
        $logger = new RecordingLogger();
        $clock = new SteppedClock(1.0);

        $result = new FileTransfer(
            $this->crossDevice(),
            $clock,
            $logger,
            self::createStub(Config::class),
            new FakeTempFileRegistry(),
            FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            static function ($handle, string $chunk) use ($clock): int|false {
                $clock->tick();
                return fwrite($handle, $chunk);
            },
            static function (int $seconds): void {},
        )->move(
            $this->writeSource(80 * 1024 * 1024),
            $this->destinationDir . '/movie.mkv',
            TransferOptions::labeled('move-task'),
        );

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $quarters = array_values(array_filter(
            $logger->debugLines,
            static fn(string $line): bool => str_contains($line, '% of'),
        ));
        self::assertCount(3, $quarters, 'the 50/75/100 marks — 25% falls inside the silence window');
        self::assertSame('move-task: 50% of ' . $this->sourceDir . '/movie.mkv copied (41943040 of 83886080 bytes).', $quarters[0]);
        self::assertSame('move-task: 75% of ' . $this->sourceDir . '/movie.mkv copied (67108864 of 83886080 bytes).', $quarters[1]);
        self::assertSame('move-task: 100% of ' . $this->sourceDir . '/movie.mkv copied (83886080 of 83886080 bytes).', $quarters[2]);
    }

    //  Helpers

    /** @param list<int> $reports */
    private function transfer(SteppedClock $clock, array &$reports): FileTransfer
    {
        return new FileTransfer(
            $this->crossDevice(),
            $clock,
            self::createStub(LoggerInterface::class),
            self::createStub(Config::class),
            new FakeTempFileRegistry(),
            FixedWritePolicy::readAndWrite(),
            \Tests\Support\FileTransferFactory::inheritedPermissions(),
            new \App\Core\Utils\DirectoryMaker(),
            static function ($handle, string $chunk) use ($clock): int|false {
                // One tick per chunk written: the clock is the thing under test, so it
                // moves with the work rather than with the wall.
                $clock->tick();
                return fwrite($handle, $chunk);
            },
            static function (int $seconds): void {},
        );
    }

    private function crossDevice(): DeviceIdentity
    {
        $identity = self::createStub(DeviceIdentity::class);
        $identity->method('sameDevice')->willReturn(false);

        return $identity;
    }

    private function writeSource(int $bytes): string
    {
        $path = $this->sourceDir . '/movie.mkv';
        $handle = fopen($path, 'wb');
        self::assertNotFalse($handle);
        $block = str_repeat('a', 1024 * 1024);
        for ($written = 0; $written < $bytes; $written += strlen($block)) {
            fwrite($handle, $block);
        }
        fclose($handle);

        return $path;
    }
}

/** A clock that only moves when the copy loop tells it to. */
final class SteppedClock implements \App\Core\Utils\MonotonicClock
{
    private float $now = 1000.0;

    public function __construct(private readonly float $step) {}

    public function now(): float
    {
        return $this->now;
    }

    public function tick(): void
    {
        $this->now += $this->step;
    }
}

/** Keeps the lines rather than the level: this file is about how MANY there are. */
final class RecordingLogger implements LoggerInterface
{
    /** @var list<string> */
    public array $lines = [];

    /** @var list<string> */
    public array $debugLines = [];

    public function echo(string|array $message): void {}

    public function debug(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->debugLines[] = is_array($message) ? implode(' ', $message) : $message;
    }

    public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function info(string|array $message, ?string $category = null, ?string $origin = null): void
    {
        $this->lines[] = is_array($message) ? implode(' ', $message) : $message;
    }

    public function notice(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function warning(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function error(string|array $message, ?string $category = null, ?string $origin = null): void {}

    public function log(
        LogLevel     $level,
        string|array $message,
        ?string      $category = null,
        ?string      $origin = null,
        ?string      $subtype = null,
        ?\App\Core\Logging\EventChain $chain = null,
    ): void {}

    public function logThrowable(Throwable $e, bool $logToMain = true): void {}

    public function detail(string $message, ?string $category = null): void {}
}
