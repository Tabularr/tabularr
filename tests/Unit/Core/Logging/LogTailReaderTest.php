<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogTailChunk;
use App\Core\Logging\LogTailReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The tail reader is the memory fence of the log viewer: live logs reach tens of MB,
 * and a single unbounded read inside a 2-second poll would page the whole file into a
 * web request. Every test here therefore asserts a *bound* as well as content.
 *
 * The three protocol behaviors that make the client correct. Line-boundary
 * alignment, torn-line trimming with `truncated`, and the rotation `reset` are each
 * pinned, because each one is silent when wrong: a mis-aligned window renders half a
 * timestamp, a torn chunk renders half a message, and a missed reset leaves the viewer
 * appending a rotated file's tail onto stale content forever.
 */
final class LogTailReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $file;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('logtail');
        $this->file = $this->dir . DIRECTORY_SEPARATOR . 'app.log';
    }

    private function read(int $offset): LogTailChunk
    {
        $result = (new LogTailReader())->read($this->file, $offset);
        self::assertTrue($result->isSuccess(), 'read should succeed: ' . $result->getMessage());

        $chunk = $result->getValue();
        self::assertInstanceOf(LogTailChunk::class, $chunk);
        return $chunk;
    }

    /** @param list<string> $lines */
    private function writeLines(array $lines): void
    {
        file_put_contents($this->file, implode("\n", $lines) . "\n");
    }

    public function testFirstReadOfASmallFileReturnsAllOfIt(): void
    {
        $this->writeLines(['[INFO] one', '[ERROR] two']);

        $chunk = $this->read(-1);

        self::assertSame("[INFO] one\n[ERROR] two\n", $chunk->chunk);
        self::assertSame(0, $chunk->startOffset);
        self::assertSame($chunk->fileSize, $chunk->nextOffset);
        self::assertFalse($chunk->reset);
        self::assertFalse($chunk->truncated);
    }

    public function testReplacementLargerThanPreviousOffsetRestartsAtTheNewFile(): void
    {
        $this->writeLines(['old']);
        $first = $this->read(-1);
        if ($first->identity === '') {
            self::markTestSkipped('Filesystem does not expose file identity.');
        }
        rename($this->file, $this->file . '.old');
        $this->writeLines(['new replacement is larger']);
        $result = (new LogTailReader())->read($this->file, $first->nextOffset, $first->identity);
        self::assertTrue($result->isSuccess());
        self::assertTrue($result->getValue()->reset);
        self::assertSame("new replacement is larger\n", $result->getValue()->chunk);
    }

    /**
     * A first read of a big file is a bounded *window*, and it must start on a whole
     * line. The naive `size - window` offset lands mid-line and the viewer's first
     * row is then a fragment of a timestamp.
     */
    public function testFirstReadOfALargeFileIsABoundedWindowStartingOnALineBoundary(): void
    {
        $line = '[INFO] ' . str_repeat('x', 200);
        $lines = array_fill(0, 4000, $line);
        $this->writeLines($lines);
        self::assertGreaterThan(SettingsRegistry::LOG_TAIL_INITIAL_WINDOW_BYTES, (int) filesize($this->file));

        $chunk = $this->read(-1);

        self::assertGreaterThan(0, $chunk->startOffset, 'a large file must not be served from byte 0');
        self::assertLessThanOrEqual(SettingsRegistry::LOG_TAIL_CHUNK_BYTES, strlen($chunk->chunk));
        self::assertStringStartsWith('[INFO] ', $chunk->chunk);
        // The byte before the window is the terminator we stepped past.
        $handle = fopen($this->file, 'rb');
        self::assertIsResource($handle);
        fseek($handle, $chunk->startOffset - 1);
        self::assertSame("\n", fread($handle, 1));
        fclose($handle);
    }

    public function testSubsequentReadReturnsOnlyWhatWasAppended(): void
    {
        $this->writeLines(['[INFO] first']);
        $first = $this->read(-1);

        file_put_contents($this->file, "[WARNING] second\n", FILE_APPEND);
        $second = $this->read($first->nextOffset);

        self::assertSame("[WARNING] second\n", $second->chunk);
        self::assertFalse($second->reset);
        self::assertFalse($second->truncated);
    }

    public function testCaughtUpReadReturnsNothing(): void
    {
        $this->writeLines(['[INFO] only']);
        $first = $this->read(-1);

        $second = $this->read($first->nextOffset);

        self::assertSame('', $second->chunk);
        self::assertSame($first->nextOffset, $second->nextOffset);
        self::assertFalse($second->truncated);
    }

    /**
     * A burst larger than one chunk is capped, cut back to a whole line, flagged
     * `truncated`, and fully drained by chaining offsets. No bytes invented, none lost.
     */
    public function testABurstIsCappedTrimmedToWholeLinesAndDrainsByChaining(): void
    {
        $this->writeLines(['[INFO] start']);
        $first = $this->read(-1);

        $burst = '';
        for ($i = 0; $i < 3000; $i++) {
            $burst .= '[INFO] ' . str_repeat('y', 100) . "\n";
        }
        file_put_contents($this->file, $burst, FILE_APPEND);
        self::assertGreaterThan(SettingsRegistry::LOG_TAIL_CHUNK_BYTES * 2, strlen($burst));

        $chunk = $this->read($first->nextOffset);
        self::assertLessThanOrEqual(SettingsRegistry::LOG_TAIL_CHUNK_BYTES, strlen($chunk->chunk));
        self::assertTrue($chunk->truncated);
        self::assertStringEndsWith("\n", $chunk->chunk, 'a truncated chunk must not end mid-line');

        $drained = $chunk->chunk;
        $offset = $chunk->nextOffset;
        for ($guard = 0; $guard < 100; $guard++) {
            $next = $this->read($offset);
            $drained .= $next->chunk;
            $offset = $next->nextOffset;
            if (!$next->truncated) {
                break;
            }
        }

        self::assertSame($burst, $drained, 'chaining offsets must reproduce the appended bytes exactly');
    }

    /**
     * Rotation renames the live file and a fresh one starts from zero, so the client's
     * offset is suddenly past the end. That must come back as a window plus `reset`,
     * which is the client's signal to clear. Without it the viewer silently stops
     * updating (every later poll would also read past the end).
     */
    public function testAnOffsetPastTheEndIsAResetWithAFreshWindow(): void
    {
        $this->writeLines(['[INFO] rotated in']);

        $chunk = $this->read(999999);

        self::assertTrue($chunk->reset);
        self::assertSame("[INFO] rotated in\n", $chunk->chunk);
        self::assertSame(0, $chunk->startOffset);
    }

    public function testMissingFileIsAFailure(): void
    {
        $result = (new LogTailReader())->read($this->file, -1);

        self::assertTrue($result->isFailure());
    }

    /**
     * The log directory is shared with hand-dropped junk, some of it binary. One
     * invalid byte must not turn the tail response into a 500. The controller
     * json_encodes this string.
     */
    public function testInvalidUtf8IsScrubbedSoTheChunkCanBeJsonEncoded(): void
    {
        file_put_contents($this->file, "[INFO] ok \xC3\x28 bad\n");

        $chunk = $this->read(-1);

        self::assertNotFalse(json_encode(['chunk' => $chunk->chunk]));
        self::assertStringContainsString('[INFO] ok', $chunk->chunk);
    }

    /**
     * A single line longer than the whole chunk cap has no terminator to trim back to.
     * Trimming to "the last newline" would produce an empty chunk and an unmoved
     * offset. A viewer that polls forever and never renders. It is served torn
     * instead, and the client's carry-over reassembles it.
     */
    public function testASingleLineLongerThanTheCapIsServedTornRatherThanStalling(): void
    {
        file_put_contents($this->file, str_repeat('z', SettingsRegistry::LOG_TAIL_CHUNK_BYTES * 2) . "\n");

        $chunk = $this->read(0);

        self::assertSame(SettingsRegistry::LOG_TAIL_CHUNK_BYTES, strlen($chunk->chunk));
        self::assertTrue($chunk->truncated);
        self::assertGreaterThan(0, $chunk->nextOffset, 'the offset must advance or the client spins');
    }

    /** The shared log folder can hold a file of any bytes, and the answer is JSON. */
    public function testAByteThatIsNotUtf8ReadsAsTheMark(): void
    {
        $this->writeLines(["Film \xE9.mkv"]);

        self::assertSame("Film \u{FFFD}.mkv\n", $this->read(-1)->chunk);
    }
}
