<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Watch;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Watch\WatchPathMeasure;
use App\Library\Watch\WatchPathState;
use App\Library\Watch\WatchScopeRecord;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record of the watcher's last fill. It runs against the attached runtime schema, because
 * the table a fresh install creates is half of what it proves.
 */
final class WatchScopeRecordTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('watch-scope-record');
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        $attached = $runtime->ensureAttached($this->mainDatabase()->getDb());
        self::assertTrue($attached->isSuccess(), 'runtime.db must attach: ' . $attached->getMessage());
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** A fill's rows read back with their state, count and limit. */
    public function testAFillReadsBack(): void
    {
        $record = $this->record();

        self::assertTrue($record->record([
            self::measure('/media/films', WatchPathState::Watched, 120),
            self::measure('/media/series', WatchPathState::LimitReached, 9000, false),
        ], ['/media/films', '/media/series'])->isSuccess());

        $rows = $record->read()->getValue();
        self::assertSame(['/media/films', '/media/series'], array_keys($rows));
        self::assertSame(WatchPathState::LimitReached, $rows['/media/series']->state);
        self::assertSame(9000, $rows['/media/series']->directories);
        self::assertFalse($rows['/media/series']->complete);
        self::assertSame(8192, $rows['/media/series']->limit);
    }

    /** A path the next fill leaves out keeps its count as Off, and a path no library holds goes. */
    public function testALaterFillTurnsUnmeasuredPathsOffAndForgetsRemovedOnes(): void
    {
        $record = $this->record();
        self::assertTrue($record->record([
            self::measure('/media/films', WatchPathState::Watched, 120),
            self::measure('/media/series', WatchPathState::Watched, 300),
            self::measure('/media/music', WatchPathState::Watched, 40),
        ], ['/media/films', '/media/series', '/media/music'])->isSuccess());

        self::assertTrue($record->record(
            [self::measure('/media/films', WatchPathState::Watched, 121)],
            ['/media/films', '/media/series'],
        )->isSuccess());

        $rows = $record->read()->getValue();
        self::assertSame(['/media/films', '/media/series'], array_keys($rows));
        self::assertSame(121, $rows['/media/films']->directories);
        self::assertSame(WatchPathState::Off, $rows['/media/series']->state);
        self::assertSame(300, $rows['/media/series']->directories);
    }

    /** The readers match rows to configured paths in normalized form. */
    public function testRowsAreKeyedByNormalizedPathForReaders(): void
    {
        $record = $this->record();
        self::assertTrue($record->record([self::measure('/media/films/', WatchPathState::Watched, 5)], ['/media/films/'])->isSuccess());

        $byPath = WatchScopeRecord::byNormalizedPath($record->read()->getValue());

        self::assertSame(['/media/films'], array_keys($byPath));
    }

    private static function measure(string $path, WatchPathState $state, int $directories, bool $complete = true): WatchPathMeasure
    {
        return new WatchPathMeasure($path, $state, $directories, $complete, 8192, '2026-11-13 12:00:00');
    }

    private function record(): WatchScopeRecord
    {
        return new WatchScopeRecord(
            $this->mainDatabase(),
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        $this->mainDatabase = new MainDatabase(new SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }
}
