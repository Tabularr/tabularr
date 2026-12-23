<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandDeadline;
use App\Core\Process\WindowsLongPath;
use App\MediaProcessing\MusicTags\Streams;
use App\Streaming\EbmlReader;
use App\Streaming\MatroskaBlock;
use App\Streaming\MatroskaSegment;
use App\Streaming\MediaFileWindow;

/**
 * Puts the video one Matroska file holds among the other tracks of a second one, so the picture and
 * the sound of one moment are stored together.
 *
 * FFmpeg cannot do it from two inputs. It lets an input be read only while one of its tracks is the
 * track written least far, and a subtitle track with no line for ten minutes is that track for all
 * ten, so the sound beside it runs on while the video's input waits, and the video is stored minutes
 * behind the sound. A lab guest measured 1,791 seconds (the private
 * verify/exact-cuts-parts-that-play-and-the-review-of-915-2026-12-22).
 *
 * Matroska stores its blocks in clusters, each with the time it starts at, so the merge copies whole
 * clusters of both files in the order of those times and reads no block. It holds one cluster's
 * header at a time, whatever the length of the file. The result has no index, and the caller copies
 * it once more, with FFmpeg or mkvmerge, from this one input, which stores the blocks in their
 * exact order and writes the index.
 *
 * The copy takes as long as the disk needs for a part, which no command's time limit covers, so the
 * time left is asked before each cluster, and a merge that ran out of it fails as a command does.
 *
 * Both files are FFmpeg's own, written with {@see CLUSTERS}, and the video's track has the same number
 * in both, so its blocks need no change.
 */
class MatroskaVideoMerge
{
    /** The muxer options of both files, which end a cluster after half a second, so the merge can place it that near its time. */
    public const array CLUSTERS = ['-cluster_time_limit', '500'];

    private const int ID_CLUSTER = 0x1F43B675;
    private const int ID_TIMESTAMP = 0xE7;
    private const int ID_CRC = 0xBF;
    private const int ID_VOID = 0xEC;
    private const int ID_TRACK_ENTRY = 0xAE;
    private const int ID_TRACK_NUMBER = 0xD7;
    private const int ID_TRACK_TYPE = 0x83;

    private const int ID_CODEC_ID = 0x86;
    private const int ID_CODEC_PRIVATE = 0x63A2;
    private const int ID_CODEC_DELAY = 0x56AA;

    private const int VIDEO = 1;
    private const int AUDIO = 2;
    private const int SUBTITLES = 17;

    private const string HEVC = 'V_MPEGH/ISO/HEVC';

    /** The bytes of an H.265 track's settings before its list of parameter sets, the last of them how many lists follow. */
    private const int HEVC_SETTINGS_BYTES = 23;

    /** Enough of a cluster for its header, a checksum, and its time. */
    private const int CLUSTER_HEAD_BYTES = 48;

    /** How long the last clusters of a merged file are, in milliseconds, whose place {@see merge()} gives. */
    private const int END_MS = 5000;

    private const string OUT_OF_TIME = 'the time limit has passed';

    public function __construct(private readonly CommandDeadline $deadline) {}

    /**
     * The number of the first video track of the Matroska file at `$path`.
     *
     * @return Result<int>
     */
    public function videoTrackNumber(string $path): Result
    {
        $file = $this->open($path);
        if ($file->isFailure()) {
            return $file;
        }
        ['handle' => $handle, 'entries' => $entries] = $file->getValue();
        fclose($handle);
        foreach ($entries as $number => $entry) {
            if ($entry['type'] === self::VIDEO) {
                return Result::successWithInt($number, '', LogLevel::Debug);
            }
        }

        return self::unread($path, 'it lists no video track');
    }

    /**
     * The number of each subtitle track of the Matroska file at `$path`, in the order it lists them.
     *
     * @return Result<list<int>>
     */
    public function subtitleTrackNumbers(string $path): Result
    {
        $file = $this->open($path);
        if ($file->isFailure()) {
            return $file;
        }
        ['handle' => $handle, 'entries' => $entries] = $file->getValue();
        fclose($handle);

        return Result::successWithArray(array_keys(array_filter($entries, static fn(array $entry): bool => $entry['type'] === self::SUBTITLES)), '', LogLevel::Debug);
    }

    /**
     * Writes `$output`, a new file, with every track of `$tracks` but the video track numbered
     * `$number`, which is taken from `$video` with its blocks.
     *
     * With `$setsFromTheFrames` the entry of an H.265 track names no parameter sets, for a file that is
     * copied into a transport stream. The frames re-encoded at a cut and the copied ones each carry
     * their own sets, and the entry can name one of the two alone. FFmpeg puts those it names in front
     * of every keyframe of a transport stream, after the keyframe's own, so every frame after the
     * re-encoded ones was decoded with the wrong sets and its picture broke.
     *
     * `$besides` holds clusters neither file has, which are the subtitle lines at the part's cuts, as
     * {@see SubtitleLinesAtCuts::clusters()} gives them, in the order of their times.
     *
     * The result is the byte the last five seconds of the file start at, which {@see packetsFrom()} reads
     * them from, because the file has no index to find them by.
     *
     * @param list<array{time: int, bytes: string}> $besides
     * @return Result<int>
     */
    public function merge(string $tracks, string $video, int $number, string $output, bool $setsFromTheFrames = false, array $besides = []): Result
    {
        $first = $this->open($tracks);
        if ($first->isFailure()) {
            return $first;
        }
        $second = $this->open($video);
        if ($second->isFailure()) {
            fclose($first->getValue()['handle']);

            return $second;
        }
        $out = @fopen(WindowsLongPath::forPhp($output), 'xb');
        if ($out === false) {
            fclose($first->getValue()['handle']);
            fclose($second->getValue()['handle']);

            return Result::fileSystemFailure('Could not create ' . LogText::path($output) . ': ' . PhpErrorMessage::last('no reason was given'))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $places = [];
        $problem = $this->write($first->getValue(), $second->getValue(), $number, $out, $setsFromTheFrames, $besides, $places);
        $closed = fclose($out);
        fclose($first->getValue()['handle']);
        fclose($second->getValue()['handle']);
        if ($problem !== null || !$closed) {
            $failure = Result::fileSystemFailure('Could not put the video among the other tracks in ' . LogText::path($output) . ': ' . ($problem ?? 'the file could not be closed'))
                ->withCategory(LogCategory::forClass(self::class));

            return $problem === self::OUT_OF_TIME ? WorkStops::mark($failure, $this->deadline->nextStop()) : $failure;
        }

        return Result::successWithInt($places === [] ? 0 : $places[0][1], '', LogLevel::Debug);
    }

    /**
     * Writes `$output`, a new file, with the tracks of the Matroska file at `$path` and the clusters `$fill`
     * gives in the place of its own, whose times are in thousandths of a second.
     *
     * @param \Closure(\Closure(string): void): Result<null> $fill Gives its closure the bytes of each cluster.
     * @return Result<null>
     */
    public function withClusters(string $path, string $output, \Closure $fill): Result
    {
        $opened = $this->open($path);
        if ($opened->isFailure()) {
            return $opened;
        }
        ['handle' => $handle, 'entries' => $entries, 'segment' => $segment] = $opened->getValue();
        $tracks = implode('', array_column($entries, 'bytes'));
        $scale = self::element(MatroskaSegment::ID_TIMESTAMP_SCALE, 8) . pack('J', MatroskaSegment::DEFAULT_TIMESTAMP_SCALE);
        error_clear_last();
        $out = @fopen(WindowsLongPath::forPhp($output), 'xb');
        if ($out === false) {
            fclose($handle);

            return self::linesUnwritten($output);
        }
        $written = Streams::copy($handle, $out, 0, $segment) && Streams::write($out, self::element(MatroskaSegment::ID_SEGMENT, 0));
        fclose($handle);
        $start = ftell($out);
        $written = $written && Streams::write($out, self::element(MatroskaSegment::ID_INFO, strlen($scale)) . $scale . self::element(MatroskaSegment::ID_TRACKS, strlen($tracks)) . $tracks);
        $filled = $fill(static function (string $cluster) use ($out, &$written): void {
            $written = $written && Streams::write($out, $cluster);
        });
        $end = ftell($out);
        $written = $written && $start !== false && $end !== false && fseek($out, $start - 8) === 0 && Streams::write($out, self::size($end - $start));
        $closed = fclose($out);

        return $filled->isFailure() ? $filled : ($written && $closed ? Result::success('', LogLevel::Debug) : self::linesUnwritten($output));
    }

    /** @return Result<never> */
    private static function linesUnwritten(string $output): Result
    {
        return Result::fileSystemFailure('Could not write the subtitle lines of a part to ' . LogText::path($output) . ': ' . self::reason())
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The packets of the merged file at `$path` from byte `$at` on, which {@see merge()} gave: the times of
     * the first video track, those of each audio track, in the order the file lists the tracks, and the
     * time and the length of each subtitle line, null for one that names none, all in seconds. A sound track
     * whose encoder writes a lead-in names how long that is, and each of its blocks is stored that much later
     * than its sound, so that is taken off, as FFprobe does.
     *
     * @return Result<array{video: list<float>, audio: list<list<float>>, lines: list<array{float, float|null}>}>
     */
    public function packetsFrom(string $path, int $at): Result
    {
        $opened = $this->open($path);
        if ($opened->isFailure()) {
            return $opened;
        }
        $file = $opened->getValue();
        $types = array_map(static fn(array $entry): int => $entry['type'], $file['entries']);
        $delays = array_map(static fn(array $entry): float => self::codecDelay($entry['bytes']), $file['entries']);
        $times = [];
        $lines = [];
        for ($cluster = $this->clusterAt($file, max($at, $file['first'])); is_array($cluster); $cluster = $this->clusterAt($file, $cluster['at'] + $cluster['bytes'])) {
            $bytes = $file['window']->read($cluster['at'], $cluster['bytes']);
            $header = $bytes === null || strlen($bytes) !== $cluster['bytes'] ? null : EbmlReader::elementHeaderAt($bytes, 0);
            if ($bytes === null || $header === null) {
                $cluster = 'the cluster at byte ' . $cluster['at'] . ' came back short';
                break;
            }
            foreach (EbmlReader::childSpans($bytes, $header['length'], strlen($bytes)) as $child) {
                $block = $child['id'] === MatroskaBlock::ID_SIMPLE_BLOCK ? $child : null;
                $length = null;
                foreach ($child['id'] === MatroskaBlock::ID_BLOCK_GROUP ? EbmlReader::childSpans($bytes, $child['start'], $child['start'] + $child['size']) : [] as $field) {
                    $block = $field['id'] === MatroskaBlock::ID_BLOCK ? $field : $block;
                    $length = $field['id'] === MatroskaBlock::ID_BLOCK_DURATION ? EbmlReader::unsignedInt(substr($bytes, $field['start'], $field['size'])) / 1000.0 : $length;
                }
                $read = $block === null ? null : MatroskaBlock::header(substr($bytes, $block['start'], 8), $block['size']);
                if ($read === null) {
                    continue;
                }
                $time = ($cluster['time'] + $read['offset']) / 1000.0;
                if (($types[$read['track']] ?? null) === self::SUBTITLES) {
                    $lines[] = [$time, $length];
                } else {
                    $times[$read['track']][] = $time - ($delays[$read['track']] ?? 0.0);
                }
            }
        }
        fclose($file['handle']);
        if (is_string($cluster)) {
            return self::unread($path, $cluster);
        }

        return Result::successWithArray([
            'video' => $times[array_key_first(array_filter($types, static fn(int $type): bool => $type === self::VIDEO)) ?? 0] ?? [],
            'audio' => array_map(static fn(int $number): array => $times[$number] ?? [], array_keys(array_filter($types, static fn(int $type): bool => $type === self::AUDIO))),
            'lines' => $lines,
        ], '', LogLevel::Debug);
    }

    /**
     * @param array{handle: resource, window: MediaFileWindow, path: string, segment: int, end: int, first: int, head: list<array{id: int, at: int, bytes: int}>, entries: array<int, array{type: int, bytes: string}>} $tracks
     * @param array{handle: resource, window: MediaFileWindow, path: string, segment: int, end: int, first: int, head: list<array{id: int, at: int, bytes: int}>, entries: array<int, array{type: int, bytes: string}>} $video
     * @param resource $out
     * @param list<array{time: int, bytes: string}> $besides
     * @param list<array{int, int}> $places The time and the byte of each of the last clusters written.
     * @param-out list<array{int, int}> $places
     * @return ?string why it could not be written, or null
     */
    private function write(array $tracks, array $video, int $number, $out, bool $setsFromTheFrames, array $besides, array &$places): ?string
    {
        if (!isset($tracks['entries'][$number], $video['entries'][$number])) {
            return sprintf('the files do not both hold track %d', $number);
        }
        $entries = '';
        foreach ($tracks['entries'] as $own => $entry) {
            $entries .= match (true) {
                $own !== $number => $entry['bytes'],
                $setsFromTheFrames => self::withoutParameterSets($video['entries'][$number]['bytes']),
                default => $video['entries'][$number]['bytes'],
            };
        }
        // The EBML header, then the Segment, whose size is filled in once everything is written.
        if (!Streams::copy($tracks['handle'], $out, 0, $tracks['segment'])
            || !Streams::write($out, self::element(MatroskaSegment::ID_SEGMENT, 0))) {
            return self::reason();
        }
        $start = ftell($out);
        foreach ($tracks['head'] as $element) {
            $written = $element['id'] === MatroskaSegment::ID_TRACKS
                ? Streams::write($out, self::element(MatroskaSegment::ID_TRACKS, strlen($entries)) . $entries)
                : Streams::copy($tracks['handle'], $out, $element['at'], $element['bytes']);
            if (!$written) {
                return self::reason();
            }
        }
        // The tags of the video track, which name it by the ID in its own entry.
        foreach ($video['head'] as $element) {
            if ($element['id'] === MatroskaSegment::ID_TAGS && !Streams::copy($video['handle'], $out, $element['at'], $element['bytes'])) {
                return self::reason();
            }
        }
        $problem = $this->clusters($tracks, $video, $out, $besides, $places);
        if ($problem !== null) {
            return $problem;
        }
        $end = ftell($out);
        if ($start === false || $end === false || fseek($out, $start - 8) !== 0 || !Streams::write($out, self::size($end - $start))) {
            return self::reason();
        }

        return null;
    }

    /**
     * Copies the clusters of both files in the order of their times, the video's first where two start
     * at the same time, with those of `$besides` before any that starts when they do or later.
     *
     * @param array{handle: resource, window: MediaFileWindow, path: string, segment: int, end: int, first: int, head: list<array{id: int, at: int, bytes: int}>, entries: array<int, array{type: int, bytes: string}>} $tracks
     * @param array{handle: resource, window: MediaFileWindow, path: string, segment: int, end: int, first: int, head: list<array{id: int, at: int, bytes: int}>, entries: array<int, array{type: int, bytes: string}>} $video
     * @param resource $out
     * @param list<array{time: int, bytes: string}> $besides
     * @param list<array{int, int}> $places
     * @param-out list<array{int, int}> $places
     */
    private function clusters(array $tracks, array $video, $out, array $besides, array &$places): ?string
    {
        $sound = $this->clusterAt($tracks, $tracks['first']);
        $picture = $this->clusterAt($video, $video['first']);
        while (is_array($sound) || is_array($picture)) {
            $left = $this->deadline->secondsLeft();
            if ($left !== null && $left <= 0.0) {
                return self::OUT_OF_TIME;
            }
            $time = min(is_array($sound) ? $sound['time'] : PHP_INT_MAX, is_array($picture) ? $picture['time'] : PHP_INT_MAX);
            while ($besides !== [] && $besides[0]['time'] <= $time) {
                if (!Streams::write($out, array_shift($besides)['bytes'])) {
                    return self::reason();
                }
            }
            $takesPicture = is_array($picture) && (!is_array($sound) || $picture['time'] <= $sound['time']);
            $file = $takesPicture ? $video : $tracks;
            $cluster = $takesPicture ? $picture : $sound;
            $places[] = [$time, (int) ftell($out)];
            while ($places[0][0] < $time - self::END_MS) {
                array_shift($places);
            }
            if (!is_array($cluster) || !Streams::copy($file['handle'], $out, $cluster['at'], $cluster['bytes'])) {
                return self::reason();
            }
            $next = $this->clusterAt($file, $cluster['at'] + $cluster['bytes']);
            if ($takesPicture) {
                $picture = $next;
            } else {
                $sound = $next;
            }
        }
        foreach ($besides as $cluster) {
            if (!Streams::write($out, $cluster['bytes'])) {
                return self::reason();
            }
        }

        return $sound ?? $picture;
    }

    /**
     * The first cluster at or after a place of a file, null when none follows, or why the place could
     * not be read.
     *
     * @param array{window: MediaFileWindow, end: int, ...} $file
     * @return array{at: int, bytes: int, time: int}|string|null
     */
    private function clusterAt(array $file, int $at): array|string|null
    {
        while ($at < $file['end']) {
            $head = $file['window']->read($at, self::CLUSTER_HEAD_BYTES);
            $header = $head === null ? null : EbmlReader::elementHeaderAt($head, 0);
            if ($head === null || $header === null || $header['size'] === null || $header['size'] > $file['end'] - $at - $header['length']) {
                return 'the element at byte ' . $at . ' of a working file could not be read';
            }
            $bytes = $header['length'] + $header['size'];
            if ($header['id'] !== self::ID_CLUSTER) {
                $at += $bytes;
                continue;
            }
            foreach (EbmlReader::childSpans($head, $header['length'], min(strlen($head), $bytes)) as $child) {
                if ($child['id'] === self::ID_TIMESTAMP) {
                    return ['at' => $at, 'bytes' => $bytes, 'time' => EbmlReader::unsignedInt(substr($head, $child['start'], $child['size']))];
                }
                if ($child['id'] !== self::ID_CRC) {
                    break;
                }
            }

            return 'the cluster at byte ' . $at . ' of a working file has no time';
        }

        return null;
    }

    /**
     * Opens a file FFmpeg wrote, with what stands before its first cluster and its track entries by
     * their numbers. What only that file's own layout needs, which is its index of places, its padding,
     * and its checksums, is left out.
     *
     * @return Result<array{handle: resource, window: MediaFileWindow, path: string, segment: int, end: int, first: int, head: list<array{id: int, at: int, bytes: int}>, entries: array<int, array{type: int, bytes: string}>}>
     */
    private function open(string $path): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        $size = $handle === false ? false : (fstat($handle)['size'] ?? false);
        if ($handle === false || $size === false) {
            return self::unread($path, self::reason());
        }
        $window = new MediaFileWindow($handle, self::CLUSTER_HEAD_BYTES);
        $opened = MatroskaSegment::open($window, $size);
        $segment = $opened->isSuccess() ? $opened->getValue() : null;
        $head = [];
        $entries = [];
        $at = $segment->start ?? 0;
        while ($segment !== null && $at < $segment->end) {
            $bytes = $window->read($at, MatroskaSegment::HEADER_BYTES);
            $header = $bytes === null ? null : EbmlReader::elementHeaderAt($bytes, 0);
            if ($header === null || $header['size'] === null || $header['size'] > $segment->end - $at - $header['length']) {
                $segment = null;
                break;
            }
            if ($header['id'] === self::ID_CLUSTER) {
                break;
            }
            if ($header['id'] === MatroskaSegment::ID_TRACKS) {
                $entries = self::trackEntries((string) MatroskaSegment::payload($window, $at + $header['length'], $header['size']));
            }
            if (!in_array($header['id'], [MatroskaSegment::ID_SEEK_HEAD, MatroskaSegment::ID_CUES, self::ID_VOID, self::ID_CRC], true)) {
                $head[] = ['id' => $header['id'], 'at' => $at, 'bytes' => $header['length'] + $header['size']];
            }
            $at += $header['length'] + $header['size'];
        }
        if ($segment === null || $entries === []) {
            fclose($handle);

            return self::unread($path, $opened->isFailure() ? $opened->getMessage() : 'it does not read as a Matroska file');
        }

        return Result::successWithArray([
            'handle' => $handle, 'window' => $window, 'path' => $path, 'segment' => $segment->position,
            'end' => $segment->end, 'first' => $at, 'head' => $head, 'entries' => $entries,
        ], '', LogLevel::Debug);
    }

    /**
     * @return array<int, array{type: int, bytes: string}> each track's whole entry and its type, by its number
     */
    private static function trackEntries(string $payload): array
    {
        $entries = [];
        foreach (EbmlReader::children($payload) as $child) {
            if ($child['id'] !== self::ID_TRACK_ENTRY) {
                continue;
            }
            $fields = [];
            foreach (EbmlReader::children($child['data']) as $field) {
                $fields[$field['id']] ??= $field['data'];
            }
            $entries[EbmlReader::unsignedInt($fields[self::ID_TRACK_NUMBER] ?? '')] = [
                'type' => EbmlReader::unsignedInt($fields[self::ID_TRACK_TYPE] ?? ''),
                'bytes' => self::element(self::ID_TRACK_ENTRY, strlen($child['data'])) . $child['data'],
            ];
        }

        return $entries;
    }

    /** How much later than its sound a track with the entry `$entry` stores its blocks, in seconds. */
    private static function codecDelay(string $entry): float
    {
        $header = EbmlReader::elementHeaderAt($entry, 0);
        $delay = array_find(iterator_to_array(EbmlReader::children(substr($entry, $header['length'] ?? 0)), false), static fn(array $field): bool => $field['id'] === self::ID_CODEC_DELAY);

        return $delay === null ? 0.0 : EbmlReader::unsignedInt($delay['data']) / 1_000_000_000;
    }

    /** The entry of an H.265 track without the parameter sets its settings list, and any other entry as it is. */
    private static function withoutParameterSets(string $entry): string
    {
        $header = EbmlReader::elementHeaderAt($entry, 0);
        $fields = '';
        $codec = '';
        foreach (EbmlReader::children(substr($entry, $header['length'] ?? 0)) as $field) {
            $data = $field['data'];
            if ($field['id'] === self::ID_CODEC_ID) {
                $codec = rtrim($data, "\0");
            }
            if ($field['id'] === self::ID_CODEC_PRIVATE && strlen($data) > self::HEVC_SETTINGS_BYTES) {
                $data = substr($data, 0, self::HEVC_SETTINGS_BYTES - 1) . "\0";
            }
            $fields .= self::element($field['id'], strlen($data)) . $data;
        }

        return $codec === self::HEVC ? self::element(self::ID_TRACK_ENTRY, strlen($fields)) . $fields : $entry;
    }

    /** The ID and the size an element starts with, the size always in eight bytes. */
    public static function element(int $id, int $size): string
    {
        return ltrim(pack('N', $id), "\0") . self::size($size);
    }

    private static function size(int $size): string
    {
        return "\x01" . substr(pack('J', $size), 1);
    }

    private static function reason(): string
    {
        return PhpErrorMessage::last('a read or a write came back short');
    }

    /** @return Result<never> */
    private static function unread(string $path, string $why): Result
    {
        return Result::parsingFailure('Could not read the working file ' . LogText::path($path) . ', because ' . $why)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
