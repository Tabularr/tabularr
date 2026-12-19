<?php

declare(strict_types=1);

namespace Tests\Unit\Backup\Recovery;

use App\Backup\Recovery\BackgroundRestore;
use App\Backup\Recovery\BackgroundRestoreKind;
use App\Backup\Recovery\RestoreStep;
use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The record of a restore that runs in the background starts one restore at a time, tells the
 * page how far the copy is, and turns a restore whose process died into a failure the page shows.
 */
final class BackgroundRestoreTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('background-restore');
    }

    public function testASecondClaimWhileOneRunsStartsNothing(): void
    {
        $record = BackgroundRestore::in($this->dir);

        self::assertTrue($record->claim(BackgroundRestoreKind::Offer, 'backup.db', 400));
        self::assertFalse($record->claim(BackgroundRestoreKind::Offer, 'backup.db', 400), 'The process of the first has not taken its lock yet, and the first still runs.');
        $held = $record->holdForRun();
        self::assertIsResource($held);
        self::assertNull($record->holdForRun(), 'A second restore process ends at once.');
        self::assertNotNull($record->running());
        flock($held, LOCK_UN);
        fclose($held);
    }

    public function testTheCopyTellsHowFarItIs(): void
    {
        $record = BackgroundRestore::in($this->dir);
        $record->claim(BackgroundRestoreKind::Recovery, 'backup.db', 400);
        $staging = $this->dir . '/tabularr.db.restore-1.tmp';
        file_put_contents($staging, str_repeat('x', 100));

        $record->step(RestoreStep::Copy, $staging);
        self::assertSame(25.0, $record->read()?->copiedPercent());

        $record->step(RestoreStep::Check, $staging);
        self::assertNull($record->read()?->copiedPercent(), 'The check has no measure of how far it is.');
    }

    public function testARestoreWhoseProcessDiedIsAFailure(): void
    {
        $record = BackgroundRestore::in($this->dir);
        $record->claim(BackgroundRestoreKind::Offer, 'backup.db', 400);
        $stale = json_decode((string) file_get_contents($this->dir . '/' . BackgroundRestore::FILE_NAME), true);
        self::assertIsArray($stale);
        $stale['startedAt'] = time() - SettingsRegistry::BACKGROUND_RESTORE_START_WINDOW_SECONDS - 1;
        file_put_contents($this->dir . '/' . BackgroundRestore::FILE_NAME, (string) json_encode($stale));

        self::assertNull($record->running());
        $failed = $record->read();
        self::assertNotNull($failed);
        self::assertTrue($failed->failed());
        self::assertStringStartsWith('The restore stopped without a word', $failed->error);
        self::assertTrue($record->claim(BackgroundRestoreKind::Offer, 'backup.db', 400), 'A failed restore can be started again.');
    }

    /**
     * A process that took its first step and ended without a word, as a killed one does, is gone
     * at once, because only a restore whose process has not started yet waits for it.
     */
    public function testARestoreWhoseProcessStartedAndDiedIsAFailureAtOnce(): void
    {
        $record = BackgroundRestore::in($this->dir);
        $record->claim(BackgroundRestoreKind::Offer, 'backup.db', 400);
        $held = $record->holdForRun();
        self::assertIsResource($held);
        $record->step(RestoreStep::Copy, $this->dir . '/tabularr.db.restore-1.tmp');
        self::assertNotNull($record->running(), 'The restore runs while its process holds the lock.');

        flock($held, LOCK_UN);
        fclose($held);

        self::assertNull($record->running());
        self::assertTrue($record->read()?->failed());
    }
}
