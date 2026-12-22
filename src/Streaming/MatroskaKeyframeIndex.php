<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\CountFormatter;

/**
 * Reads a Matroska file's first video track, where its clusters start, and its Cues.
 *
 * The header and the index sit in a few hundred kilobytes of the file, so this answers in
 * milliseconds. A null value means the file is not Matroska or has no video track, or has
 * no Cues when they were asked for. A failure means the file could not be opened or read,
 * or a size or position in it points past its end.
 */
final class MatroskaKeyframeIndex
{
    private const int ID_SEEK_HEAD = MatroskaSegment::ID_SEEK_HEAD;
    private const int ID_INFO = MatroskaSegment::ID_INFO;
    private const int ID_TRACKS = MatroskaSegment::ID_TRACKS;
    private const int ID_TRACK_ENTRY = 0xAE;
    private const int ID_TRACK_NUMBER = 0xD7;
    private const int ID_TRACK_TYPE = 0x83;
    private const int ID_CODEC_ID = 0x86;
    private const int ID_CODEC_PRIVATE = 0x63A2;
    private const int ID_DEFAULT_DURATION = 0x23E383;
    private const int ID_CONTENT_ENCODINGS = 0x6D80;
    private const int ID_VIDEO = 0xE0;
    private const int ID_COLOR = 0x55B0;
    private const int ID_MATRIX_COEFFICIENTS = 0x55B1;
    private const int ID_TRANSFER_CHARACTERISTICS = 0x55BA;
    private const int ID_PRIMARIES = 0x55BB;
    private const int ID_CLUSTER = MatroskaBlock::ID_CLUSTER;

    /** The value Matroska and H.273 give a color field the encoder left unspecified. */
    private const int COLOR_UNSPECIFIED = 2;
    private const int ID_CUES = MatroskaSegment::ID_CUES;
    private const int ID_CUE_POINT = 0xBB;
    private const int ID_CUE_TIME = 0xB3;
    private const int ID_CUE_TRACK_POSITIONS = 0xB7;
    private const int ID_CUE_TRACK = 0xF7;

    private const int TRACK_TYPE_VIDEO = 1;

    /** The most fields of one cue point that are read. A cue names each track once. */
    private const int MAX_CUE_FIELDS = 1000;

    /** How many top-level elements a scan steps over before it gives up. */
    private const int MAX_TOP_LEVEL_ELEMENTS = 200000;

    /** The bytes each read from the file brings in, which serves the headers close after it. */
    private const int READ_AHEAD_BYTES = 4096;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Returns the first video track with the times its Cues name, null without either.
     *
     * @return Result<MatroskaVideoIndex|null>
     */
    public function videoIndex(string $realFilePath): Result
    {
        return $this->scanFile($realFilePath, true);
    }

    /**
     * Returns the first video track and the position of the first cluster, null without a track.
     *
     * The scan stops at the first cluster, so the Cues are neither read nor needed.
     *
     * @return Result<MatroskaVideoIndex|null>
     */
    public function videoTrack(string $realFilePath): Result
    {
        return $this->scanFile($realFilePath, false);
    }

    /** Whether the file begins as a Matroska file does, which an MKV, an MKA, and a WebM are. */
    public function isMatroska(string $realFilePath): bool
    {
        $head = @file_get_contents(WindowsLongPath::forPhp($realFilePath), length: 4);

        return is_string($head) && strlen($head) === 4 && EbmlReader::unsignedInt($head) === MatroskaSegment::ID_EBML;
    }

    /** @return Result<MatroskaVideoIndex|null> */
    private function scanFile(string $realFilePath, bool $withCues): Result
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
            $result = $this->scan(new MediaFileWindow($handle, self::READ_AHEAD_BYTES), $stat['size'], $withCues);
        } finally {
            fclose($handle);
        }
        $index = $result->isSuccess() ? $result->getValue() : null;
        $this->logger->debug('MatroskaKeyframeIndex: ' . match (true) {
            $result->isFailure() => $result->getMessage(),
            $index === null      => 'no usable index',
            default              => count($index->cueTimes ?? []) . ' cue times',
        } . ' in ' . LogText::path($realFilePath), LogChannel::HLS);

        return $result;
    }

    /** @return Result<MatroskaVideoIndex|null> */
    private function scan(MediaFileWindow $window, int $fileBytes, bool $withCues): Result
    {
        $opened = MatroskaSegment::open($window, $fileBytes);
        if ($opened->isFailure()) {
            return $opened;
        }
        $segment = $opened->getValue();
        if ($segment === null) {
            return self::none();
        }
        $segmentStart = $segment->start;
        $segmentEnd = $segment->end;

        $timestampScale = MatroskaSegment::DEFAULT_TIMESTAMP_SCALE;
        $videoTrack = null;
        $firstCluster = null;
        $cuesOffset = null;
        $cues = null;
        $jumped = false;
        $position = $segmentStart;
        for ($i = 0; $i < self::MAX_TOP_LEVEL_ELEMENTS && $position < $segmentEnd; $i++) {
            if ($withCues && !$jumped && $cues === null && $cuesOffset !== null && $videoTrack !== null) {
                // The SeekHead named the Cues, so the clusters between here and there are
                // skipped. A wrong offset falls back to walking on from there.
                $position = $cuesOffset;
                $jumped = true;
            }
            $head = $window->read($position, MatroskaSegment::HEADER_BYTES);
            if ($head === null) {
                return MatroskaSegment::readFailure($position);
            }
            $element = EbmlReader::elementHeaderAt($head, 0);
            if ($element === null) {
                break;
            }
            $id = $element['id'];
            $size = $element['size'];
            if ($id === self::ID_CLUSTER) {
                $firstCluster ??= $position;
            }
            if ($size === null) {
                break;
            }
            $dataStart = $position + $element['length'];
            if ($size > $fileBytes - $dataStart) {
                return MatroskaSegment::pastTheEnd('An element', $position);
            }
            $wanted = match ($id) {
                self::ID_SEEK_HEAD => $withCues,
                self::ID_CUES      => $withCues,
                self::ID_INFO, self::ID_TRACKS => true,
                default            => false,
            };
            $payload = $wanted ? MatroskaSegment::payload($window, $dataStart, $size) : '';
            if ($payload === null) {
                return MatroskaSegment::readFailure($dataStart);
            }
            if ($id === self::ID_SEEK_HEAD && $withCues && $cuesOffset === null) {
                $cuesOffset = $segment->seekPositions($payload, $fileBytes)[self::ID_CUES] ?? null;
                if ($cuesOffset === false) {
                    return Result::parsingFailure('The SeekHead at byte ' . CountFormatter::format($position) . ' names Cues past the end of the file', LogLevel::Warning);
                }
            } elseif ($id === self::ID_INFO) {
                $timestampScale = MatroskaSegment::timestampScale($payload) ?? $timestampScale;
            } elseif ($id === self::ID_TRACKS) {
                $videoTrack = $this->firstVideoTrack($payload);
            } elseif ($id === self::ID_CUES && $withCues) {
                $cues = $payload;
            }
            if ($videoTrack !== null && ($withCues ? $cues !== null : $firstCluster !== null)) {
                break;
            }
            $position = $dataStart + $size;
        }
        if ($videoTrack === null || $timestampScale <= 0) {
            return self::none();
        }
        $cueTimes = null;
        if ($withCues) {
            if ($cues === null) {
                return self::none();
            }
            $ticks = $this->videoCueTicks($cues, $videoTrack['number'], intdiv(PHP_INT_MAX, $timestampScale));
            $cueTimes = MatroskaCueTimes::collect($ticks);
            if ($ticks->getReturn() === false) {
                return Result::parsingFailure('A cue time is too large to be a position in the video', LogLevel::Warning);
            }
            if (count($cueTimes) === 0) {
                return self::none();
            }
        }

        return Result::successWithNullableObject(new MatroskaVideoIndex(
            $timestampScale,
            $videoTrack['number'],
            $videoTrack['codecId'],
            $videoTrack['codecPrivateBytes'],
            $videoTrack['defaultDurationNs'],
            $videoTrack['contentEncoded'],
            $videoTrack['colorDescribed'],
            $firstCluster,
            $segmentEnd,
            $cueTimes,
        ), MatroskaVideoIndex::class);
    }

    /** @return Result<MatroskaVideoIndex|null> */
    private static function none(): Result
    {
        return Result::successWithNullableObject(null, MatroskaVideoIndex::class);
    }

    /**
     * The first video track, which is the one ffmpeg maps as `0:v:0`.
     *
     * @return array{number: int, codecId: string, codecPrivateBytes: int, defaultDurationNs: int|null, contentEncoded: bool, colorDescribed: bool}|null
     */
    private function firstVideoTrack(string $payload): ?array
    {
        foreach (EbmlReader::children($payload) as $entry) {
            if ($entry['id'] !== self::ID_TRACK_ENTRY) {
                continue;
            }
            $track = ['number' => null, 'type' => null, 'codecId' => '', 'codecPrivateBytes' => 0, 'defaultDurationNs' => null, 'contentEncoded' => false, 'colorDescribed' => false];
            foreach (EbmlReader::children($entry['data']) as $field) {
                match ($field['id']) {
                    self::ID_TRACK_NUMBER => $track['number'] = EbmlReader::unsignedInt($field['data']),
                    self::ID_TRACK_TYPE => $track['type'] = EbmlReader::unsignedInt($field['data']),
                    self::ID_CODEC_ID => $track['codecId'] = rtrim($field['data'], "\0"),
                    self::ID_CODEC_PRIVATE => $track['codecPrivateBytes'] = strlen($field['data']),
                    self::ID_DEFAULT_DURATION => $track['defaultDurationNs'] = EbmlReader::unsignedInt($field['data']),
                    self::ID_CONTENT_ENCODINGS => $track['contentEncoded'] = true,
                    self::ID_VIDEO => $track['colorDescribed'] = $this->colorDescribed($field['data']),
                    default => null,
                };
            }
            if ($track['type'] === self::TRACK_TYPE_VIDEO && $track['number'] !== null) {
                return [
                    'number'            => $track['number'],
                    'codecId'           => $track['codecId'],
                    'codecPrivateBytes' => $track['codecPrivateBytes'],
                    'defaultDurationNs' => $track['defaultDurationNs'],
                    'contentEncoded'    => $track['contentEncoded'],
                    'colorDescribed'    => $track['colorDescribed'],
                ];
            }
        }

        return null;
    }

    /** Whether a Video element's Color names its primaries, transfer and matrix. */
    private function colorDescribed(string $payload): bool
    {
        foreach (EbmlReader::children($payload) as $field) {
            if ($field['id'] !== self::ID_COLOR) {
                continue;
            }
            $named = [];
            foreach (EbmlReader::children($field['data']) as $value) {
                if (in_array($value['id'], [self::ID_MATRIX_COEFFICIENTS, self::ID_TRANSFER_CHARACTERISTICS, self::ID_PRIMARIES], true)
                    && EbmlReader::unsignedInt($value['data']) !== self::COLOR_UNSPECIFIED) {
                    $named[$value['id']] = true;
                }
            }

            return count($named) === 3;
        }

        return false;
    }

    /**
     * Yields the times of the cue points that name the video track, in file order.
     *
     * The Cues are walked in place, so a cue costs no copy of its bytes. A time past the
     * limit ends the walk and makes the generator return false.
     *
     * @return \Generator<int, int, mixed, bool>
     */
    private function videoCueTicks(string $payload, int $videoTrack, int $maxTicks): \Generator
    {
        foreach (EbmlReader::childSpans($payload, 0, strlen($payload)) as $point) {
            if ($point['id'] !== self::ID_CUE_POINT) {
                continue;
            }
            $time = null;
            $namesTrack = false;
            $fields = 0;
            foreach (EbmlReader::childSpans($payload, $point['start'], $point['start'] + $point['size']) as $field) {
                if (++$fields > self::MAX_CUE_FIELDS) {
                    break;
                }
                if ($field['id'] === self::ID_CUE_TIME) {
                    $time = EbmlReader::boundedInt(substr($payload, $field['start'], $field['size']), $maxTicks) ?? false;
                } elseif ($field['id'] === self::ID_CUE_TRACK_POSITIONS && !$namesTrack) {
                    $namesTrack = $this->positionsNameTrack($payload, $field['start'], $field['start'] + $field['size'], $videoTrack);
                }
            }
            if ($time === false && $namesTrack) {
                return false;
            }
            if ($time !== null && $time !== false && $namesTrack) {
                yield $time;
            }
        }

        return true;
    }

    private function positionsNameTrack(string $payload, int $start, int $end, int $videoTrack): bool
    {
        $fields = 0;
        foreach (EbmlReader::childSpans($payload, $start, $end) as $field) {
            if (++$fields > self::MAX_CUE_FIELDS) {
                break;
            }
            if ($field['id'] === self::ID_CUE_TRACK) {
                return EbmlReader::unsignedInt(substr($payload, $field['start'], $field['size'])) === $videoTrack;
            }
        }

        return false;
    }
}
