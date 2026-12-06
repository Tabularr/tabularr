<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupArchive;
use App\Core\Utils\GzipFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A backup is compressed under a working name and renamed into place, and the plain copy is
 * removed only once the archive is whole, so no step of a compression leaves the backup without
 * a whole copy, even when a second compression of the same file runs beside it.
 */
final class BackupArchiveTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $folder = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = $this->createTemporaryDirectory('backup-archive');
    }

    public function testACompressionReplacesThePlainCopyWithAWholeArchive(): void
    {
        $plain = $this->plainBackup();
        $content = (string) file_get_contents($plain);

        $kept = BackupArchive::compress($plain, new SpyLogger());

        self::assertSame($plain . GzipFile::SUFFIX, $kept);
        self::assertFileDoesNotExist($plain);
        self::assertSame($content, gzdecode((string) file_get_contents($kept)));
    }

    /**
     * Two processes can compress the same backup at once, as two runs of the update's command
     * that start one after the other do with the copy taken before the update. The first to end
     * puts its archive in place and removes the plain copy, so the second finds no plain copy to
     * remove, and its archive is the backup then, not a second copy to throw away.
     */
    public function testACompressionWhosePlainCopyAnotherCompressionRemovedKeepsItsArchive(): void
    {
        $plain = $this->plainBackup();
        $content = (string) file_get_contents($plain);
        $other = null;
        $logger = new SpyLogger();

        $kept = BackupArchive::compress($plain, $logger, static function () use (&$other, $plain, $logger): void {
            // The other compression runs to its end while this one is still reading.
            $other ??= BackupArchive::compress($plain, $logger);
        });

        self::assertSame($plain . GzipFile::SUFFIX, $other);
        self::assertSame($plain . GzipFile::SUFFIX, $kept);
        self::assertFileExists($kept, 'The backup must keep a whole copy.');
        self::assertSame($content, gzdecode((string) file_get_contents($kept)));
        self::assertSame([], glob($this->folder . '/*' . BackupArchive::SCRATCH_SUFFIX) ?: []);
    }

    private function plainBackup(): string
    {
        $plain = $this->folder . '/pre_update_0.1.0_v296_20261205-120000.db';
        // Several reads long, so the second compression ends while the first still reads.
        $bytes = '';
        for ($i = 0; $i < 40000; $i++) {
            $bytes .= sprintf("%08d /media/Shows/Show %d/Season 01/Episode %d.mkv\n", $i, $i % 97, $i);
        }
        file_put_contents($plain, $bytes);

        return $plain;
    }
}
