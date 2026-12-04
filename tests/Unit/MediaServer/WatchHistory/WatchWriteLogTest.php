<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\WatchHistory;

use App\Core\Files\PrivateDataFile;
use App\MediaServer\WatchHistory\WatchItem;
use App\MediaServer\WatchHistory\WatchState;
use App\MediaServer\WatchHistory\WatchWriteLog;
use PHPUnit\Framework\TestCase;

/** What the app knows of its own writes after the process that made them is gone. */
final class WatchWriteLogTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/watch-write-log-' . bin2hex(random_bytes(6)) . '.jsonl';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
    }

    public function testAWriteThatEndedIsTheAppsOwnForItsSpanAlone(): void
    {
        $log = $this->log();
        self::assertTrue($log->begin('1', self::item(), 1_000));
        self::assertTrue($log->end('1', self::item(), 1_000, 1_020));

        $read = $this->log();
        self::assertTrue($read->wrote('1', self::item(), 1_000));
        self::assertTrue($read->wrote('1', self::item(), 1_020));
        self::assertFalse($read->wrote('1', self::item(), 1_100), 'A play after it is the person\'s own.');
        self::assertFalse($read->wrote('1', self::item(), 900));
        self::assertFalse($read->wrote('2', self::item(), 1_000), 'Another account did not get it.');
        self::assertFalse($read->wrote('1', self::item('78', 'plex://episode/b'), 1_000));
        self::assertFalse($read->wrote('1', self::item(), null));
    }

    public function testAWriteThatNeverEndedMayHaveGoneOn(): void
    {
        $this->log()->begin('1', self::item(), 1_000);

        self::assertTrue($this->log()->wrote('1', self::item(), 1_300));
        self::assertFalse($this->log()->wrote('1', self::item(), 2_000));
    }

    public function testAnOrderChangeKeepsTheIdAndTwoLibrariesShareTheKey(): void
    {
        $log = $this->log();
        $log->begin('1', self::item(), 1_000);

        self::assertTrue($log->wrote('1', self::item('77', 'plex://episode/b'), 1_000));
        self::assertTrue($log->wrote('1', self::item('99', 'plex://episode/a'), 1_000));
    }

    public function testALineThatWasCutOffIsPassedBy(): void
    {
        $this->log()->begin('1', self::item(), 1_000);
        file_put_contents($this->path, "\n" . '["1","i7', FILE_APPEND);

        self::assertTrue($this->log()->wrote('1', self::item(), 1_000));
        $this->log()->begin('1', self::item(), 9_000);
        self::assertTrue($this->log()->wrote('1', self::item('77', 'plex://episode/b'), 9_000), 'Nor does it take the next line with it.');
    }

    public function testTheFileIsTheAppsAlone(): void
    {
        $this->log()->begin('1', self::item(), 1_000);

        self::assertFileExists($this->path);
        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame(0600, fileperms($this->path) & 0777);
        }
    }

    private function log(): WatchWriteLog
    {
        $log = WatchWriteLog::open($this->path, new PrivateDataFile());
        self::assertTrue($log->isSuccess(), $log->getMessage());

        return $log->getValue();
    }

    private static function item(string $id = '77', string $key = 'plex://episode/a'): WatchItem
    {
        return new WatchItem($id, $key, 'Some Show', 'One', 1, 1, [], new WatchState());
    }
}
