<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Config\SettingsRegistry;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\GzipFile;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FailsReads;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class GzipFileTest extends TestCase
{
    use FailsReads;
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('gzipfile');
    }

    public function testCompressWritesRealGzipAndLeavesTheSourceInPlace(): void
    {
        $source = $this->write('payload.bin', str_repeat('library bytes ', 5000));
        $target = $this->dir . '/payload.bin.gz';

        self::assertTrue(GzipFile::compress($source, $target, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));

        // Deleting the source is caller policy, never this class's.
        self::assertFileExists($source);
        self::assertFileExists($target);
        // Readable by anything that speaks gzip, not just by decompress() below.
        self::assertSame(
            (string) file_get_contents($source),
            (string) file_get_contents('compress.zlib://' . $target),
        );
        self::assertLessThan((int) filesize($source), (int) filesize($target));
    }

    /**
     * On POSIX the archive and the expansion take the source's mode. A read-only source is
     * 0444 on every platform, so this reads the copied mode on any development machine.
     */
    public function testOnPosixTheWrittenFileTakesTheSourcesMode(): void
    {
        $source = $this->write('backup.db', str_repeat('backup bytes ', 500));
        chmod($source, 0444);
        $archive = $this->dir . '/backup.db.gz';
        $expanded = $this->dir . '/expanded.db';

        try {
            self::assertTrue(GzipFile::compress($source, $archive, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL, HostPlatform::Linux));
            self::assertSame(0444, fileperms($archive) & 0777);
            self::assertTrue(GzipFile::decompress($archive, $expanded, HostPlatform::Linux));
            self::assertSame(0444, fileperms($expanded) & 0777);
        } finally {
            foreach ([$source, $archive, $expanded] as $file) {
                if (is_file($file)) {
                    chmod($file, 0666);
                }
            }
        }
    }

    public function testOnWindowsTheWrittenFileKeepsTheModeItWasCreatedWith(): void
    {
        $source = $this->write('backup.db', str_repeat('backup bytes ', 500));
        chmod($source, 0444);
        $archive = $this->dir . '/backup.db.gz';

        try {
            self::assertTrue(GzipFile::compress($source, $archive, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL, HostPlatform::Windows));
            self::assertNotSame(0444, fileperms($archive) & 0777);
        } finally {
            chmod($source, 0666);
        }
    }

    /**
     * A round trip over a payload larger than the chunk size, so the streaming loop runs
     * more than once in both directions. The single-chunk case would pass even if the
     * loop were broken.
     */
    public function testRoundTripIsByteIdenticalAcrossManyChunks(): void
    {
        $bytes = random_bytes(SettingsRegistry::ARCHIVE_CHUNK_BYTES * 3 + 1234);
        $source = $this->write('big.bin', $bytes);
        $archive = $this->dir . '/big.bin.gz';
        $restored = $this->dir . '/big.restored.bin';

        self::assertTrue(GzipFile::compress($source, $archive, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));
        self::assertTrue(GzipFile::decompress($archive, $restored));

        self::assertSame($bytes, (string) file_get_contents($restored));
        // The archive survives being read. A backup is still a backup after a restore.
        self::assertFileExists($archive);
    }

    public function testCompressRefusesAnExistingTargetAndLeavesItUntouched(): void
    {
        $source = $this->write('payload.bin', 'fresh');
        $target = $this->write('payload.bin.gz', 'an earlier archive');

        self::assertFalse(GzipFile::compress($source, $target, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));
        self::assertSame('an earlier archive', (string) file_get_contents($target));
    }

    public function testCompressReportsFailureForAMissingSource(): void
    {
        self::assertFalse(GzipFile::compress(
            $this->dir . '/not-here.bin',
            $this->dir . '/not-here.bin.gz',
            SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL,
        ));
        self::assertFileDoesNotExist($this->dir . '/not-here.bin.gz');
    }

    /**
     * The magic-number gate. zlib's read side passes non-gzip bytes through verbatim, so
     * without it a corrupt or plain-file "archive" would inflate to itself and a restore
     * would happily write those bytes over the live database.
     */
    public function testDecompressRefusesAFileThatIsNotGzipped(): void
    {
        $notAnArchive = $this->write('plain.db.gz', 'SQLite format 3' . "\0" . 'and the rest');
        $target = $this->dir . '/out.db';

        self::assertFalse(GzipFile::decompress($notAnArchive, $target));
        self::assertFileDoesNotExist($target, 'a rejected inflate must not leave output behind');
    }

    public function testDecompressRefusesTruncatedGzipAndRemovesItsPartialOutput(): void
    {
        $source = $this->write('payload.bin', str_repeat('recoverable? ', 20000));
        $archive = $this->dir . '/payload.bin.gz';
        self::assertTrue(GzipFile::compress($source, $archive, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));

        // Cut the deflate stream in half: the header still parses, so this gets past the
        // magic check and fails mid-inflate. The case that must not leave a half-written
        // database lying around claiming to be a restore source.
        $whole = (string) file_get_contents($archive);
        file_put_contents($archive, substr($whole, 0, intdiv(strlen($whole), 2)));

        $target = $this->dir . '/out.bin';
        self::assertFalse(GzipFile::decompress($archive, $target));
        self::assertFileDoesNotExist($target);
    }

    public function testDecompressStopsAtItsLimitAndRemovesWhatItWrote(): void
    {
        $source = $this->dir . '/large.bin';
        file_put_contents($source, str_repeat("\0", 4_000_000));
        self::assertTrue(GzipFile::compress($source, $source . '.gz', 6));

        self::assertFalse(GzipFile::decompress($source . '.gz', $this->dir . '/out.bin', maxBytes: 3_999_999, pastLimit: $pastLimit));
        self::assertTrue($pastLimit);
        self::assertFileDoesNotExist($this->dir . '/out.bin');

        self::assertTrue(GzipFile::decompress($source . '.gz', $this->dir . '/out.bin', maxBytes: 4_000_000, pastLimit: $pastLimit));
        self::assertFalse($pastLimit);
        self::assertFileEquals($source, $this->dir . '/out.bin');

        self::assertFalse(GzipFile::decompress($source, $this->dir . '/not.bin', maxBytes: 1, pastLimit: $pastLimit));
        self::assertFalse($pastLimit, 'A file that is no archive is not past the limit.');
    }

    /** A target that takes only part of a write is a full disk, which the caller is told apart from a bad archive. */
    public function testDecompressSaysWhenTheTargetRefusedAWrite(): void
    {
        $source = $this->write('payload.bin', str_repeat('database page ', 20000));
        self::assertTrue(GzipFile::compress($source, $source . '.gz', 6));
        stream_wrapper_register('half', \Tests\Support\Files\HalfWritingStream::class);
        \Tests\Support\Files\HalfWritingStream::$isFull = true;
        try {
            self::assertFalse(@GzipFile::decompress($source . '.gz', 'half://' . $this->dir . '/out.bin', writeRefused: $writeRefused));
        } finally {
            \Tests\Support\Files\HalfWritingStream::$isFull = false;
            stream_wrapper_unregister('half');
        }
        self::assertTrue($writeRefused);

        $cut = $this->dir . '/cut.bin.gz';
        file_put_contents($cut, substr((string) file_get_contents($source . '.gz'), 0, 200));
        self::assertFalse(GzipFile::decompress($cut, $this->dir . '/cut.bin', writeRefused: $writeRefused));
        self::assertFalse($writeRefused, 'A cut archive is no full disk.');
        self::assertSame(strlen(str_repeat('database page ', 20000)), GzipFile::inflatedSize($source . '.gz'));
    }

    public function testDecompressRefusesAnExistingTarget(): void
    {
        $source = $this->write('payload.bin', 'content');
        $archive = $this->dir . '/payload.bin.gz';
        self::assertTrue(GzipFile::compress($source, $archive, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));

        $target = $this->write('out.bin', 'do not clobber me');
        self::assertFalse(GzipFile::decompress($archive, $target));
        self::assertSame('do not clobber me', (string) file_get_contents($target));
    }

    public function testAnEmptySourceRoundTrips(): void
    {
        $source = $this->write('empty.bin', '');
        $archive = $this->dir . '/empty.bin.gz';
        $restored = $this->dir . '/empty.restored.bin';

        self::assertTrue(GzipFile::compress($source, $archive, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));
        self::assertTrue(GzipFile::decompress($archive, $restored));
        self::assertSame('', (string) file_get_contents($restored));
    }

    private function write(string $name, string $contents): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $contents);

        return $path;
    }

    /** A read that fails ends the copy, and the part of it that was written goes. */
    public function testCompressReportsAReadThatFails(): void
    {
        $source = $this->dir . '/locked.db';
        $this->failReads($source);

        $compressed = GzipFile::compress($source, $this->dir . '/locked.db.gz', SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL);
        $expanded = GzipFile::decompress($source, $this->dir . '/expanded.db');
        $this->letReadsThrough();

        self::assertFalse($compressed);
        self::assertFalse($expanded);
        self::assertFileDoesNotExist($this->dir . '/locked.db.gz');
        self::assertFileDoesNotExist($this->dir . '/expanded.db');
    }
}
