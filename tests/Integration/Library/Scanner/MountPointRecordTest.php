<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Scanner\MountPointRecord;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record of mounts a scan saw inside a library path. It runs against the attached runtime
 * schema, because the table a fresh install creates is half of what it proves.
 */
final class MountPointRecordTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('mount-points');
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        $attached = $runtime->ensureAttached($this->mainDatabase()->getDb());
        self::assertTrue($attached->isSuccess(), 'runtime.db must attach: ' . $attached->getMessage());
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** A new mount is added, a changed one rewritten, and one already recorded writes nothing. */
    public function testOnlyANewOrChangedMountIsWritten(): void
    {
        $record = $this->record();
        self::assertSame(2, $record->recordSeen([
            '/media/films/Hand Film (2000)' => ['nfs4', 'nas:/a'],
            '/media/films/Unit Film (2001)' => ['nfs4', 'nas:/b'],
        ])->getValue());

        $written = $record->recordSeen([
            '/media/films/Hand Film (2000)' => ['nfs4', 'nas:/a'],
            '/media/films/Unit Film (2001)' => ['cifs', '//nas/b'],
        ]);

        self::assertSame(1, $written->getValue());
        self::assertSame(['/media/films/Hand Film (2000)', '/media/films/Unit Film (2001)'], $record->points()->getValue());
    }

    /** A scan that saw no mount keeps every recorded one, because an unmounted share is what the record is for. */
    public function testAScanThatSawNoMountKeepsTheRecord(): void
    {
        $record = $this->record();
        self::assertSame(1, $record->recordSeen(['/media/films/Hand Film (2000)' => ['nfs4', 'nas:/a']])->getValue());

        self::assertSame(0, $record->recordSeen([])->getValue());
        self::assertSame(['/media/films/Hand Film (2000)'], $record->points()->getValue());
    }

    private function record(): MountPointRecord
    {
        return new MountPointRecord(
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
