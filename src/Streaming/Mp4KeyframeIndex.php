<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;

/**
 * Reads where the keyframes of an MP4's first video track are, from the tables in its moov box.
 *
 * It serves every file built the same way, which are MP4, M4V, MOV, F4V, and 3GP, and it looks at
 * the bytes rather than at the extension. The moov box may stand at either end of the file, and
 * only its tables are read, so a film of hours costs a few megabytes of reading.
 *
 * A null value means the file has no such list: it is not an MP4, it has no video, it is
 * fragmented, so that its keyframes are spread over the whole file, or it uses a part of the
 * format whose times this class does not know, such as an edit list that joins several parts of the
 * video. A failure means the file could not be read, or a size or a count in it cannot be true.
 */
final class Mp4KeyframeIndex
{
    /** The boxes such a file can start with. */
    private const array FIRST_BOXES = ['ftyp', 'moov', 'mdat', 'free', 'skip', 'wide', 'pnot'];

    /** The most frames of a video that is read, which is a day at 230 frames a second. */
    private const int MAX_SAMPLES = 20000000;

    private const string MEDIA_BOX = 'mdat';

    private const string VIDEO_HANDLER = 'vide';

    /** The sample group whose frames ffmpeg takes for keyframes besides those stss lists. */
    private const string RANDOM_ACCESS_GROUP = 'rap ';

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Whether the file is an MP4 or a QuickTime movie, whose first box is one such a file starts
     * with, as its file type or its movie.
     */
    public function isMp4(string $realFilePath): bool
    {
        $head = @file_get_contents(WindowsLongPath::forPhp($realFilePath), length: 8);

        return is_string($head) && strlen($head) === 8 && in_array(substr($head, 4, 4), self::FIRST_BOXES, true);
    }

    /**
     * The keyframes of the file's video track $videoTrack, counted among its video tracks from 0
     * in the order of the file. A cover in the file's tags is no track, though ffmpeg counts it
     * among the video tracks, which {@see SourceFacts::trackInFile()} leaves out.
     *
     * @return Result<Mp4Keyframes|null>
     */
    public function videoKeyframes(string $realFilePath, int $videoTrack = 0): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($realFilePath), 'rb');
        if ($handle === false) {
            return Result::fileSystemFailure('Could not open the file: ' . PhpErrorMessage::last('it cannot be opened'));
        }
        try {
            $stat = fstat($handle);
            if ($stat === false) {
                return Result::fileSystemFailure('Could not read the size of the file');
            }
            stream_set_read_buffer($handle, 0);
            $reader = new Mp4BoxReader($handle, $stat['size']);
            $keyframes = $this->read($handle, $reader, $stat['size'], $videoTrack);
            $result = $keyframes === null && $reader->failure() !== null
                ? $reader->failure()
                : Result::successWithNullableObject($keyframes, Mp4Keyframes::class);
        } finally {
            fclose($handle);
        }
        $this->logger->debug('Mp4KeyframeIndex: ' . match (true) {
            $result->isFailure() => $result->getMessage(),
            $keyframes === null  => 'no usable index',
            default              => CountFormatter::format(count($keyframes->times)) . ' keyframes',
        } . ' in ' . LogText::path($realFilePath), LogChannel::HLS);

        return $result;
    }

    /** @param resource $handle */
    private function read($handle, Mp4BoxReader $reader, int $fileBytes, int $videoTrack): ?Mp4Keyframes
    {
        // A file of another kind has no boxes, so its first bytes are never read as a size.
        if ($fileBytes < 8 || !in_array($reader->bytes(4, 4), self::FIRST_BOXES, true)) {
            return null;
        }
        foreach ($reader->boxes(0, $fileBytes) as $box) {
            if ($box['type'] === 'moov') {
                return self::mediaIsCutShort(new Mp4BoxReader($handle, $fileBytes), $box['start'] + $box['size'], $fileBytes)
                    ? null
                    : $this->readMovie($reader, $box, $videoTrack);
            }
        }

        return null;
    }

    /**
     * Whether the media after the moov box is longer than the file. A moov that stands first is
     * whole while the rest of the file is still being copied, or was never copied, and it lists
     * keyframes the file does not hold.
     */
    private static function mediaIsCutShort(Mp4BoxReader $reader, int $position, int $fileBytes): bool
    {
        foreach ($reader->boxes($position, $fileBytes) as $box) {
            if ($box['type'] === 'moof') {
                break;
            }
        }

        return $reader->cutShort() === self::MEDIA_BOX;
    }

    /** @param array{type: string, start: int, size: int} $moov */
    private function readMovie(Mp4BoxReader $reader, array $moov, int $videoTrack): ?Mp4Keyframes
    {
        $movieTimescale = 0;
        $video = null;
        $videosBefore = 0;
        foreach ($reader->boxes($moov['start'], $moov['start'] + $moov['size']) as $box) {
            if ($box['type'] === 'mvex') {
                // A fragmented file names its keyframes in the fragments.
                return null;
            }
            if ($box['type'] === 'mvhd') {
                $movieTimescale = $this->timescale($reader, $box) ?? 0;
            } elseif ($box['type'] === 'trak' && $video === null) {
                $track = $this->videoTrack($reader, $box);
                if ($track !== null && $videosBefore++ === $videoTrack) {
                    $video = $track;
                }
            }
        }
        if ($video === null || $reader->failure() !== null || $video['timescale'] < 1) {
            return null;
        }
        $edit = $video['elst'] === null ? null : $this->edit($reader, $video['elst'], $video['timescale'], $movieTimescale);
        if ($edit === false) {
            return null;
        }

        return $this->keyframes($reader, $video['tables'], $video['timescale'], $edit);
    }

    /**
     * The tables and the time scale of a track, or null when it is not a video.
     *
     * @param array{type: string, start: int, size: int} $trak
     * @return array{timescale: int, elst: array{type: string, start: int, size: int}|null, tables: array<string, array{type: string, start: int, size: int}>}|null
     */
    private function videoTrack(Mp4BoxReader $reader, array $trak): ?array
    {
        $elst = null;
        $timescale = 0;
        $isVideo = false;
        $tables = [];
        foreach ($reader->boxes($trak['start'], $trak['start'] + $trak['size']) as $box) {
            if ($box['type'] === 'edts') {
                foreach ($reader->boxes($box['start'], $box['start'] + $box['size']) as $child) {
                    $elst = $child['type'] === 'elst' ? $child : $elst;
                }
            }
            if ($box['type'] !== 'mdia') {
                continue;
            }
            foreach ($reader->boxes($box['start'], $box['start'] + $box['size']) as $child) {
                if ($child['type'] === 'mdhd') {
                    $timescale = $this->timescale($reader, $child) ?? 0;
                } elseif ($child['type'] === 'hdlr') {
                    $isVideo = $child['size'] >= 12 && $reader->bytes($child['start'] + 8, 4) === self::VIDEO_HANDLER;
                } elseif ($child['type'] === 'minf') {
                    $tables = $this->sampleTables($reader, $child);
                }
            }
        }

        return $isVideo ? ['timescale' => $timescale, 'elst' => $elst, 'tables' => $tables] : null;
    }

    /**
     * The boxes of a track's sample table by their type. A track may have several sbgp boxes, and
     * the one kept is the group of random access points.
     *
     * @param array{type: string, start: int, size: int} $minf
     * @return array<string, array{type: string, start: int, size: int}>
     */
    private function sampleTables(Mp4BoxReader $reader, array $minf): array
    {
        $tables = [];
        foreach ($reader->boxes($minf['start'], $minf['start'] + $minf['size']) as $stbl) {
            if ($stbl['type'] !== 'stbl') {
                continue;
            }
            foreach ($reader->boxes($stbl['start'], $stbl['start'] + $stbl['size']) as $table) {
                if ($table['type'] !== 'sbgp' || ($table['size'] >= 8 && $reader->bytes($table['start'] + 4, 4) === self::RANDOM_ACCESS_GROUP)) {
                    $tables[$table['type']] = $table;
                }
            }
        }

        return $tables;
    }

    /**
     * The ticks a second of an mvhd or mdhd box, whose version 1 has longer dates before it.
     *
     * @param array{type: string, start: int, size: int} $box
     */
    private function timescale(Mp4BoxReader $reader, array $box): ?int
    {
        $version = $box['size'] >= 24 ? $reader->bytes($box['start'], 1) : null;

        return $version === null ? null : $reader->number($box['start'] + ($version === "\x01" ? 20 : 12));
    }

    /**
     * The part of the video the edit list plays, or false for a list this class does not know:
     * one that joins several parts, or one with a time that cannot be true. Empty entries before
     * the part move the video later. Null means the list changes nothing, as an empty one does.
     *
     * @param array{type: string, start: int, size: int} $elst
     */
    private function edit(Mp4BoxReader $reader, array $elst, int $timescale, int $movieTimescale): Mp4Edit|false|null
    {
        $version = $reader->bytes($elst['start'], 1);
        $wide = $version === "\x01";
        $entries = $reader->tableEntries($elst, 4, $wide ? 5 : 3);
        if ($entries === null || $movieTimescale < 1 && $entries > 0) {
            return false;
        }
        $delay = 0;
        $part = null;
        $position = $elst['start'] + 8;
        for ($i = 0; $i < $entries; $i++) {
            $bytes = $part === null ? $reader->bytes($position, $wide ? 16 : 8) : null;
            if ($bytes === null) {
                return false;
            }
            $position += $wide ? 20 : 12;
            $length = EbmlReader::unsignedInt(substr($bytes, 0, $wide ? 8 : 4));
            $start = EbmlReader::unsignedInt(substr($bytes, $wide ? 8 : 4));
            $start = !$wide && $start > 0x7FFFFFFF ? $start - 0x100000000 : $start;
            $ticks = self::rescale($length, $timescale, $movieTimescale);
            if ($ticks === null || $start < -1 || $start > Mp4Edit::MAX_TICKS) {
                return false;
            }
            if ($start === -1) {
                $delay += $ticks;
                if ($delay > Mp4Edit::MAX_TICKS) {
                    return false;
                }
                continue;
            }
            $part = [$start, $ticks];
        }
        if ($part === null) {
            return $entries === 0 ? null : false;
        }

        return new Mp4Edit($delay, $part[0], $part[1]);
    }

    /** A length in the movie's ticks in the track's own, rounded as ffmpeg rounds it, or null for one that cannot be true. */
    private static function rescale(int $length, int $timescale, int $movieTimescale): ?int
    {
        if ($length < 0 || $length > intdiv(PHP_INT_MAX, $timescale) - $movieTimescale) {
            return null;
        }
        $ticks = intdiv($length * $timescale + intdiv($movieTimescale, 2), $movieTimescale);

        return $ticks <= Mp4Edit::MAX_TICKS ? $ticks : null;
    }

    /** @param array<string, array{type: string, start: int, size: int}> $tables */
    private function keyframes(Mp4BoxReader $reader, array $tables, int $timescale, ?Mp4Edit $edit): ?Mp4Keyframes
    {
        $stsz = $tables['stsz'] ?? $tables['stz2'] ?? null;
        if (!isset($tables['stsd'], $tables['stts']) || $stsz === null || $stsz['size'] < 12) {
            return null;
        }
        $samples = $reader->number($stsz['start'] + 8);
        $descriptions = $tables['stsd']['size'] < 8 ? null : $reader->number($tables['stsd']['start'] + 4);
        // ffmpeg plays only a part of a track that changes its codec settings midway.
        if ($samples === null || $samples < 1 || $samples > self::MAX_SAMPLES || $descriptions !== 1) {
            return null;
        }
        $numbers = Mp4SyncSamples::numbers($reader, $tables, $samples);

        return $numbers === null || $timescale < 1
            ? null
            : Mp4SampleTimes::keyframes($reader, $tables['stts'], $tables['ctts'] ?? null, $samples, $numbers, $edit, $timescale);
    }
}
