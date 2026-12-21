<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Files\FileRead;
use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Reads when each image of a PGS subtitle stream appears and disappears, from a `.sup` file.
 *
 * Only presentation composition segments are read, and every other segment is skipped
 * unread. A composition with objects shows an image, and one with none clears the screen. A
 * composition that updates only the palette, or repeats the image at an acquisition point,
 * keeps the image on screen.
 */
final class PgsTimingReader
{
    private const string MAGIC = 'PG';
    private const int HEADER_BYTES = 13;
    private const int PRESENTATION_COMPOSITION = 0x16;
    private const int COMPOSITION_BYTES = 11;
    private const int ACQUISITION_POINT = 0x40;
    private const int PALETTE_UPDATE = 0x80;
    private const int TICKS_PER_MILLISECOND = 90;

    /**
     * One pair per image, in stream order, as start and end in milliseconds. An image still
     * showing at the end of the stream ends where it starts.
     *
     * @return Result<list<array{0: int, 1: int}>>
     */
    public function read(string $path): Result
    {
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) {
            return Result::fileNotFoundFailure('Cannot open the PGS stream: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }

        try {
            return $this->readOpen($handle, $path);
        } finally {
            fclose($handle);
        }
    }

    /**
     * {@see read()} from a handle the caller opened and proved, from its start, so the stream
     * read is the file checked. `$path` only names it in a failure. The handle stays open.
     *
     * @param resource $handle
     * @return Result<list<array{0: int, 1: int}>>
     */
    public function readOpen($handle, string $path): Result
    {
        if (@fseek($handle, 0) !== 0) {
            return Result::fileSystemFailure('Cannot read the PGS stream: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
        }

        $cues = [];
        $shownAt = null;

        while (true) {
            $header = FileRead::bytes($handle, self::HEADER_BYTES);
            if ($header === null) {
                return self::unreadable($path);
            }
            if ($header === '') {
                break;
            }
            if (strlen($header) < self::HEADER_BYTES || !str_starts_with($header, self::MAGIC)) {
                return Result::parsingFailure('Not a PGS stream at byte ' . (ftell($handle) - strlen($header)) . ': ' . LogText::path($path))
                    ->withCategory(LogCategory::forClass(self::class));
            }

            /** @var array{pts: int, type: int, size: int} $fields */
            $fields = unpack('Npts/x4/Ctype/nsize', $header, 2);
            if ($fields['type'] !== self::PRESENTATION_COMPOSITION) {
                if ($fields['size'] > 0 && fseek($handle, $fields['size'], SEEK_CUR) !== 0) {
                    break;
                }
                continue;
            }

            $payload = $fields['size'] >= self::COMPOSITION_BYTES ? FileRead::bytes($handle, $fields['size']) : '';
            if ($payload === null) {
                return self::unreadable($path);
            }
            if (strlen($payload) < self::COMPOSITION_BYTES) {
                return Result::parsingFailure('A PGS composition segment is cut short: ' . LogText::path($path))->withCategory(LogCategory::forClass(self::class));
            }

            $at = intdiv($fields['pts'], self::TICKS_PER_MILLISECOND);
            $state = ord($payload[7]);
            $paletteOnly = (ord($payload[8]) & self::PALETTE_UPDATE) !== 0;
            $objects = ord($payload[10]);

            if ($objects === 0) {
                if ($shownAt !== null) {
                    $cues[] = [$shownAt, max($shownAt, $at)];
                    $shownAt = null;
                }
                continue;
            }

            if ($shownAt === null) {
                $shownAt = $at;
            } elseif (!$paletteOnly && $state !== self::ACQUISITION_POINT) {
                $cues[] = [$shownAt, max($shownAt, $at)];
                $shownAt = $at;
            }
        }

        if ($shownAt !== null) {
            $cues[] = [$shownAt, $shownAt];
        }

        return Result::successWithArray($cues, CountFormatter::withNoun(count($cues), 'PGS image', 'PGS images') . ' timed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * A stream whose read failed, worded from the last PHP error.
     *
     * @return Result<never>
     */
    private static function unreadable(string $path): Result
    {
        return Result::fileSystemFailure("Cannot read the PGS stream\n" . LogText::path($path) . ': ' . PhpErrorMessage::last('the system gave no reason'))
            ->withCategory(LogCategory::forClass(self::class));
    }
}
