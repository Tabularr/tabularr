<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\PgsTimingReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FailsReads;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see PgsTimingReader} over PGS streams built segment by segment.
 *
 * Each display set is written the way a Blu-ray stream carries it: a composition, a window,
 * a palette, an object and an end segment. Only the composition decides the timing, so the
 * other segments carry filler the reader must skip.
 */
final class PgsTimingReaderTest extends TestCase
{
    use FailsReads;
    use CreatesTemporaryDirectories;

    private const int EPOCH_START = 0x80;
    private const int ACQUISITION_POINT = 0x40;
    private const int NORMAL = 0x00;

    public function testEachImageRunsFromItsCompositionToTheClearingOne(): void
    {
        $cues = $this->read(
            $this->displaySet(41, 1, self::EPOCH_START)
            . $this->displaySet(1501, 0, self::NORMAL)
            . $this->displaySet(31072, 1, self::EPOCH_START)
            . $this->displaySet(34576, 0, self::NORMAL),
        );

        self::assertSame([[41, 1501], [31072, 34576]], $cues);
    }

    public function testAPaletteUpdateKeepsTheImageOnScreen(): void
    {
        $cues = $this->read(
            $this->displaySet(1000, 1, self::EPOCH_START)
            . $this->displaySet(1500, 1, self::NORMAL, paletteOnly: true)
            . $this->displaySet(2000, 0, self::NORMAL),
        );

        self::assertSame([[1000, 2000]], $cues);
    }

    public function testAnAcquisitionPointKeepsTheImageOnScreen(): void
    {
        $cues = $this->read(
            $this->displaySet(1000, 1, self::EPOCH_START)
            . $this->displaySet(1400, 1, self::ACQUISITION_POINT)
            . $this->displaySet(2000, 0, self::NORMAL),
        );

        self::assertSame([[1000, 2000]], $cues);
    }

    public function testANewImageWithoutAClearEndsThePreviousOne(): void
    {
        $cues = $this->read(
            $this->displaySet(1000, 1, self::EPOCH_START)
            . $this->displaySet(3000, 2, self::EPOCH_START)
            . $this->displaySet(5000, 0, self::NORMAL),
        );

        self::assertSame([[1000, 3000], [3000, 5000]], $cues);
    }

    public function testAClearWithNothingShownAddsNothing(): void
    {
        self::assertSame([], $this->read($this->displaySet(500, 0, self::EPOCH_START)));
    }

    public function testAnImageStillShownAtTheEndEndsWhereItStarts(): void
    {
        self::assertSame([[7000, 7000]], $this->read($this->displaySet(7000, 1, self::EPOCH_START)));
    }

    public function testAnEmptyStreamHasNoImages(): void
    {
        self::assertSame([], $this->read(''));
    }

    public function testBytesThatAreNotAPgsStreamFail(): void
    {
        $result = (new PgsTimingReader())->read($this->write($this->displaySet(1000, 1, self::EPOCH_START) . 'garbage-after-the-set'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Not a PGS stream', $result->getMessage());
    }

    public function testACompositionCutShortFails(): void
    {
        $result = (new PgsTimingReader())->read($this->write($this->segment(0x16, 1000, "\x07\x80")));

        self::assertTrue($result->isFailure());
    }

    /** A handle the caller opened is read from its start, wherever it stands, and left open. */
    public function testAnOpenHandleIsReadFromItsStartAndLeftOpen(): void
    {
        $handle = fopen($this->write($this->displaySet(41, 1, self::EPOCH_START) . $this->displaySet(1501, 0, self::NORMAL)), 'rb');
        self::assertIsResource($handle);
        fseek($handle, 20);

        $result = (new PgsTimingReader())->readOpen($handle, 'track.sup');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[41, 1501]], $result->getValue());
        self::assertSame('stream', get_resource_type($handle), 'The handle stays open.');
        fclose($handle);
    }

    public function testAMissingFileFails(): void
    {
        $result = (new PgsTimingReader())->read($this->createTemporaryDirectory('pgs') . '/missing.sup');

        self::assertTrue($result->isFailure());
    }

    /** @return list<array{0: int, 1: int}> */
    private function read(string $stream): array
    {
        $result = (new PgsTimingReader())->read($this->write($stream));
        self::assertTrue($result->isSuccess(), $result->getMessage());

        /** @var list<array{0: int, 1: int}> */
        return $result->getValue();
    }

    private function write(string $stream): string
    {
        $path = $this->createTemporaryFile('pgs', 'track.sup');
        file_put_contents($path, $stream);

        return $path;
    }

    /**
     * One display set with `$objects` composition objects at `$ms`.
     *
     * @param int<0, 255> $objects
     * @param int<0, 255> $state
     */
    private function displaySet(int $ms, int $objects, int $state, bool $paletteOnly = false): string
    {
        $composition = pack('nn', 1920, 1080) . chr(0x10) . pack('n', 1) . chr($state)
            . chr($paletteOnly ? 0x80 : 0x00) . chr(0) . chr($objects)
            . str_repeat("\x00\x00\x00\x00\x03\x00\x02\x00", $objects);

        $set = $this->segment(0x16, $ms, $composition);
        if ($objects > 0) {
            $set .= $this->segment(0x17, $ms, str_repeat("\x01", 10))
                . $this->segment(0x14, $ms, str_repeat("\x02", 27))
                . $this->segment(0x15, $ms, str_repeat("\x16", 300));
        }

        return $set . $this->segment(0x80, $ms, '');
    }

    /** @param int<0, 255> $type */
    private function segment(int $type, int $ms, string $payload): string
    {
        return 'PG' . pack('N', $ms * 90) . pack('N', 0) . chr($type) . pack('n', strlen($payload)) . $payload;
    }

    /** A read that fails is no end of the stream, whose images would then be taken for all of them. */
    public function testAReadThatFailsIsAFailureWithTheReason(): void
    {
        $path = $this->write('') . '.unreadable';
        $this->failReads($path);

        $result = (new PgsTimingReader())->read($path);
        $this->letReadsThrough();

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith("Cannot read the PGS stream\n" . PathNormalizer::forDisplay($path) . ': Read of ', $result->getMessage());
    }
}
