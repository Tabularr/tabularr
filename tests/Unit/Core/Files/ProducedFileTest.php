<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\ProducedFile;
use App\Core\Models\LogLevel;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A temp output that is gone, empty, or locked is an answer, and never a PHP diagnostic. */
final class ProducedFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAMissingAnEmptyAndAFolderPathHoldNothing(): void
    {
        $dir = $this->createTemporaryDirectory('produced');
        file_put_contents($dir . '/empty', '');
        file_put_contents($dir . '/full', 'x');

        self::assertSame('Nothing.', ProducedFile::problem($dir . '/missing', 'Nothing.'));
        self::assertSame('Nothing.', ProducedFile::problem($dir . '/empty', 'Nothing.'));
        self::assertSame('Nothing.', ProducedFile::problem($dir, 'Nothing.'));
        self::assertNull(ProducedFile::problem($dir . '/full', 'Nothing.'));
    }

    public function testADeletedAndAnAbsentFileAreBothGone(): void
    {
        $path = $this->createTemporaryDirectory('produced') . '/temp';
        file_put_contents($path, 'x');

        self::assertTrue(ProducedFile::delete($path)->isSuccess());
        self::assertFileDoesNotExist($path);
        self::assertTrue(ProducedFile::delete($path)->isSuccess());
    }

    /** A folder stands for a locked file, because no account deletes one as a file. */
    public function testAFileThatStaysIsAWarningWithTheReason(): void
    {
        $path = $this->createTemporaryDirectory('produced') . '/temp';
        mkdir($path);

        $deleted = ProducedFile::delete($path);

        self::assertTrue($deleted->isFailure());
        self::assertSame(LogLevel::Warning, $deleted->getLogLevel());
        self::assertStringStartsWith("A temporary file could not be deleted\n" . PathNormalizer::forDisplay($path) . ': ', $deleted->getMessage());
        self::assertStringNotContainsString('unlink(', $deleted->getMessage());
    }
}
