<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Process\ProcessIdentity;
use App\Library\Scanner\ScanWalkRecord;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The library path a worker's walk is in, as the background runner reads it. */
final class ScanWalkRecordTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('scan-walk-record') . '/' . ScanWalkRecord::DIRECTORY;
    }

    public function testTheRunnerReadsThePathTheWalkEnteredUntilTheWalkLeaves(): void
    {
        $walker = $this->walker(4242, 'start-a');
        $runner = new ScanWalkRecord($this->directory);

        $walker->enter('/mnt/nfs');
        self::assertSame('/mnt/nfs', $runner->libraryPathOf(4242, 'start-a'));

        $walker->enter('/mnt/smb');
        self::assertSame('/mnt/smb', $runner->libraryPathOf(4242, 'start-a'));

        $walker->leave();
        self::assertNull($runner->libraryPathOf(4242, 'start-a'));
    }

    /** A record a dead worker left is not read for the new process that was given its pid. */
    public function testARecordOfAnotherProcessWithTheSamePidIsNotRead(): void
    {
        $this->walker(4242, 'start-a')->enter('/mnt/nfs');

        self::assertNull((new ScanWalkRecord($this->directory))->libraryPathOf(4242, 'start-b'));
    }

    /** A host that cannot tell a start reads the record by its pid alone. */
    public function testAnUnknownStartReadsTheRecordByItsPid(): void
    {
        $this->walker(4242, 'start-a')->enter('/mnt/nfs');

        self::assertSame('/mnt/nfs', (new ScanWalkRecord($this->directory))->libraryPathOf(4242, ''));
    }

    public function testAWorkerWithNoPidOrNoRecordWalksNothing(): void
    {
        $runner = new ScanWalkRecord($this->directory);

        self::assertNull($runner->libraryPathOf(0, ''));
        self::assertNull($runner->libraryPathOf(4243, 'start-a'));
    }

    /** One write for each library path, however many folders the walk opens under it. */
    public function testEnteringThePathAgainWritesNothing(): void
    {
        $walker = $this->walker(4242, 'start-a');
        $walker->enter('/mnt/nfs');
        unlink($this->directory . '/4242.json');

        $walker->enter('/mnt/nfs');

        self::assertFileDoesNotExist($this->directory . '/4242.json');
    }

    private function walker(int $pid, string $start): ScanWalkRecord
    {
        return new ScanWalkRecord($this->directory, static fn(): ProcessIdentity => new ProcessIdentity($pid, $start));
    }
}
