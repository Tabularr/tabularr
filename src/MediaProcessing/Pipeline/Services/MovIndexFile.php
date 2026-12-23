<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandDeadline;
use App\Core\Process\WindowsLongPath;
use App\MediaProcessing\MusicTags\Streams;

/**
 * Reads the index of a MOV and writes it again in the file Tabularr works on, which no one else reads yet.
 *
 * An index at the end of the file is written over in place. One at the start, where `+faststart` puts
 * it, has the picture and the sound after it, so they are moved by as much as the index grows, from
 * the last piece to the first, a few megabytes at a time. The file is never read whole into memory and
 * needs no room for a second copy. A change that fails halfway is taken back, so the file is again as
 * FFmpeg wrote it.
 */
class MovIndexFile
{
    /** How much of the picture and the sound is moved at once. */
    private const int PIECE_BYTES = 8 * 1024 * 1024;

    public function __construct(private readonly CommandDeadline $deadline) {}

    /**
     * The tracks the index lists, in its order.
     *
     * @return Result<list<MovTrack>>
     */
    public function tracks(string $path): Result
    {
        $file = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($file === false) {
            return self::failure($path, PhpErrorMessage::last('it could not be opened'));
        }
        $index = self::index($file);
        fclose($file);

        return is_string($index) ? self::failure($path, $index) : Result::successWithArray(MovIndexBytes::tracks($index['bytes']), '', LogLevel::Debug);
    }

    /**
     * Writes the index with the edits made. A success says what was changed, or names the problem that
     * left the file as it was. A failure leaves a file that must not be used, because a time limit
     * ended the work or the change could not be taken back.
     *
     * @param array<int, MovTrackEdit> $edits by the number of the track
     * @param list<string> $texts text boxes for the movie's `udta`
     * @return Result<MovIndexChange>
     */
    public function write(string $path, array $edits, array $texts): Result
    {
        $file = @fopen(WindowsLongPath::forPhp($path), 'r+b');
        if ($file === false) {
            return self::unchanged(PhpErrorMessage::last('it could not be opened'));
        }
        $index = self::index($file);
        if (is_string($index)) {
            fclose($file);

            return self::unchanged($index);
        }
        $written = MovIndexBytes::edited($index['bytes'], $index['end'], $edits, $texts);
        $change = new MovIndexChange($index['bytes'], $index['at'], $index['end'], $index['size'], strlen($written) - strlen($index['bytes']));
        $moved = $change->size;
        while ($moved > $change->end && $change->by !== 0) {
            if ($this->deadline->secondsLeft() !== null && $this->deadline->secondsLeft() <= 0.0) {
                fclose($file);

                return WorkStops::mark(self::failure($path, 'the time limit has passed'), $this->deadline->nextStop());
            }
            $from = max($change->end, $moved - self::PIECE_BYTES);
            $piece = Streams::read($file, $from, $moved - $from);
            if ($piece === null || !self::put($file, $from + $change->by, $piece)) {
                $reason = PhpErrorMessage::last('its picture and sound could not be moved');
                $back = $piece === null || self::put($file, $from, $piece);

                return $this->takenBack($file, $path, $change, $moved, $back, $reason);
            }
            $moved = $from;
        }
        if (!self::put($file, $change->at, $written) || !fflush($file)) {
            return $this->takenBack($file, $path, $change, $moved, true, PhpErrorMessage::last('its index could not be written'));
        }

        return fclose($file) ? Result::successWithObject($change, '', LogLevel::Debug) : self::failure($path, PhpErrorMessage::last('it could not be closed'));
    }

    /**
     * Makes the file what it was before a change. A failure leaves a file that must not be used.
     *
     * @return Result<null>
     */
    public function undo(string $path, MovIndexChange $change): Result
    {
        $file = @fopen(WindowsLongPath::forPhp($path), 'r+b');
        if ($file === false) {
            return self::failure($path, PhpErrorMessage::last('it could not be opened'));
        }
        $restored = $this->restore($file, $change, $change->end);

        return fclose($file) && $restored ? Result::success('', LogLevel::Debug) : self::failure($path, 'its index could not be put back');
    }

    /**
     * @param resource $file
     * @param int $moved where the bytes that were already moved stood
     * @return Result<MovIndexChange>
     */
    private function takenBack($file, string $path, MovIndexChange $change, int $moved, bool $back, string $reason): Result
    {
        $restored = $back && $this->restore($file, $change, $moved);

        return fclose($file) && $restored ? self::unchanged($reason) : self::failure($path, $reason);
    }

    /**
     * Moves what stood from `$moved` on back to its place, writes the old index, and gives the file its
     * old size.
     *
     * @param resource $file
     */
    private function restore($file, MovIndexChange $change, int $moved): bool
    {
        for ($from = $moved; $change->by !== 0 && $from < $change->size; $from += self::PIECE_BYTES) {
            $piece = Streams::read($file, $from + $change->by, min(self::PIECE_BYTES, $change->size - $from));
            if ($piece === null || !self::put($file, $from, $piece)) {
                return false;
            }
        }

        return self::put($file, $change->at, $change->index) && fflush($file) && ftruncate($file, max(0, $change->size));
    }

    /**
     * The index, where it stands, and the size of the file, or why it could not be read.
     *
     * @param resource $file
     * @return array{bytes: string, at: int, end: int, size: int}|string
     */
    private static function index($file): array|string
    {
        $size = (int) (fstat($file)['size'] ?? 0);
        $found = null;
        for ($at = 0; $at + 8 <= $size; $at += $length) {
            $head = Streams::read($file, $at, min(16, $size - $at));
            $length = $head === null ? 0 : MovIndexBytes::sizeOf($head, $size - $at);
            if ($head === null || $length === 0) {
                return 'its boxes could not be read';
            }
            $type = substr($head, 4, 4);
            if ($type === 'moof') {
                return 'it is written in fragments, whose places no index holds';
            }
            $found ??= $type === 'moov' ? ['at' => $at, 'end' => $at + $length] : null;
        }
        $bytes = $found === null ? null : Streams::read($file, $found['at'], $found['end'] - $found['at']);

        return $found === null || $bytes === null ? 'its index could not be read' : ['bytes' => $bytes, ...$found, 'size' => $size];
    }

    /** @param resource $file */
    private static function put($file, int $at, string $bytes): bool
    {
        return fseek($file, $at) === 0 && Streams::write($file, $bytes);
    }

    /** @return Result<MovIndexChange> */
    private static function unchanged(string $problem): Result
    {
        return Result::successWithObject(new MovIndexChange('', 0, 0, 0, 0, $problem), '', LogLevel::Debug);
    }

    /** @return Result<never> */
    private static function failure(string $path, string $reason): Result
    {
        return Result::fileSystemFailure('The index of ' . LogText::path($path) . ' could not be read or written: ' . $reason)->withCategory(LogCategory::forClass(self::class));
    }
}
