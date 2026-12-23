<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\MediaProcessing\MusicTags\Streams;
use App\Streaming\EbmlReader;
use App\Streaming\MatroskaBlock;
use App\Streaming\MatroskaSegment;
use App\Streaming\MediaFileWindow;

/**
 * Ends the subtitle lines of a stretch mkvmerge cut where the stretch's pictures end.
 *
 * mkvmerge keeps the whole length of a line that starts in a stretch and runs past its end, and it
 * appends the next stretch only where the longest track of the one before it ends, so the last picture
 * stood still until the line ended. The length of a line is a number of its own in the file, and a
 * shorter one fits in the same bytes, so it is changed where it stands and nothing is copied.
 *
 * mkvmerge names every line with a length in the index at the end of the file, with its place, so only
 * the index and the lines that run too long are read, whatever the size of the stretch.
 */
class StretchLineEnds
{
    private const int ID_TRACK_ENTRY = 0xAE;
    private const int ID_TRACK_NUMBER = 0xD7;
    private const int ID_TRACK_TYPE = 0x83;
    private const int ID_CUE_POINT = 0xBB;
    private const int ID_CUE_TIME = 0xB3;
    private const int ID_CUE_TRACK_POSITIONS = 0xB7;
    private const int ID_CUE_TRACK = 0xF7;
    private const int ID_CUE_CLUSTER_POSITION = 0xF1;
    private const int ID_CUE_RELATIVE_POSITION = 0xF0;
    private const int ID_CUE_DURATION = 0xB2;

    private const int SUBTITLES = 17;

    private const int READ_AHEAD_BYTES = 4096;

    private const string NOT_WHERE_THE_INDEX_SAYS = 'a line does not stand where its index says';

    /**
     * Ends every subtitle line of the file at `$path` that runs past `$end`, in seconds in the file's
     * own times, there.
     *
     * @return Result<int> How many lines were ended.
     */
    public function endAt(string $path, float $end): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'r+b');
        $size = $handle === false ? false : (fstat($handle)['size'] ?? false);
        if ($handle === false || $size === false) {
            return self::failure($path, PhpErrorMessage::last('no reason was given'));
        }
        $ended = self::endLines($handle, $size, $end);
        $closed = fclose($handle);

        return is_string($ended) || !$closed
            ? self::failure($path, is_string($ended) ? $ended : 'the file could not be closed')
            : Result::successWithInt($ended, '', LogLevel::Debug);
    }

    /**
     * @param resource $handle
     * @return int|string how many lines were ended, or why they could not be
     */
    private static function endLines($handle, int $size, float $end): int|string
    {
        $window = new MediaFileWindow($handle, self::READ_AHEAD_BYTES);
        $opened = MatroskaSegment::open($window, $size);
        $segment = $opened->isSuccess() ? $opened->getValue() : null;
        if ($segment === null) {
            return $opened->isFailure() ? $opened->getMessage() : 'it does not read as a Matroska file';
        }
        $head = self::head($window, $segment, $size);
        if (is_string($head)) {
            return $head;
        }
        $ended = 0;
        foreach (self::linesPast($head['cues'], $head['subtitles'], (int) round($end * 1_000_000_000 / $head['scale'])) as [$position, $within, $left]) {
            $cluster = self::elementAt($window, $segment->start + $position, $size);
            $group = $cluster === null || $cluster['id'] !== MatroskaBlock::ID_CLUSTER ? null : self::elementAt($window, $cluster['start'] + $within, $size);
            if ($group === null || $group['id'] !== MatroskaBlock::ID_BLOCK_GROUP) {
                return self::NOT_WHERE_THE_INDEX_SAYS;
            }
            $data = MatroskaSegment::payload($window, $group['start'], $group['size']);
            if ($data === null) {
                return PhpErrorMessage::last('a read came back short');
            }
            $length = array_find(iterator_to_array(EbmlReader::childSpans($data, 0, strlen($data)), false), static fn(array $field): bool => $field['id'] === MatroskaBlock::ID_BLOCK_DURATION);
            if ($length === null || $length['size'] < 1 || $length['size'] > 8) {
                return self::NOT_WHERE_THE_INDEX_SAYS;
            }
            if (EbmlReader::unsignedInt(substr($data, $length['start'], $length['size'])) <= $left) {
                continue;
            }
            if (fseek($handle, $group['start'] + $length['start']) !== 0 || !Streams::write($handle, substr(pack('J', $left), -$length['size']))) {
                return PhpErrorMessage::last('a write came back short');
            }
            $ended++;
        }

        return $ended;
    }

    /**
     * What the file says before and after its clusters: how long a tick is in nanoseconds, the numbers of its
     * subtitle tracks, and its index, which is empty for a file without one, or why it could not be read.
     *
     * @return array{scale: positive-int, subtitles: list<int>, cues: string}|string
     */
    private static function head(MediaFileWindow $window, MatroskaSegment $segment, int $size): array|string
    {
        $scale = MatroskaSegment::DEFAULT_TIMESTAMP_SCALE;
        $subtitles = [];
        $cues = '';
        $places = [];
        $at = $segment->start;
        while ($at < $segment->end) {
            $element = self::elementAt($window, $at, $size);
            if ($element === null) {
                return 'the element at byte ' . $at . ' could not be read';
            }
            if ($element['id'] === MatroskaBlock::ID_CLUSTER) {
                break;
            }
            if (in_array($element['id'], [MatroskaSegment::ID_SEEK_HEAD, MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS, MatroskaSegment::ID_CUES], true)) {
                $payload = MatroskaSegment::payload($window, $element['start'], $element['size']);
                if ($payload === null) {
                    return PhpErrorMessage::last('a read came back short');
                }
                match ($element['id']) {
                    MatroskaSegment::ID_SEEK_HEAD => $places += $segment->seekPositions($payload, $size),
                    MatroskaSegment::ID_INFO => $scale = MatroskaSegment::timestampScale($payload) ?? $scale,
                    MatroskaSegment::ID_TRACKS => $subtitles = self::subtitleTracks($payload),
                    default => $cues = $payload,
                };
            }
            $at = $element['start'] + $element['size'];
        }
        $indexAt = $places[MatroskaSegment::ID_CUES] ?? null;
        if ($cues === '' && is_int($indexAt)) {
            $index = self::elementAt($window, $indexAt, $size);
            $cues = $index === null || $index['id'] !== MatroskaSegment::ID_CUES ? null : MatroskaSegment::payload($window, $index['start'], $index['size']);
        }

        return $cues === null || $scale < 1 ? 'its index could not be read' : ['scale' => $scale, 'subtitles' => $subtitles, 'cues' => $cues];
    }

    /** @return list<int> */
    private static function subtitleTracks(string $payload): array
    {
        $numbers = [];
        foreach (EbmlReader::children($payload) as $entry) {
            $fields = [];
            foreach ($entry['id'] === self::ID_TRACK_ENTRY ? EbmlReader::children($entry['data']) : [] as $field) {
                $fields[$field['id']] ??= $field['data'];
            }
            if (EbmlReader::unsignedInt($fields[self::ID_TRACK_TYPE] ?? '') === self::SUBTITLES) {
                $numbers[] = EbmlReader::unsignedInt($fields[self::ID_TRACK_NUMBER] ?? '');
            }
        }

        return $numbers;
    }

    /**
     * The lines the index names that run past `$end`, in ticks: the place of each one's cluster in the
     * segment, its own place in the cluster, and the ticks it has left up to `$end`, 1 at least.
     *
     * @param list<int> $subtitles
     * @return \Generator<int, array{int, int, int}>
     */
    private static function linesPast(string $cues, array $subtitles, int $end): \Generator
    {
        // Read in place, because the index of a long film has a point for each keyframe too.
        foreach (EbmlReader::childSpans($cues, 0, strlen($cues)) as $point) {
            if ($point['id'] !== self::ID_CUE_POINT) {
                continue;
            }
            $time = null;
            $lines = [];
            foreach (EbmlReader::childSpans($cues, $point['start'], $point['start'] + $point['size']) as $field) {
                if ($field['id'] === self::ID_CUE_TIME) {
                    $time = EbmlReader::unsignedInt(substr($cues, $field['start'], $field['size']));
                } elseif ($field['id'] === self::ID_CUE_TRACK_POSITIONS) {
                    $values = [];
                    foreach (EbmlReader::childSpans($cues, $field['start'], $field['start'] + $field['size']) as $value) {
                        $values[$value['id']] = EbmlReader::unsignedInt(substr($cues, $value['start'], $value['size']));
                    }
                    $lines[] = $values;
                }
            }
            foreach ($lines as $line) {
                if ($time !== null && in_array($line[self::ID_CUE_TRACK] ?? 0, $subtitles, true) && isset($line[self::ID_CUE_CLUSTER_POSITION], $line[self::ID_CUE_RELATIVE_POSITION])
                    && $time + ($line[self::ID_CUE_DURATION] ?? 0) > $end) {
                    yield [$line[self::ID_CUE_CLUSTER_POSITION], $line[self::ID_CUE_RELATIVE_POSITION], max(1, $end - $time)];
                }
            }
        }
    }

    /** @return array{id: int, start: int, size: int}|null */
    private static function elementAt(MediaFileWindow $window, int $at, int $fileBytes): ?array
    {
        $bytes = $window->read($at, MatroskaSegment::HEADER_BYTES);
        $header = $bytes === null ? null : EbmlReader::elementHeaderAt($bytes, 0);

        return $header === null || $header['size'] === null || $header['size'] > $fileBytes - $at - $header['length']
            ? null
            : ['id' => $header['id'], 'start' => $at + $header['length'], 'size' => $header['size']];
    }

    /** @return Result<never> */
    private static function failure(string $path, string $why): Result
    {
        return Result::fileSystemFailure('Could not end the subtitle lines of a stretch where the stretch ends, in ' . LogText::path($path) . ': ' . $why)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
