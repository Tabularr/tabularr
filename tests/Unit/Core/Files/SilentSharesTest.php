<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DiskOps;
use App\Core\Files\SilentShares;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record every thread and process reads of a share another found silent, which keeps the
 * mark, its watch and the watch's question across threads.
 */
final class SilentSharesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private float $now = 1_000.0;

    /** @var array<int, string> When each live pid's process started, as this host reads it. */
    private array $starts = [];

    protected function setUp(): void
    {
        $this->starts = [(int) getmypid() => 'self', 42 => 'started-42'];
    }

    private function records(string $directory): SilentShares
    {
        return new SilentShares(
            $directory,
            fn(): float => $this->now,
            static fn(int $pid): bool => $pid === 42,
            fn(int $pid): ?string => $this->starts[$pid] ?? null,
        );
    }

    public function testARecordReadsBackWithTheTimeItHasLeft(): void
    {
        $records = $this->records($this->createTemporaryDirectory('tabularr-silent-shares') . '/records');
        self::assertNull($records->read('//nas/media'));

        $records->write('//nas/media', 300.0, 42, [DiskOps::STAT, '//nas/media/a.mkv']);
        $this->now += 100.0;

        self::assertSame(['left' => 200.0, 'watch' => 42, 'started' => 'started-42', 'question' => [DiskOps::STAT, '//nas/media/a.mkv']], $records->read('//nas/media'));
        self::assertNull($records->read('//nas/other'));
        self::assertSame(['//nas/media'], array_keys($records->all()));
    }

    public function testAClearedRecordIsGone(): void
    {
        $records = $this->records($this->createTemporaryDirectory('tabularr-silent-shares'));
        $records->write('/mnt/share1', 300.0, 0, [DiskOps::READ, '/mnt/share1/a.srt', 512]);
        self::assertSame([DiskOps::READ, '/mnt/share1/a.srt', 512], $records->read('/mnt/share1')['question'] ?? null);

        $records->clear('/mnt/share1');
        $records->clear('/mnt/share1');

        self::assertNull($records->read('/mnt/share1'));
        self::assertSame([], $records->all());
    }

    /** A record that cannot be read as one is no record, so each process keeps its own marks. */
    public function testAnUnreadableRecordIsNone(): void
    {
        $directory = $this->createTemporaryDirectory('tabularr-silent-shares');
        $records = $this->records($directory);
        file_put_contents($directory . '/' . sha1('//nas/media') . '.json', '{"root":"//nas/media","until":');
        file_put_contents($directory . '/' . sha1('//nas/other') . '.json', '{"root":"//nas/media","until":2000,"watch":0,"question":["stat","x"]}');

        self::assertNull($records->read('//nas/media'));
        self::assertNull($records->read('//nas/other'), 'A record names the share its file is named for.');
        self::assertSame([], $records->all());
    }

    public function testOnlyALiveProcessWatches(): void
    {
        $records = $this->records($this->createTemporaryDirectory('tabularr-silent-shares'));

        self::assertTrue($records->watching(42, 'started-42'));
        self::assertFalse($records->watching(43, 'started-43'));
        self::assertFalse($records->watching(0), 'A record with no watch names none.');
    }

    /**
     * A record outlives its watch when the server restarts, and the pid can go to another
     * process. That process started at another time, so it is not the watch.
     */
    public function testAProcessThatTookTheWatchsPidLaterDoesNotWatch(): void
    {
        $directory = $this->createTemporaryDirectory('tabularr-silent-shares');
        $records = $this->records($directory);
        $records->write('//nas/media', 300.0, 42, [DiskOps::STAT, '//nas/media/a.mkv']);
        $record = $records->read('//nas/media');
        self::assertNotNull($record);

        $this->starts[42] = 'started-later';

        self::assertFalse($records->watching($record['watch'], $record['started']));
        self::assertFalse($records->watching(42), 'A record with no start, as an older build wrote, is not trusted where starts can be read.');
        $records->write('//nas/media', 300.0, 42, [DiskOps::STAT, '//nas/media/a.mkv'], $record['started']);
        self::assertSame('started-42', $records->read('//nas/media')['started'] ?? null, 'A renewal keeps the start it read.');
    }

    /** A host that cannot read when a process started trusts the pid. */
    public function testAHostThatCannotReadStartsTrustsThePid(): void
    {
        $records = new SilentShares($this->createTemporaryDirectory('tabularr-silent-shares'), null, static fn(int $pid): bool => $pid === 42, static fn(int $pid): ?string => null);
        $records->write('//nas/media', 300.0, 42, [DiskOps::STAT, '//nas/media/a.mkv']);

        self::assertSame('', $records->read('//nas/media')['started'] ?? null);
        self::assertTrue($records->watching(42));
    }

    /** A host that cannot tell whether a pid runs says so. */
    public function testAHostThatCannotTellSaysSo(): void
    {
        $records = new SilentShares($this->createTemporaryDirectory('tabularr-silent-shares'), null, static fn(int $pid): ?bool => null, static fn(int $pid): ?string => null);

        self::assertNull($records->watching(42));
        self::assertFalse($records->watching(0));
    }

    /** The pid check this host makes by default sees this process and not a pid no process has. */
    public function testTheDefaultCheckSeesThisProcess(): void
    {
        $records = new SilentShares($this->createTemporaryDirectory('tabularr-silent-shares'));
        $started = ProcessUtils::startMarkOf((int) getmypid());

        self::assertTrue($records->watching((int) getmypid(), $started ?? ''));
        self::assertFalse($records->watching(PHP_INT_MAX >> 33));
        if ($started !== null) {
            self::assertFalse($records->watching((int) getmypid(), $started . '-other'), 'Another start is another process.');
        }
    }

    public function testARecordOfAPathThatIsNotUtf8KeepsItsBytes(): void
    {
        $records = $this->records($this->createTemporaryDirectory('tabularr-silent-shares') . '/records');

        $records->write("/mnt/\xE9", 300.0, 42, [DiskOps::STAT, "/mnt/\xE9/Film \xE8.mkv"]);

        self::assertSame([DiskOps::STAT, "/mnt/\xE9/Film \xE8.mkv"], $records->read("/mnt/\xE9")['question'] ?? null);
    }
}
