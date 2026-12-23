<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Files\PhpErrorMessage;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;

/**
 * Counts the frames of each video track of an MP4, M4V, or MOV file from the tables of its index.
 *
 * FFprobe states the same count for a file with one index, but for a fragmented file it states none, or
 * only the frames of the first part, so the frames each fragment lists are counted here as well. Only
 * the headers of the file's boxes are read, so the time does not grow with the size of the video.
 */
final class Mp4VideoFrames
{
    /** The boxes such a file can start with. */
    private const array FIRST_BOXES = ['ftyp', 'moov', 'mdat', 'free', 'skip', 'wide', 'pnot'];

    /** Where a `tkhd` box holds the track's number, after the two dates, which version 1 writes in eight bytes each. */
    private const int NUMBER_AFTER_SHORT_DATES = 12;
    private const int NUMBER_AFTER_LONG_DATES = 20;

    /**
     * The frames of each video track, in the order of the file, and whether its edit list plays more
     * than one stretch of them. A program that follows such a list writes only the frames it plays, so
     * its copy can hold fewer and be whole. The list is empty for a file of another kind.
     *
     * @return Result<list<array{frames: int, plays_parts: bool}>>
     */
    public function of(string $path): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return Result::fileSystemFailure('Could not open the file: ' . PhpErrorMessage::last('it cannot be opened'));
        }
        try {
            $stat = fstat($handle);
            if ($stat === false) {
                return Result::fileSystemFailure('Could not read the size of the file');
            }
            stream_set_read_buffer($handle, 0);
            // A file of another kind has no boxes, so its first bytes are never read as a size.
            $head = $stat['size'] < 8 ? '' : (string) fread($handle, 8);

            return in_array(substr($head, 4, 4), self::FIRST_BOXES, true)
                ? self::count(new Mp4BoxReader($handle, $stat['size']), $stat['size'])
                : Result::successWithArray([], '', LogLevel::Debug);
        } finally {
            fclose($handle);
        }
    }

    /** @return Result<list<array{frames: int, plays_parts: bool}>> */
    private static function count(Mp4BoxReader $reader, int $fileBytes): Result
    {
        $tracks = [];
        $inFragments = [];
        foreach ($reader->boxes(0, $fileBytes) as $box) {
            if ($box['type'] === 'moov') {
                foreach (self::children($reader, $box) as $child) {
                    $track = $child['type'] === 'trak' ? self::videoTrack($reader, $child) : null;
                    if ($track !== null) {
                        $tracks[] = $track;
                    }
                }
            } elseif ($box['type'] === 'moof') {
                foreach (self::children($reader, $box) as $child) {
                    if ($child['type'] === 'traf') {
                        [$number, $frames] = self::fragment($reader, $child);
                        $inFragments[$number] = ($inFragments[$number] ?? 0) + $frames;
                    }
                }
            }
        }
        if ($tracks === [] && $reader->failure() !== null) {
            return $reader->failure();
        }

        return Result::successWithArray(array_map(static fn(array $track): array => [
            'frames' => $track['frames'] + ($inFragments[$track['number']] ?? 0),
            'plays_parts' => $track['plays_parts'],
        ], $tracks), '', LogLevel::Debug);
    }

    /**
     * A video track's number, the frames its own table lists, and whether its edit list plays several
     * parts, or null for a track that is no video.
     *
     * @param array{type: string, start: int, size: int} $trak
     * @return array{number: int, frames: int, plays_parts: bool}|null
     */
    private static function videoTrack(Mp4BoxReader $reader, array $trak): ?array
    {
        $track = ['number' => 0, 'frames' => 0, 'plays_parts' => false];
        $isVideo = false;
        foreach (self::children($reader, $trak) as $box) {
            if ($box['type'] === 'tkhd') {
                $long = $reader->bytes($box['start'], 1) === "\x01";
                $track['number'] = $reader->number($box['start'] + ($long ? self::NUMBER_AFTER_LONG_DATES : self::NUMBER_AFTER_SHORT_DATES)) ?? 0;
            } elseif ($box['type'] === 'edts') {
                foreach (self::children($reader, $box) as $child) {
                    $track['plays_parts'] = $child['type'] === 'elst' ? self::playsParts($reader, $child) : $track['plays_parts'];
                }
            } elseif ($box['type'] === 'mdia') {
                foreach (self::children($reader, $box) as $child) {
                    if ($child['type'] === 'hdlr') {
                        $isVideo = $child['size'] >= 12 && $reader->bytes($child['start'] + 8, 4) === 'vide';
                    } elseif ($child['type'] === 'minf') {
                        $track['frames'] = self::framesListed($reader, $child);
                    }
                }
            }
        }

        return $isVideo ? $track : null;
    }

    /** @param array{type: string, start: int, size: int} $minf */
    private static function framesListed(Mp4BoxReader $reader, array $minf): int
    {
        foreach (self::children($reader, $minf) as $box) {
            if ($box['type'] !== 'stbl') {
                continue;
            }
            foreach (self::children($reader, $box) as $table) {
                if (in_array($table['type'], ['stsz', 'stz2'], true) && $table['size'] >= 12) {
                    return $reader->number($table['start'] + 8) ?? 0;
                }
            }
        }

        return 0;
    }

    /**
     * Whether an edit list plays more than one stretch of its track. An entry that starts at -1 plays
     * nothing and only moves the track later, so it is not counted.
     *
     * @param array{type: string, start: int, size: int} $elst
     */
    private static function playsParts(Mp4BoxReader $reader, array $elst): bool
    {
        $wide = $reader->bytes($elst['start'], 1) === "\x01";
        $entries = $reader->tableEntries($elst, 4, $wide ? 5 : 3) ?? 0;
        $nothing = str_repeat("\xFF", $wide ? 8 : 4);
        $parts = 0;
        for ($i = 0; $i < $entries && $parts < 2; $i++) {
            $start = $reader->bytes($elst['start'] + 8 + $i * ($wide ? 20 : 12) + ($wide ? 8 : 4), $wide ? 8 : 4);
            $parts += $start === null || $start === $nothing ? 0 : 1;
        }

        return $parts > 1;
    }

    /**
     * The number of the track a fragment belongs to, and the frames the fragment lists.
     *
     * @param array{type: string, start: int, size: int} $traf
     * @return array{int, int}
     */
    private static function fragment(Mp4BoxReader $reader, array $traf): array
    {
        $number = 0;
        $frames = 0;
        foreach (self::children($reader, $traf) as $box) {
            if ($box['type'] === 'tfhd') {
                $number = $reader->number($box['start'] + 4) ?? 0;
            } elseif ($box['type'] === 'trun') {
                $frames += $reader->number($box['start'] + 4) ?? 0;
            }
        }

        return [$number, $frames];
    }

    /**
     * @param array{type: string, start: int, size: int} $box
     * @return \Generator<int, array{type: string, start: int, size: int}>
     */
    private static function children(Mp4BoxReader $reader, array $box): \Generator
    {
        return $reader->boxes($box['start'], $box['start'] + $box['size']);
    }
}
