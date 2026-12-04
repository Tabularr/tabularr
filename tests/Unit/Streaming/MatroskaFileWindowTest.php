<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Files\PhpErrorMessage;
use App\Streaming\MatroskaFileWindow;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * MatroskaFileWindow serves reads from one read-ahead buffer.
 */
final class MatroskaFileWindowTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var resource */
    private $writer;

    /** @var list<resource> */
    private array $handles = [];

    protected function tearDown(): void
    {
        foreach ($this->handles as $handle) {
            fclose($handle);
        }
        $this->handles = [];
    }

    public function testReadsInsideTheBufferComeFromIt(): void
    {
        $window = new MatroskaFileWindow($this->open('0123456789abcdef'), 8);

        self::assertSame('23', $window->read(2, 2));
        // The file changes under the window, which only a read outside the buffer sees.
        fwrite($this->writer, 'XXXXXXXXXXXXXXXX');
        fflush($this->writer);
        self::assertSame('4567', $window->read(4, 4));
        self::assertSame('XX', $window->read(10, 2));
    }

    public function testAReadPastTheEndOfTheFileComesBackShort(): void
    {
        $window = new MatroskaFileWindow($this->open('0123456789'), 4);

        self::assertSame('89', $window->read(8, 4));
        self::assertSame('', $window->read(20, 4));
    }

    public function testAReadLongerThanTheReadAheadIsServedWhole(): void
    {
        $window = new MatroskaFileWindow($this->open('0123456789'), 2);

        self::assertSame('123456', $window->read(1, 6));
    }

    /** A handle opened only for appending cannot be read, which stands in for an I/O error. */
    public function testAFailedReadIsNullAndLeavesItsReason(): void
    {
        $path = $this->createTemporaryDirectory('file-window-write-only') . '/file.bin';
        file_put_contents($path, '0123456789');
        $handle = fopen($path, 'ab');
        self::assertNotFalse($handle);
        $this->handles[] = $handle;

        self::assertNull((new MatroskaFileWindow($handle, 4))->read(0, 4));
        self::assertStringContainsString('Bad file descriptor', PhpErrorMessage::last(''));
    }

    /** @return resource */
    private function open(string $bytes)
    {
        $path = $this->createTemporaryDirectory('file-window') . '/file.bin';
        file_put_contents($path, $bytes);
        $writer = fopen($path, 'r+b');
        $reader = fopen($path, 'rb');
        self::assertNotFalse($writer);
        self::assertNotFalse($reader);
        $this->writer = $writer;
        $this->handles[] = $writer;
        $this->handles[] = $reader;

        return $reader;
    }
}
