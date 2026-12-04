<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Scanner\UnreadableFileRecord;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record that keeps a file a scan cannot stat to one warning until it changes. It runs against
 * the attached runtime schema, because the table a fresh install creates is half of what it proves.
 */
final class UnreadableFileRecordTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private ?MainDatabase $mainDatabase = null;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('unreadable-files');
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), $this->tempDir);
        $attached = $runtime->ensureAttached($this->mainDatabase()->getDb());
        self::assertTrue($attached->isSuccess(), 'runtime.db must attach: ' . $attached->getMessage());
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** The first report of a state is news, the same state again is not, and a change is. */
    public function testAStateIsNewsOnceAndAgainOnlyWhenItChanges(): void
    {
        $record = $this->record();

        self::assertSame(
            [true, false, true, false],
            [
                $record->remember('/media/Show/link.mkv', 'link:1:a')->getValue(),
                $record->remember('/media/Show/link.mkv', 'link:1:a')->getValue(),
                $record->remember('/media/Show/link.mkv', 'link:2:b')->getValue(),
                $record->remember('/media/Show/link.mkv', 'link:2:b')->getValue(),
            ],
        );
    }

    /**
     * A scan of a folder forgets the rows under it that it did not report, so a fixed link
     * warns again when it breaks again, and leaves the rows of folders it did not walk.
     */
    public function testAScanForgetsOnlyTheUnreportedRowsUnderTheFoldersItWalked(): void
    {
        $record = $this->record();
        foreach (['/media/Show/fixed.mkv', '/media/Show/still.mkv', '/media/Other/elsewhere.mkv'] as $path) {
            self::assertTrue($record->remember($path, 's')->getValue());
        }

        $forgotten = $record->forgetUnreported(['/media/Show'], ['/media/Show/still.mkv']);

        self::assertSame(1, $forgotten->getValue());
        self::assertSame(
            [true, false, false],
            [
                $record->remember('/media/Show/fixed.mkv', 's')->getValue(),
                $record->remember('/media/Show/still.mkv', 's')->getValue(),
                $record->remember('/media/Other/elsewhere.mkv', 's')->getValue(),
            ],
        );
    }

    /** A run that walked no folder, such as one scoped to files, forgets nothing. */
    public function testARunWithNoWalkedFolderForgetsNothing(): void
    {
        $record = $this->record();
        self::assertTrue($record->remember('/media/Show/link.mkv', 's')->getValue());

        self::assertSame(0, $record->forgetUnreported([], [])->getValue());
        self::assertFalse($record->remember('/media/Show/link.mkv', 's')->getValue());
    }

    /** A dangling link's signature names its target, and pointing it elsewhere changes it. */
    public function testADanglingLinksSignatureChangesWhenItIsPointedElsewhere(): void
    {
        $link = $this->tempDir . '/dangling.mkv';
        if (!@symlink($this->tempDir . '/no-such-target.mkv', $link)) {
            self::markTestSkipped('This account cannot create a symbolic link here; the lab runs this on Linux.');
        }
        $first = UnreadableFileRecord::signatureOf($link);
        unlink($link);
        symlink($this->tempDir . '/another-missing-target.mkv', $link);
        $second = UnreadableFileRecord::signatureOf($link);

        self::assertStringContainsString('no-such-target.mkv', $first);
        self::assertNotSame($first, $second);
        self::assertSame('gone', UnreadableFileRecord::signatureOf($this->tempDir . '/never-there.mkv'));
    }

    private function record(): UnreadableFileRecord
    {
        return new UnreadableFileRecord(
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
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }
}
