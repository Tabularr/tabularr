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
 * Finds every video keyframe of a Matroska file by the flags of its blocks.
 *
 * The walk reads each cluster's block headers in file order and steps over the frame data,
 * so the Cues decide nothing. A SimpleBlock is a keyframe when its keyframe flag is set, and
 * a BlockGroup when it references no other frame. A null value means a frame cannot be told
 * apart, such as a laced video block or a cluster of unknown size. A failure means the file
 * could not be read, or a size or time in it is out of range.
 */
final class MatroskaKeyframeFrames
{
    /** The bytes one header read asks for, enough for an element header and a block header. */
    private const int HEADER_BYTES = 32;

    /** The bytes each read from the file brings in, which serves the headers after it. */
    private const int READ_AHEAD_BYTES = 65536;

    /** How many elements a walk steps over before it calls the file unreadable. */
    private const int MAX_ELEMENTS = 20000000;

    /**
     * How far past its first cluster, in seconds of the file's time, a file without Cues is read for
     * its first video block. The player reads it at every start and every seek, so a file whose
     * video track holds no block for long, or none at all, is not read to its end each time: on a
     * gigabit share a file of 1.5 GB with no video block took 63 seconds to read. A video that starts
     * later than this starts as one whose first block cannot be read does.
     */
    public const int FIRST_VIDEO_SEARCH_SECONDS = 60;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Returns the video keyframes in decode order, or null when a frame cannot be told apart.
     *
     * @return Result<MatroskaKeyframeList|null>
     */
    public function read(string $realFilePath, MatroskaVideoIndex $index): Result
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
            $result = $this->walk(new MediaFileWindow($handle, self::READ_AHEAD_BYTES), $stat['size'], $index);
        } finally {
            fclose($handle);
        }
        $list = $result->isSuccess() ? $result->getValue() : null;
        $this->logger->debug('MatroskaKeyframeFrames: ' . match (true) {
            $result->isFailure() => $result->getMessage(),
            $list === null       => 'a video frame cannot be told apart',
            default              => count($list) . ' keyframes',
        } . ' in ' . LogText::path($realFilePath), LogChannel::HLS);

        return $result;
    }

    /**
     * The time in ticks of the file's first video block, the first frame its first cluster that
     * holds video shows, or null when no video block can be read in the clusters of the first
     * {@see self::FIRST_VIDEO_SEARCH_SECONDS} seconds after the first cluster. A file without Cues
     * says where its video starts by this block alone, and the walk stops at it.
     *
     * @return Result<int|null>
     */
    public function firstVideoTicks(string $realFilePath, MatroskaVideoIndex $index): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($realFilePath), 'rb');
        if ($handle === false) {
            return Result::fileSystemFailure('Could not open the file: ' . PhpErrorMessage::last('it cannot be opened'));
        }
        $first = null;
        try {
            $stat = fstat($handle);
            if ($stat === false) {
                return Result::fileSystemFailure('Could not read the size of the file');
            }
            stream_set_read_buffer($handle, 0);
            $searchTicks = intdiv(self::FIRST_VIDEO_SEARCH_SECONDS * 1_000_000_000, max(1, $index->timestampScale));
            $walked = $this->walk(new MediaFileWindow($handle, self::READ_AHEAD_BYTES), $stat['size'], $index, static function (int $ticks) use (&$first): bool {
                $first = $ticks;

                return true;
            }, $searchTicks);
        } finally {
            fclose($handle);
        }
        if ($walked->isFailure()) {
            return $walked;
        }

        return Result::successWithNullableInt($first, '', LogLevel::Debug);
    }

    /**
     * Walks the clusters and hands each video frame to `$sink`, which says whether the walk
     * stops there. Without a sink the frames go to a collector of the keyframes. `$searchTicks`
     * ends the walk at the first cluster that starts more than that many ticks after the first
     * cluster, and null walks every cluster.
     *
     * @param ?\Closure(int, int, bool): bool $sink
     * @return Result<MatroskaKeyframeList|null>
     */
    private function walk(MediaFileWindow $window, int $fileBytes, MatroskaVideoIndex $index, ?\Closure $sink = null, ?int $searchTicks = null): Result
    {
        $firstClusterTicks = null;
        $collector = new MatroskaKeyframeCollector();
        $sink ??= static function (int $ticks, int $bytes, bool $keyframe) use ($collector): bool {
            $collector->add($ticks, $bytes, $keyframe);

            return false;
        };
        $maxClusterTicks = intdiv(PHP_INT_MAX, $index->timestampScale) - 0x8000;
        $end = min($index->segmentEnd, $fileBytes);
        $position = $index->firstClusterPosition ?? $end;
        $elements = 0;
        while ($position < $end) {
            $head = $window->read($position, self::HEADER_BYTES);
            if ($head === null) {
                return self::readFailure($position);
            }
            $header = EbmlReader::elementHeaderAt($head, 0);
            if ($header === null) {
                break;
            }
            if ($header['size'] === null) {
                if ($header['id'] === MatroskaBlock::ID_CLUSTER) {
                    return self::unreadable();
                }
                break;
            }
            $dataStart = $position + $header['length'];
            if ($header['size'] > $fileBytes - $dataStart) {
                return self::pastTheEnd($header['id'] === MatroskaBlock::ID_CLUSTER ? 'A Cluster' : 'An element', $position);
            }
            $elementEnd = $dataStart + $header['size'];
            if ($header['id'] === MatroskaBlock::ID_CLUSTER) {
                $stopped = false;
                $walked = $this->walkCluster($window, $dataStart, $elementEnd, $fileBytes, $index->trackNumber, $maxClusterTicks, $sink, $elements, $stopped, $searchTicks, $firstClusterTicks);
                if ($walked !== null) {
                    return $walked;
                }
                if ($stopped) {
                    return self::unreadable();
                }
            }
            if (++$elements > self::MAX_ELEMENTS) {
                return self::unreadable();
            }
            $position = $elementEnd;
        }

        return Result::successWithNullableObject($collector->finish(), MatroskaKeyframeList::class);
    }

    /**
     * Feeds a cluster's video frames to the sink, null when the walk goes on. `$stopped` is set
     * when the sink asked the walk to stop, or when the cluster starts more than `$searchTicks`
     * after `$firstClusterTicks`, the start of the walk's first cluster, which the first cluster sets.
     *
     * @param \Closure(int, int, bool): bool $sink
     * @return Result<MatroskaKeyframeList|null>|null
     */
    private function walkCluster(
        MediaFileWindow $window,
        int $start,
        int $end,
        int $fileBytes,
        int $track,
        int $maxClusterTicks,
        \Closure $sink,
        int &$elements,
        bool &$stopped,
        ?int $searchTicks = null,
        ?int &$firstClusterTicks = null,
    ): ?Result {
        $clusterTicks = null;
        $position = $start;
        while ($position < $end) {
            if (++$elements > self::MAX_ELEMENTS) {
                return self::unreadable();
            }
            $head = $window->read($position, self::HEADER_BYTES);
            if ($head === null) {
                return self::readFailure($position);
            }
            $child = EbmlReader::elementHeaderAt($head, 0);
            if ($child === null || $child['size'] === null) {
                return self::unreadable();
            }
            $dataStart = $position + $child['length'];
            if ($child['size'] > $fileBytes - $dataStart) {
                return self::pastTheEnd('A block', $position);
            }
            $childEnd = $dataStart + $child['size'];
            if ($childEnd > $end) {
                return self::unreadable();
            }
            $block = null;
            if ($child['id'] === MatroskaBlock::ID_CLUSTER_TIMESTAMP) {
                $payload = $child['size'] > 8 ? '' : $window->read($dataStart, $child['size']);
                if ($payload === null) {
                    return self::readFailure($dataStart);
                }
                $clusterTicks = $child['size'] > 8 ? null : EbmlReader::boundedInt($payload, $maxClusterTicks);
                if ($clusterTicks === null) {
                    return Result::parsingFailure('The cluster at byte ' . CountFormatter::format($start) . ' has a timestamp too large to be a position in the video', LogLevel::Warning);
                }
                $firstClusterTicks ??= $clusterTicks;
                if ($searchTicks !== null && $clusterTicks - $firstClusterTicks > $searchTicks) {
                    $stopped = true;

                    return null;
                }
            } elseif ($child['id'] === MatroskaBlock::ID_SIMPLE_BLOCK) {
                $block = self::blockHeader(substr($head, $child['length']), $child['size']);
                if ($block !== null) {
                    $block['keyframe'] = ($block['flags'] & MatroskaBlock::SIMPLE_BLOCK_KEYFRAME) !== 0;
                }
            } elseif ($child['id'] === MatroskaBlock::ID_BLOCK_GROUP) {
                $block = $this->groupBlock($window, $dataStart, $childEnd, $elements);
                if ($block instanceof Result) {
                    return $block;
                }
            }
            if ($block !== null && $block['track'] === $track) {
                if ($clusterTicks === null || ($block['flags'] & MatroskaBlock::LACING) !== 0) {
                    return self::unreadable();
                }
                if ($sink($clusterTicks + $block['offset'], $block['bytes'], $block['keyframe'])) {
                    $stopped = true;

                    return null;
                }
            }
            $position = $childEnd;
        }

        return null;
    }

    /**
     * The Block inside a BlockGroup, a keyframe when the group holds no ReferenceBlock.
     *
     * @return array{track: int, offset: int, bytes: int, flags: int, keyframe: bool}|Result<MatroskaKeyframeList|null>|null
     */
    private function groupBlock(MediaFileWindow $window, int $start, int $end, int &$elements): array|Result|null
    {
        $block = null;
        $references = false;
        $position = $start;
        while ($position < $end) {
            if (++$elements > self::MAX_ELEMENTS) {
                return self::unreadable();
            }
            $head = $window->read($position, self::HEADER_BYTES);
            if ($head === null) {
                return self::readFailure($position);
            }
            $inner = EbmlReader::elementHeaderAt($head, 0);
            if ($inner === null || $inner['size'] === null || $inner['size'] > $end - $position - $inner['length']) {
                return self::unreadable();
            }
            if ($inner['id'] === MatroskaBlock::ID_BLOCK) {
                $block = self::blockHeader(substr($head, $inner['length']), $inner['size']);
            } elseif ($inner['id'] === MatroskaBlock::ID_REFERENCE_BLOCK) {
                $references = true;
            }
            $position += $inner['length'] + $inner['size'];
        }

        if ($block !== null) {
            $block['keyframe'] = !$references;
        }

        return $block;
    }

    /**
     * The block a payload starts with, which is no keyframe until its flags or its group say so.
     *
     * @return array{track: int, offset: int, bytes: int, flags: int, keyframe: bool}|null
     */
    private static function blockHeader(string $head, int $size): ?array
    {
        $block = MatroskaBlock::header($head, $size);

        return $block === null ? null : [
            'track'    => $block['track'],
            'offset'   => $block['offset'],
            'bytes'    => $block['bytes'],
            'flags'    => $block['flags'],
            'keyframe' => false,
        ];
    }

    /** @return Result<MatroskaKeyframeList|null> */
    private static function unreadable(): Result
    {
        return Result::successWithNullableObject(null, MatroskaKeyframeList::class);
    }

    /** @return Result<MatroskaKeyframeList|null> */
    private static function pastTheEnd(string $what, int $position): Result
    {
        return Result::parsingFailure($what . ' at byte ' . CountFormatter::format($position) . ' runs past the end of the file', LogLevel::Warning);
    }

    /** @return Result<MatroskaKeyframeList|null> */
    private static function readFailure(int $position): Result
    {
        return Result::fileSystemFailure('Could not read the file at byte ' . CountFormatter::format($position) . ': '
            . PhpErrorMessage::last('the read failed'));
    }
}
