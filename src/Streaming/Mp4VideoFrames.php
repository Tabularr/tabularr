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
 * only the frames of the first part, so the frames each fragment lists are counted here as well. The frames
 * of an H.265 video before its first keyframe are not counted, because no player can show them without the
 * keyframe they were cut from, and mkvmerge leaves them out, while it copies those of an H.264 video. Only
 * the headers of the file's boxes are read, so the time does not grow with the size of the video.
 */
final class Mp4VideoFrames
{
    /** The boxes such a file can start with. */
    private const array FIRST_BOXES = ['ftyp', 'moov', 'mdat', 'free', 'skip', 'wide', 'pnot'];

    /** The types of the sample description of an H.265 video, with and without Dolby Vision. */
    private const array H265 = ['hvc1', 'hev1', 'dvh1', 'dvhe'];

    /** The bit of a frame's flags in a fragment that says that it is no keyframe. */
    private const int NO_KEYFRAME = 0x10000;

    /** Where a `tkhd` box holds the track's number, after the two dates, which version 1 writes in eight bytes each. */
    private const int NUMBER_AFTER_SHORT_DATES = 12;
    private const int NUMBER_AFTER_LONG_DATES = 20;

    /** Where an `mdhd` box holds the ticks of a second, after the same two dates. */
    private const int TIMESCALE_AFTER_SHORT_DATES = 12;
    private const int TIMESCALE_AFTER_LONG_DATES = 20;

    /**
     * The frames of each video track, in the order of the file, and whether its edit list plays more
     * than one stretch of them. A program that follows such a list writes only the frames it plays, so
     * its copy can hold fewer and be whole. `hidden` is how many seconds of the video stand before the one
     * stretch an edit list plays, which a player leaves out. `lead` is how many frames of an H.265 video stand before
     * its first keyframe, which `frames` leaves out. The list is empty for a file of another kind.
     *
     * @return Result<list<array{frames: int, plays_parts: bool, hidden: float, lead: int}>>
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

    /** @return Result<list<array{frames: int, plays_parts: bool, hidden: float, lead: int}>> */
    private static function count(Mp4BoxReader $reader, int $fileBytes): Result
    {
        $tracks = [];
        $inFragments = [];
        $leads = [];
        $defaults = [];
        foreach ($reader->boxes(0, $fileBytes) as $box) {
            if ($box['type'] === 'moov') {
                foreach (self::children($reader, $box) as $child) {
                    $track = $child['type'] === 'trak' ? self::videoTrack($reader, $child) : null;
                    if ($track !== null) {
                        $tracks[] = $track;
                    }
                    foreach ($child['type'] === 'mvex' ? self::children($reader, $child) : [] as $extends) {
                        if ($extends['type'] === 'trex') {
                            $defaults[$reader->number($extends['start'] + 4) ?? 0] = $reader->number($extends['start'] + 20) ?? 0;
                        }
                    }
                }
            } elseif ($box['type'] === 'moof') {
                foreach (self::children($reader, $box) as $child) {
                    if ($child['type'] === 'traf') {
                        [$number, $frames, $lead] = self::fragment($reader, $child, $defaults);
                        // The frames before the first keyframe go on until a fragment holds one.
                        if (($leads[$number] ?? 0) === ($inFragments[$number] ?? 0)) {
                            $leads[$number] = ($leads[$number] ?? 0) + $lead;
                        }
                        $inFragments[$number] = ($inFragments[$number] ?? 0) + $frames;
                    }
                }
            }
        }
        if ($tracks === [] && $reader->failure() !== null) {
            return $reader->failure();
        }

        return Result::successWithArray(array_map(static function (array $track) use ($inFragments, $leads): array {
            $fragmented = $inFragments[$track['number']] ?? 0;
            $lead = $leads[$track['number']] ?? 0;
            // A video of which no frame is called a keyframe says nothing about which can be shown.
            $lead = $track['h265'] && $track['frames'] + $track['lead'] === 0 && $lead < $fragmented ? $lead : $track['lead'];

            return ['frames' => $track['frames'] + $fragmented - ($lead - $track['lead']), 'plays_parts' => $track['plays_parts'], 'hidden' => $track['hidden'], 'lead' => $lead];
        }, $tracks), '', LogLevel::Debug);
    }

    /**
     * A video track's number, the frames of its own table that count, whether its edit list plays several
     * parts, the seconds it hides at the start, the frames before its first keyframe that do not count, and whether it
     * is H.265, or null for a track that is no video.
     *
     * @param array{type: string, start: int, size: int} $trak
     * @return array{number: int, frames: int, plays_parts: bool, hidden: float, lead: int, h265: bool}|null
     */
    private static function videoTrack(Mp4BoxReader $reader, array $trak): ?array
    {
        $number = $timescale = 0;
        $played = $tables = [];
        $isVideo = false;
        foreach (self::children($reader, $trak) as $box) {
            if ($box['type'] === 'tkhd') {
                $long = $reader->bytes($box['start'], 1) === "\x01";
                $number = $reader->number($box['start'] + ($long ? self::NUMBER_AFTER_LONG_DATES : self::NUMBER_AFTER_SHORT_DATES)) ?? 0;
            } elseif ($box['type'] === 'edts') {
                foreach (self::children($reader, $box) as $child) {
                    $played = $child['type'] === 'elst' ? self::played($reader, $child) : $played;
                }
            } elseif ($box['type'] === 'mdia') {
                foreach (self::children($reader, $box) as $child) {
                    if ($child['type'] === 'hdlr') {
                        $isVideo = $child['size'] >= 12 && $reader->bytes($child['start'] + 8, 4) === 'vide';
                    } elseif ($child['type'] === 'mdhd' && $child['size'] >= 24) {
                        $timescale = $reader->number($child['start'] + ($reader->bytes($child['start'], 1) === "\x01" ? self::TIMESCALE_AFTER_LONG_DATES : self::TIMESCALE_AFTER_SHORT_DATES)) ?? 0;
                    } elseif ($child['type'] === 'minf') {
                        $tables = self::tables($reader, $child);
                    }
                }
            }
        }
        if (!$isVideo) {
            return null;
        }
        $listed = $tables['stsz'] ?? $tables['stz2'] ?? null;
        $frames = $listed !== null && $listed['size'] >= 12 ? $reader->number($listed['start'] + 8) ?? 0 : 0;

        $isH265 = isset($tables['stsd']) && $tables['stsd']['size'] >= 16 && in_array($reader->bytes($tables['stsd']['start'] + 12, 4), self::H265, true);
        $lead = $isH265 ? self::beforeTheFirstKeyframe($reader, $tables, $frames) : 0;

        return [
            'number' => $number,
            'frames' => $frames - $lead,
            'plays_parts' => count($played) > 1,
            'hidden' => count($played) === 1 && $timescale > 0 ? (float) (max(0, $played[0] - self::firstShownAt($reader, $tables)) / $timescale) : 0.0,
            'lead' => $lead,
            'h265' => $isH265,
        ];
    }

    /**
     * The sample tables of a track, by their type.
     *
     * @param array{type: string, start: int, size: int} $minf
     * @return array<string, array{type: string, start: int, size: int}>
     */
    private static function tables(Mp4BoxReader $reader, array $minf): array
    {
        $tables = [];
        foreach (self::children($reader, $minf) as $box) {
            foreach ($box['type'] === 'stbl' ? self::children($reader, $box) : [] as $table) {
                $tables[$table['type']] ??= $table;
            }
        }

        return $tables;
    }

    /**
     * How many frames of an H.265 video stand before the first one its index names as a keyframe, and none
     * where it names no keyframe at all, because nothing says then which frames can be shown.
     *
     * @param array<string, array{type: string, start: int, size: int}> $tables
     */
    private static function beforeTheFirstKeyframe(Mp4BoxReader $reader, array $tables, int $frames): int
    {
        $sync = $tables['stss'] ?? null;
        if ($sync === null || $sync['size'] < 12) {
            return 0;
        }
        // Frames are counted from 1. Nearly every file starts on a keyframe, so its long list stays unread.
        if (($reader->number($sync['start'] + 4) ?? 0) < 1 || ($reader->number($sync['start'] + 8) ?? 0) <= 1) {
            return 0;
        }

        return Mp4SyncSamples::numbers($reader, $tables, $frames)[0] ?? 0;
    }

    /**
     * When the first frame of a track is shown, in its ticks. Frames that are stored before the frames they are
     * shown after move every time later, and an edit list that starts at the first frame then starts there.
     *
     * @param array<string, array{type: string, start: int, size: int}> $tables
     */
    private static function firstShownAt(Mp4BoxReader $reader, array $tables): int
    {
        $offsets = $tables['ctts'] ?? null;
        $first = $offsets === null || $offsets['size'] < 16 || ($reader->number($offsets['start'] + 4) ?? 0) < 1 ? 0 : $reader->number($offsets['start'] + 12) ?? 0;

        return $first > 0x7FFFFFFF ? $first - 0x100000000 : $first;
    }

    /**
     * Where each of the first two stretches an edit list plays starts in its track, in the track's ticks. An
     * entry that starts at -1 plays nothing and only moves the track later, so it is not among them.
     *
     * @param array{type: string, start: int, size: int} $elst
     * @return list<int>
     */
    private static function played(Mp4BoxReader $reader, array $elst): array
    {
        $wide = $reader->bytes($elst['start'], 1) === "\x01";
        $entries = $reader->tableEntries($elst, 4, $wide ? 5 : 3) ?? 0;
        $nothing = str_repeat("\xFF", $wide ? 8 : 4);
        $played = [];
        for ($i = 0; $i < $entries && count($played) < 2; $i++) {
            $start = $reader->bytes($elst['start'] + 8 + $i * ($wide ? 20 : 12) + ($wide ? 8 : 4), $wide ? 8 : 4);
            if ($start !== null && $start !== $nothing) {
                $played[] = EbmlReader::unsignedInt($start);
            }
        }

        return $played;
    }

    /**
     * The number of the track a fragment belongs to, the frames the fragment lists, and how many of them stand
     * before its first keyframe, which is all of them where it holds none.
     *
     * @param array{type: string, start: int, size: int} $traf
     * @param array<int, int> $defaults The flags of a frame that says none, by the track's number.
     * @return array{int, int, int}
     */
    private static function fragment(Mp4BoxReader $reader, array $traf, array $defaults): array
    {
        $number = 0;
        $frames = 0;
        $lead = 0;
        $flags = 0;
        foreach (self::children($reader, $traf) as $box) {
            if ($box['type'] === 'tfhd') {
                $number = $reader->number($box['start'] + 4) ?? 0;
                $holds = $reader->number($box['start']) ?? 0;
                // The fragment's own flags stand behind a base offset of eight bytes and up to three numbers.
                $at = $box['start'] + 8 + ($holds & 0x1 ? 8 : 0) + ($holds & 0x2 ? 4 : 0) + ($holds & 0x8 ? 4 : 0) + ($holds & 0x10 ? 4 : 0);
                $flags = $holds & 0x20 ? $reader->number($at) ?? 0 : $defaults[$number] ?? 0;
            } elseif ($box['type'] === 'trun') {
                $count = $reader->number($box['start'] + 4) ?? 0;
                $lead += $lead === $frames ? self::beforeTheFirstKeyframeOfARun($reader, $box, $count, $flags) : 0;
                $frames += $count;
            }
        }

        return [$number, $frames, $lead];
    }

    /**
     * How many frames of one run of a fragment stand before its first keyframe.
     *
     * @param array{type: string, start: int, size: int} $trun
     */
    private static function beforeTheFirstKeyframeOfARun(Mp4BoxReader $reader, array $trun, int $frames, int $default): int
    {
        $holds = $reader->number($trun['start']) ?? 0;
        $at = $trun['start'] + 8 + ($holds & 0x1 ? 4 : 0);
        $first = $holds & 0x4 ? $reader->number($at) ?? 0 : null;
        $at += $holds & 0x4 ? 4 : 0;
        $row = 4 * (($holds >> 8 & 1) + ($holds >> 9 & 1) + ($holds >> 10 & 1) + ($holds >> 11 & 1));
        $inRow = 4 * (($holds >> 8 & 1) + ($holds >> 9 & 1));
        for ($frame = 0; $frame < $frames; $frame++) {
            $flags = match (true) {
                $frame === 0 && $first !== null => $first,
                ($holds & 0x400) !== 0          => $reader->number($at + $frame * $row + $inRow) ?? 0,
                default                         => $default,
            };
            if (($flags & self::NO_KEYFRAME) === 0) {
                return $frame;
            }
        }

        return $frames;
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
