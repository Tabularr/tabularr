<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;
use App\Streaming\EbmlReader;
use App\Streaming\MatroskaBlock;
use App\Streaming\MatroskaSegment;
use App\Streaming\MediaFileWindow;

/**
 * Reads the blocks of subtitle tracks of a Matroska file by the positions its Cues give, rather than the
 * whole file: one small read of each cluster's start for its timestamp, and one read of each block,
 * with a second for a block larger than that read.
 *
 * mkvmerge writes a cue for every block of a subtitle track, with the cluster it is in and its place in
 * that cluster, and a statistics tag with the track's number of frames. The read takes the index only
 * when all of these hold for every asked track, and otherwise says why, so the caller reads the whole
 * file instead: the track's codec is one {@see MkvExtractFormat} writes, its content encoding is none,
 * zlib, or header stripping on its blocks alone, the Cues give the cluster and the place in it of as
 * many blocks as its NUMBER_OF_FRAMES tag counts, every one of those places holds a SimpleBlock or a
 * BlockGroup of the track with one frame in it, the text of a text track is UTF-8 with no NUL byte
 * and no byte order mark at the start of a block, and a VobSub track has a language and an index
 * header {@see MkvExtractFormat::problem()} accepts.
 */
final class MatroskaSubtitleIndex
{
    private const int ID_TRACK_ENTRY = 0xAE;
    private const int ID_TRACK_NUMBER = 0xD7;
    private const int ID_TRACK_UID = 0x73C5;
    private const int ID_TRACK_TYPE = 0x83;
    private const int ID_CODEC_ID = 0x86;
    private const int ID_CODEC_PRIVATE = 0x63A2;
    private const int ID_LANGUAGE = 0x22B59C;
    private const int ID_LANGUAGE_IETF = 0x22B59D;
    private const int ID_DEFAULT_DURATION = 0x23E383;
    private const int ID_CONTENT_ENCODINGS = 0x6D80;
    private const int ID_CONTENT_ENCODING = 0x6240;
    private const int ID_CONTENT_ENCODING_SCOPE = 0x5032;
    private const int ID_CONTENT_ENCODING_TYPE = 0x5033;
    private const int ID_CONTENT_COMPRESSION = 0x5034;
    private const int ID_CONTENT_COMP_ALGO = 0x4254;
    private const int ID_CONTENT_COMP_SETTINGS = 0x4255;
    private const int ID_TAG = 0x7373;
    private const int ID_TARGETS = 0x63C0;
    private const int ID_TAG_TRACK_UID = 0x63C5;
    private const int ID_SIMPLE_TAG = 0x67C8;
    private const int ID_TAG_NAME = 0x45A3;
    private const int ID_TAG_STRING = 0x4487;
    private const int ID_CUE_POINT = 0xBB;
    private const int ID_CUE_TRACK_POSITIONS = 0xB7;
    private const int ID_CUE_TRACK = 0xF7;
    private const int ID_CUE_CLUSTER_POSITION = 0xF1;
    private const int ID_CUE_RELATIVE_POSITION = 0xF0;

    private const int TRACK_TYPE_SUBTITLE = 0x11;

    /** The block scope of a content encoding, the only one the read undoes. */
    private const int SCOPE_BLOCK = 1;

    /** The bytes each read of the header and index brings in, and of a cluster's start, which holds its timestamp. */
    private const int READ_AHEAD_BYTES = 4096;

    /** The bytes each read of a block brings in, which holds a text block or most PGS display sets whole. */
    private const int BLOCK_READ_AHEAD_BYTES = 32768;

    /** How many top-level elements are stepped over before the first cluster. */
    private const int MAX_TOP_LEVEL_ELEMENTS = 1000;

    /** How many children of a cluster are read for its timestamp, which mkvmerge writes first. */
    private const int MAX_CLUSTER_FIELDS = 16;

    /** The bytes one header read asks for, enough for an element header and a block header. */
    private const int HEADER_BYTES = 32;

    /**
     * Reads every block of each asked track, the tracks named by mkvmerge's ids, and hands each frame
     * on as it is read, or says why the index cannot give them. `$onStart` is told the tracks once the
     * index is found to hold every block, before any block is read, and `$onFrame` is given each
     * block's frame with its track's id, in the order of the file. Either stops the read by answering
     * false. A read that ends partway, by a block the index way cannot take or by a callback, says
     * why, and the caller then reads the whole file instead.
     *
     * @param list<int> $trackIds
     * @param \Closure(array<int, MatroskaSubtitleTrack>): bool $onStart
     * @param \Closure(int, MatroskaSubtitleFrame): bool $onFrame
     * @param int $maxBytes The most bytes the blocks may hold once their encoding is undone, past which
     *     the read is left to the whole file, whose tool the caller stops at the same size.
     */
    public function read(string $path, array $trackIds, \Closure $onStart, \Closure $onFrame, int $maxBytes = PHP_INT_MAX): IndexedSubtitleRead
    {
        if ($trackIds === []) {
            return IndexedSubtitleRead::notByTheIndex('no track was asked for');
        }
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return IndexedSubtitleRead::notByTheIndex('the file could not be opened');
        }
        try {
            $stat = fstat($handle);
            if ($stat === false) {
                return IndexedSubtitleRead::notByTheIndex('the size of the file could not be read');
            }
            stream_set_read_buffer($handle, 0);
            $window = new MediaFileWindow($handle, self::READ_AHEAD_BYTES);
            $blockWindow = new MediaFileWindow($handle, self::BLOCK_READ_AHEAD_BYTES);
            $read = $this->readFrom($window, $blockWindow, $stat['size'], array_values(array_unique($trackIds)), $onStart, $onFrame, $maxBytes);

            return $read instanceof IndexedSubtitleRead ? $read : IndexedSubtitleRead::notByTheIndex($read, $window->bytesRead() + $blockWindow->bytesRead());
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param list<int> $trackIds
     * @param \Closure(array<int, MatroskaSubtitleTrack>): bool $onStart
     * @param \Closure(int, MatroskaSubtitleFrame): bool $onFrame
     * @return IndexedSubtitleRead|string the read, or why the index cannot give it
     */
    private function readFrom(MediaFileWindow $window, MediaFileWindow $blockWindow, int $fileBytes, array $trackIds, \Closure $onStart, \Closure $onFrame, int $maxBytes): IndexedSubtitleRead|string
    {
        $opened = MatroskaSegment::open($window, $fileBytes);
        $segment = $opened->isSuccess() ? $opened->getValue() : null;
        if ($segment === null) {
            return 'the file does not read as a Matroska file';
        }
        $elements = $this->topLevel($window, $fileBytes, $segment);
        if (!isset($elements[MatroskaSegment::ID_TRACKS])) {
            return 'the file names no tracks';
        }
        if (!isset($elements[MatroskaSegment::ID_CUES])) {
            return 'the file has no index';
        }
        $scale = MatroskaSegment::timestampScale($elements[MatroskaSegment::ID_INFO] ?? '') ?? MatroskaSegment::DEFAULT_TIMESTAMP_SCALE;
        if ($scale <= 0) {
            return 'its timestamp scale is not a positive number';
        }
        $tracks = [];
        $entries = $this->trackEntries($elements[MatroskaSegment::ID_TRACKS]);
        foreach ($trackIds as $id) {
            $track = $entries[$id] ?? null;
            if ($track === null) {
                return 'the file has no subtitle track numbered ' . $id;
            }
            if (!MkvExtractFormat::takes($track->codecId)) {
                return 'the index way does not write the ' . $track->codecId . ' codec of track ' . $id;
            }
            $problem = MkvExtractFormat::problem($track);
            if ($problem !== null) {
                return $problem;
            }
            if ($track->encodingProblem !== '') {
                return 'track ' . $id . ' ' . $track->encodingProblem;
            }
            if (MkvExtractFormat::isText($track->codecId) && !self::isText($track->codecPrivate, false)) {
                return 'the header of track ' . $id . ' is not UTF-8 text';
            }
            $tracks[$track->number] = $track;
        }
        $frameCounts = $this->frameCounts($elements[MatroskaSegment::ID_TAGS] ?? '');
        $positions = $this->cuePositions($elements[MatroskaSegment::ID_CUES], array_keys($tracks));
        if (is_string($positions)) {
            return $positions;
        }
        foreach ($tracks as $number => $track) {
            $count = $frameCounts[$track->uid] ?? null;
            if ($count === null) {
                return 'track ' . $track->id . ' has no NUMBER_OF_FRAMES statistics tag';
            }
            $named = count($positions[$number] ?? []);
            if ($named !== $count) {
                return 'the index names ' . CountFormatter::format($named) . ' of the ' . CountFormatter::withNoun($count, 'block', 'blocks') . ' of track ' . $track->id;
            }
        }

        $byId = [];
        foreach ($tracks as $track) {
            $byId[$track->id] = $track;
        }
        if (!$onStart($byId)) {
            return 'the read was stopped before its first block';
        }

        return $this->readBlocks($window, $blockWindow, $fileBytes, $segment, $scale, $tracks, $positions, $onFrame, $maxBytes);
    }

    /**
     * The payloads of the SeekHead, Info, Tracks, Tags, and Cues, by their IDs, from the walk up to the
     * first cluster and from the places the SeekHeads name.
     *
     * @return array<int, string>
     */
    private function topLevel(MediaFileWindow $window, int $fileBytes, MatroskaSegment $segment): array
    {
        $wanted = [MatroskaSegment::ID_INFO, MatroskaSegment::ID_TRACKS, MatroskaSegment::ID_TAGS, MatroskaSegment::ID_CUES];
        $found = [];
        $seekPositions = [];
        $position = $segment->start;
        for ($i = 0; $i < self::MAX_TOP_LEVEL_ELEMENTS && $position < $segment->end; $i++) {
            $element = $this->elementAt($window, $position, $fileBytes);
            if ($element === null || $element['id'] === MatroskaBlock::ID_CLUSTER) {
                break;
            }
            if ($element['id'] === MatroskaSegment::ID_SEEK_HEAD || in_array($element['id'], $wanted, true)) {
                $payload = MatroskaSegment::payload($window, $element['dataStart'], $element['size']);
                if ($payload === null) {
                    break;
                }
                if ($element['id'] === MatroskaSegment::ID_SEEK_HEAD) {
                    $seekPositions += $segment->seekPositions($payload, $fileBytes);
                } else {
                    $found[$element['id']] ??= $payload;
                }
            }
            $position = $element['dataStart'] + $element['size'];
        }
        $followed = [];
        while (is_int($seekPositions[MatroskaSegment::ID_SEEK_HEAD] ?? null) && !isset($followed[$seekPositions[MatroskaSegment::ID_SEEK_HEAD]])) {
            $at = $seekPositions[MatroskaSegment::ID_SEEK_HEAD];
            $followed[$at] = true;
            unset($seekPositions[MatroskaSegment::ID_SEEK_HEAD]);
            $payload = $this->payloadOf($window, $at, MatroskaSegment::ID_SEEK_HEAD, $fileBytes);
            if ($payload !== null) {
                $seekPositions += $segment->seekPositions($payload, $fileBytes);
            }
        }
        foreach ($wanted as $id) {
            $at = $seekPositions[$id] ?? null;
            if (!isset($found[$id]) && is_int($at)) {
                $payload = $this->payloadOf($window, $at, $id, $fileBytes);
                if ($payload !== null) {
                    $found[$id] = $payload;
                }
            }
        }

        return $found;
    }

    /** The payload of the element at a position, null when another element or none is there. */
    private function payloadOf(MediaFileWindow $window, int $position, int $id, int $fileBytes): ?string
    {
        $element = $this->elementAt($window, $position, $fileBytes);
        if ($element === null || $element['id'] !== $id) {
            return null;
        }

        return MatroskaSegment::payload($window, $element['dataStart'], $element['size']);
    }

    /**
     * The element header at a position, null when it cannot be read or decoded, has no size, or runs
     * past the end of the file.
     *
     * @return array{id: int, size: int, dataStart: int}|null
     */
    private function elementAt(MediaFileWindow $window, int $position, int $fileBytes): ?array
    {
        $head = $window->read($position, self::HEADER_BYTES);
        $header = $head === null ? null : EbmlReader::elementHeaderAt($head, 0);
        if ($header === null || $header['size'] === null) {
            return null;
        }
        $dataStart = $position + $header['length'];
        if ($header['size'] > $fileBytes - $dataStart) {
            return null;
        }

        return ['id' => $header['id'], 'size' => $header['size'], 'dataStart' => $dataStart];
    }

    /**
     * The subtitle tracks by mkvmerge's id, which is the place of the track entry counted from 0.
     *
     * @return array<int, MatroskaSubtitleTrack>
     */
    private function trackEntries(string $payload): array
    {
        $tracks = [];
        $id = 0;
        foreach (EbmlReader::children($payload) as $entry) {
            if ($entry['id'] !== self::ID_TRACK_ENTRY) {
                continue;
            }
            $fields = ['number' => null, 'uid' => null, 'type' => null, 'codec' => '', 'private' => '', 'duration' => 0, 'encodings' => null, 'language' => null, 'ietf' => null];
            foreach (EbmlReader::children($entry['data']) as $field) {
                match ($field['id']) {
                    self::ID_TRACK_NUMBER => $fields['number'] = EbmlReader::unsignedInt($field['data']),
                    self::ID_TRACK_UID => $fields['uid'] = EbmlReader::unsignedInt($field['data']),
                    self::ID_TRACK_TYPE => $fields['type'] = EbmlReader::unsignedInt($field['data']),
                    self::ID_CODEC_ID => $fields['codec'] = rtrim($field['data'], "\0"),
                    self::ID_CODEC_PRIVATE => $fields['private'] = $field['data'],
                    self::ID_DEFAULT_DURATION => $fields['duration'] = EbmlReader::unsignedInt($field['data']),
                    self::ID_CONTENT_ENCODINGS => $fields['encodings'] = $field['data'],
                    self::ID_LANGUAGE => $fields['language'] = self::ebmlString($field['data']),
                    self::ID_LANGUAGE_IETF => $fields['ietf'] = self::ebmlString($field['data']),
                    default => null,
                };
            }
            if ($fields['type'] === self::TRACK_TYPE_SUBTITLE && $fields['number'] !== null && $fields['uid'] !== null) {
                $encoding = self::encoding($fields['encodings']);
                if ($fields['duration'] < 0 || $fields['duration'] > intdiv(PHP_INT_MAX, 20)) {
                    $encoding['problem'] = 'has a default duration too long for a time to hold';
                }
                $tracks[$id] = new MatroskaSubtitleTrack(
                    $id,
                    $fields['number'],
                    $fields['uid'],
                    $fields['codec'],
                    $fields['private'],
                    max(0, $fields['duration']),
                    $encoding['compression'],
                    $encoding['header'],
                    $encoding['problem'],
                    $fields['language'],
                    $fields['ietf'],
                );
            }
            $id++;
        }

        return $tracks;
    }

    /**
     * A string element as libebml reads it, up to its first NUL byte, false where bytes other than NUL
     * follow that byte, which mkvextract would leave out.
     */
    private static function ebmlString(string $data): string|false
    {
        $nul = strpos($data, "\0");
        if ($nul === false) {
            return $data;
        }

        return trim(substr($data, $nul), "\0") === '' ? substr($data, 0, $nul) : false;
    }

    /**
     * The compression a track's ContentEncodings name, and why the read cannot undo it when it cannot.
     *
     * @return array{compression: int, header: string, problem: string}
     */
    private static function encoding(?string $payload): array
    {
        $none = ['compression' => MatroskaSubtitleTrack::NO_COMPRESSION, 'header' => '', 'problem' => ''];
        if ($payload === null) {
            return $none;
        }
        $encodings = [];
        foreach (EbmlReader::children($payload) as $child) {
            if ($child['id'] === self::ID_CONTENT_ENCODING) {
                $encodings[] = $child['data'];
            }
        }
        if ($encodings === []) {
            return $none;
        }
        if (count($encodings) > 1) {
            return ['compression' => MatroskaSubtitleTrack::NO_COMPRESSION, 'header' => '', 'problem' => 'has more than one content encoding'];
        }
        $scope = self::SCOPE_BLOCK;
        $type = 0;
        $algorithm = null;
        $header = '';
        foreach (EbmlReader::children($encodings[0]) as $field) {
            if ($field['id'] === self::ID_CONTENT_ENCODING_SCOPE) {
                $scope = EbmlReader::unsignedInt($field['data']);
            } elseif ($field['id'] === self::ID_CONTENT_ENCODING_TYPE) {
                $type = EbmlReader::unsignedInt($field['data']);
            } elseif ($field['id'] === self::ID_CONTENT_COMPRESSION) {
                $algorithm = 0;
                foreach (EbmlReader::children($field['data']) as $setting) {
                    if ($setting['id'] === self::ID_CONTENT_COMP_ALGO) {
                        $algorithm = EbmlReader::unsignedInt($setting['data']);
                    } elseif ($setting['id'] === self::ID_CONTENT_COMP_SETTINGS) {
                        $header = $setting['data'];
                    }
                }
            }
        }
        $problem = match (true) {
            $type !== 0 => 'is encrypted',
            $scope !== self::SCOPE_BLOCK => 'is encoded beyond its blocks',
            $algorithm !== MatroskaSubtitleTrack::ZLIB && $algorithm !== MatroskaSubtitleTrack::HEADER_STRIPPING => 'is compressed in a way the index way does not undo',
            default => '',
        };

        return ['compression' => $algorithm ?? MatroskaSubtitleTrack::NO_COMPRESSION, 'header' => $header, 'problem' => $problem];
    }

    /**
     * Each track's NUMBER_OF_FRAMES statistics tag, by the track's UID.
     *
     * @return array<int, int>
     */
    private function frameCounts(string $payload): array
    {
        $counts = [];
        foreach (EbmlReader::children($payload) as $tag) {
            if ($tag['id'] !== self::ID_TAG) {
                continue;
            }
            $uids = [];
            $frames = null;
            foreach (EbmlReader::children($tag['data']) as $field) {
                if ($field['id'] === self::ID_TARGETS) {
                    foreach (EbmlReader::children($field['data']) as $target) {
                        if ($target['id'] === self::ID_TAG_TRACK_UID) {
                            $uids[] = EbmlReader::unsignedInt($target['data']);
                        }
                    }
                } elseif ($field['id'] === self::ID_SIMPLE_TAG) {
                    $frames ??= self::numberOfFrames($field['data']);
                }
            }
            if ($frames === null) {
                continue;
            }
            foreach ($uids as $uid) {
                $counts[$uid] ??= $frames;
            }
        }

        return $counts;
    }

    private static function numberOfFrames(string $simpleTag): ?int
    {
        $name = null;
        $value = null;
        foreach (EbmlReader::children($simpleTag) as $field) {
            if ($field['id'] === self::ID_TAG_NAME) {
                $name = rtrim($field['data'], "\0");
            } elseif ($field['id'] === self::ID_TAG_STRING) {
                $value = rtrim($field['data'], "\0");
            }
        }

        return $name === 'NUMBER_OF_FRAMES' && $value !== null && preg_match('/^\d{1,18}$/', $value) === 1 ? (int) $value : null;
    }

    /**
     * The distinct places the Cues give for the blocks of each track, by track number, each the
     * cluster's position in the Segment and the block's place in the cluster's payload.
     *
     * @param list<int> $numbers
     * @return array<int, array<string, array{cluster: int, relative: int}>>|string the places, or why they cannot serve
     */
    private function cuePositions(string $payload, array $numbers): array|string
    {
        $positions = [];
        foreach (EbmlReader::childSpans($payload, 0, strlen($payload)) as $point) {
            if ($point['id'] !== self::ID_CUE_POINT) {
                continue;
            }
            foreach (EbmlReader::childSpans($payload, $point['start'], $point['start'] + $point['size']) as $field) {
                if ($field['id'] !== self::ID_CUE_TRACK_POSITIONS) {
                    continue;
                }
                $track = null;
                $cluster = null;
                $relative = null;
                foreach (EbmlReader::childSpans($payload, $field['start'], $field['start'] + $field['size']) as $value) {
                    $bytes = substr($payload, $value['start'], $value['size']);
                    match ($value['id']) {
                        self::ID_CUE_TRACK => $track = EbmlReader::unsignedInt($bytes),
                        self::ID_CUE_CLUSTER_POSITION => $cluster = EbmlReader::boundedInt($bytes, PHP_INT_MAX >> 1),
                        self::ID_CUE_RELATIVE_POSITION => $relative = EbmlReader::boundedInt($bytes, PHP_INT_MAX >> 1),
                        default => null,
                    };
                }
                if ($track === null || !in_array($track, $numbers, true)) {
                    continue;
                }
                if ($cluster === null || $relative === null) {
                    return 'the index names a block of track number ' . $track . ' without its place in its cluster';
                }
                $positions[$track][$cluster . ':' . $relative] = ['cluster' => $cluster, 'relative' => $relative];
            }
        }

        return $positions;
    }

    /**
     * Reads every named block in the order of the file, as mkvextract meets them, and hands each
     * frame on.
     *
     * @param array<int, MatroskaSubtitleTrack> $tracks by track number
     * @param array<int, array<string, array{cluster: int, relative: int}>> $positions
     * @param \Closure(int, MatroskaSubtitleFrame): bool $onFrame
     * @return IndexedSubtitleRead|string
     */
    private function readBlocks(MediaFileWindow $window, MediaFileWindow $blockWindow, int $fileBytes, MatroskaSegment $segment, int $scale, array $tracks, array $positions, \Closure $onFrame, int $maxBytes): IndexedSubtitleRead|string
    {
        $blocks = [];
        foreach ($positions as $number => $places) {
            foreach ($places as $place) {
                $blocks[] = [$segment->start + $place['cluster'], $place['relative'], $number];
            }
        }
        sort($blocks);

        $clusters = [];
        $bytes = 0;
        foreach ($blocks as [$clusterPosition, $relative, $number]) {
            $track = $tracks[$number];
            $cluster = $clusters[$clusterPosition] ??= $this->cluster($window, $clusterPosition, $fileBytes, $segment->end, $scale);
            if (is_string($cluster)) {
                return $cluster;
            }
            $frame = $this->frame($blockWindow, $cluster['dataStart'] + $relative, $cluster, $track, $fileBytes, $scale);
            if (is_string($frame)) {
                return $frame;
            }
            $bytes += strlen($frame->data);
            if ($bytes > $maxBytes) {
                return 'the blocks hold more than the read may write';
            }
            if (!$onFrame($track->id, $frame)) {
                return 'the read was stopped at a block of track ' . $track->id;
            }
        }

        $read = [];
        foreach ($tracks as $track) {
            $read[$track->id] = $track;
        }

        return IndexedSubtitleRead::read($read, count($blocks), $window->bytesRead() + $blockWindow->bytesRead());
    }

    /**
     * A cluster's payload start and end and its timestamp, or why it cannot be read.
     *
     * @return array{dataStart: int, end: int, ticks: int}|string
     */
    private function cluster(MediaFileWindow $window, int $position, int $fileBytes, int $segmentEnd, int $scale): array|string
    {
        $head = $window->read($position, self::HEADER_BYTES);
        $header = $head === null ? null : EbmlReader::elementHeaderAt($head, 0);
        if ($header === null || $header['id'] !== MatroskaBlock::ID_CLUSTER) {
            return 'the index names a cluster at byte ' . CountFormatter::format($position) . ' where there is none';
        }
        $dataStart = $position + $header['length'];
        $end = $header['size'] === null ? $segmentEnd : min($fileBytes, $dataStart + $header['size']);
        $child = $dataStart;
        for ($i = 0; $i < self::MAX_CLUSTER_FIELDS && $child < $end; $i++) {
            $element = $this->elementAt($window, $child, $fileBytes);
            if ($element === null) {
                break;
            }
            if ($element['id'] === MatroskaBlock::ID_CLUSTER_TIMESTAMP) {
                $value = $element['size'] <= 8 ? $window->read($element['dataStart'], $element['size']) : null;
                $ticks = $value === null ? null : EbmlReader::boundedInt($value, self::maxTicks($scale));

                return $ticks === null
                    ? 'the cluster at byte ' . CountFormatter::format($position) . ' has a timestamp that cannot be read'
                    : ['dataStart' => $dataStart, 'end' => $end, 'ticks' => $ticks];
            }
            $child = $element['dataStart'] + $element['size'];
        }

        return 'the cluster at byte ' . CountFormatter::format($position) . ' has no timestamp before its blocks';
    }

    /**
     * The frame of the block at a position, or why it is not a block of the track with one frame.
     *
     * @param array{dataStart: int, end: int, ticks: int} $cluster
     */
    private function frame(MediaFileWindow $window, int $position, array $cluster, MatroskaSubtitleTrack $track, int $fileBytes, int $scale): MatroskaSubtitleFrame|string
    {
        $wrong = 'a place the index gives for track ' . $track->id . ' holds no block of that track';
        $element = $this->elementAt($window, $position, $fileBytes);
        if ($element === null || $element['dataStart'] + $element['size'] > $cluster['end']
            || !in_array($element['id'], [MatroskaBlock::ID_SIMPLE_BLOCK, MatroskaBlock::ID_BLOCK_GROUP], true)) {
            return $wrong;
        }
        $payload = MatroskaSegment::payload($window, $element['dataStart'], $element['size']);
        if ($payload === null || $payload === '') {
            return $wrong;
        }
        $block = $payload;
        $durationTicks = null;
        if ($element['id'] === MatroskaBlock::ID_BLOCK_GROUP) {
            $block = null;
            foreach (EbmlReader::children($payload) as $child) {
                if ($child['id'] === MatroskaBlock::ID_BLOCK) {
                    $block ??= $child['data'];
                } elseif ($child['id'] === MatroskaBlock::ID_BLOCK_DURATION) {
                    $durationTicks = EbmlReader::boundedInt($child['data'], self::maxTicks($scale)) ?? -1;
                }
            }
            if ($block === null) {
                return $wrong;
            }
            if ($durationTicks === -1) {
                return 'a block of track ' . $track->id . ' lasts longer than a time can hold';
            }
        }
        $header = MatroskaBlock::header($block, strlen($block));
        if ($header === null || $header['track'] !== $track->number) {
            return $wrong;
        }
        if (($header['flags'] & MatroskaBlock::LACING) !== 0) {
            return 'a block of track ' . $track->id . ' holds more than one frame';
        }
        $data = substr($block, $header['headerBytes']);
        if ($track->compression === MatroskaSubtitleTrack::ZLIB) {
            $data = @gzuncompress($data);
            if ($data === false) {
                return 'a block of track ' . $track->id . ' could not be decompressed';
            }
        } elseif ($track->compression === MatroskaSubtitleTrack::HEADER_STRIPPING) {
            $data = $track->strippedHeader . $data;
        }
        if (MkvExtractFormat::isText($track->codecId) && !self::isText($data, true)) {
            return 'a block of track ' . $track->id . ' is not UTF-8 text';
        }

        return new MatroskaSubtitleFrame(
            ($cluster['ticks'] + $header['offset']) * $scale,
            $durationTicks === null ? $track->defaultDurationNs : $durationTicks * $scale,
            $data,
        );
    }

    /**
     * The largest time, in units of the timestamp scale, a block may have, so that every time in nanoseconds, nine times it for a PGS
     * time, and a time plus a duration stay whole numbers.
     */
    private static function maxTicks(int $scale): int
    {
        return intdiv(intdiv(PHP_INT_MAX, 20), $scale) - 0x8000;
    }

    /**
     * Whether bytes are UTF-8 text with no NUL byte, which mkvextract would cut there, and, for a block,
     * no byte order mark at its start, which its conversion of the text may drop.
     */
    private static function isText(string $bytes, bool $block): bool
    {
        return !str_contains($bytes, "\0") && mb_check_encoding($bytes, 'UTF-8') && (!$block || !str_starts_with($bytes, "\xEF\xBB\xBF"));
    }
}
