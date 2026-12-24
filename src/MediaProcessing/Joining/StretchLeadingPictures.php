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
use App\MediaProcessing\Splitting\LeadingPictures;
use App\Streaming\EbmlReader;
use App\Streaming\MatroskaBlock;
use App\Streaming\MatroskaSegment;
use App\Streaming\MediaFileWindow;

/**
 * Takes the pictures out of a stretch mkvmerge cut that its first keyframe shows before itself.
 *
 * They belong to what was cut out before the stretch, and in an open group of pictures they are drawn from
 * it too, as {@see LeadingPictures} explains, so they showed as broken pictures where two stretches meet.
 * They stand right after the first keyframe, so each is overwritten where it stands with an empty element of the same size,
 * which every reader of Matroska passes over, and nothing is copied. mkvmerge appends the stretch by the first
 * time it holds, so the keyframe follows the stretch before it.
 */
class StretchLeadingPictures
{
    private const int ID_TRACK_ENTRY = 0xAE;
    private const int ID_TRACK_NUMBER = 0xD7;
    private const int ID_TRACK_TYPE = 0x83;
    private const string VOID = "\xEC";

    private const int VIDEO = 1;

    private const int READ_AHEAD_BYTES = 4096;

    /** A leading picture stands among the first pictures after the keyframe, of which H.265 allows no more out of order. */
    private const int PICTURES_READ = 32;

    /**
     * Takes them out of the file at `$path`, which starts with a stretch.
     *
     * @return Result<int> How many pictures were taken out.
     */
    public function takeOut(string $path): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'r+b');
        $size = $handle === false ? false : (fstat($handle)['size'] ?? false);
        if ($handle === false || $size === false) {
            return self::failure($path, PhpErrorMessage::last('no reason was given'));
        }
        $found = self::find($handle, $size);
        $problem = is_string($found) ? $found : null;
        foreach (is_array($found) ? $found : [] as [$at, $bytes]) {
            // The size is written in as many bytes as leave the element as long as it was, eight at the most.
            $length = min(8, $bytes - 1);
            $header = self::VOID . substr(pack('J', (1 << (7 * $length)) | ($bytes - 1 - $length)), -$length);
            if ($problem === null && (fseek($handle, $at) !== 0 || !Streams::write($handle, $header))) {
                $problem = PhpErrorMessage::last('a write came back short');
            }
        }
        $closed = fclose($handle);

        return $problem !== null || !$closed
            ? self::failure($path, $problem ?? 'the file could not be closed')
            : Result::successWithInt(is_array($found) ? count($found) : 0, '', LogLevel::Debug);
    }

    /**
     * @param resource $handle
     * @return list<array{int, int}>|string the place and the length of each such picture's element, or why they could not be read
     */
    private static function find($handle, int $size): array|string
    {
        $window = new MediaFileWindow($handle, self::READ_AHEAD_BYTES);
        $opened = MatroskaSegment::open($window, $size);
        $segment = $opened->isSuccess() ? $opened->getValue() : null;
        if ($segment === null) {
            return $opened->isFailure() ? $opened->getMessage() : 'it does not read as a Matroska file';
        }
        $video = null;
        $clusterTime = 0;
        $keyframe = null;
        $pictures = 0;
        $found = [];
        for ($at = $segment->start; $at < $segment->end && $pictures < self::PICTURES_READ;) {
            $bytes = $window->read($at, MatroskaSegment::HEADER_BYTES);
            $header = $bytes === null ? null : EbmlReader::elementHeaderAt($bytes, 0);
            if ($header === null || $header['size'] === null || $header['size'] > $segment->end - $at - $header['length']) {
                return 'the element at byte ' . $at . ' could not be read';
            }
            $start = $at + $header['length'];
            if ($header['id'] === MatroskaBlock::ID_CLUSTER) {
                // Its blocks follow one by one.
                $at = $start;
                continue;
            }
            if ($header['id'] === MatroskaSegment::ID_TRACKS) {
                $video = self::videoTrack((string) MatroskaSegment::payload($window, $start, $header['size']));
            } elseif ($header['id'] === MatroskaBlock::ID_CLUSTER_TIMESTAMP) {
                $clusterTime = EbmlReader::unsignedInt((string) $window->read($start, $header['size']));
            } elseif ($header['id'] === MatroskaBlock::ID_SIMPLE_BLOCK || $header['id'] === MatroskaBlock::ID_BLOCK_GROUP) {
                $block = self::block($window, $header['id'], $start, $header['size']);
                if ($block === null) {
                    return 'the block at byte ' . $at . ' could not be read';
                }
                if ($block['track'] === $video) {
                    $time = $clusterTime + $block['offset'];
                    $pictures += $keyframe === null ? 0 : 1;
                    if ($keyframe !== null && $time < $keyframe) {
                        $found[] = [$at, $header['length'] + $header['size']];
                    }
                    $keyframe ??= $time;
                }
            }
            $at = $start + $header['size'];
        }

        return $found;
    }

    /** @return array{track: int, offset: int, ...}|null */
    private static function block(MediaFileWindow $window, int $id, int $start, int $size): ?array
    {
        if ($id === MatroskaBlock::ID_BLOCK_GROUP) {
            $end = $start + $size;
            while ($start < $end) {
                $bytes = $window->read($start, MatroskaSegment::HEADER_BYTES);
                $header = $bytes === null ? null : EbmlReader::elementHeaderAt($bytes, 0);
                if ($header === null || $header['size'] === null) {
                    return null;
                }
                $start += $header['length'];
                if ($header['id'] === MatroskaBlock::ID_BLOCK) {
                    $size = $header['size'];
                    break;
                }
                $start += $header['size'];
            }
        }
        $head = $window->read($start, min($size, MatroskaSegment::HEADER_BYTES));

        return $head === null ? null : MatroskaBlock::header($head, $size);
    }

    /** The number of the first video track these entries list, or null when they list none. */
    private static function videoTrack(string $payload): ?int
    {
        foreach (EbmlReader::children($payload) as $entry) {
            $fields = [];
            foreach ($entry['id'] === self::ID_TRACK_ENTRY ? EbmlReader::children($entry['data']) : [] as $field) {
                $fields[$field['id']] ??= $field['data'];
            }
            if (EbmlReader::unsignedInt($fields[self::ID_TRACK_TYPE] ?? '') === self::VIDEO) {
                return EbmlReader::unsignedInt($fields[self::ID_TRACK_NUMBER] ?? '');
            }
        }

        return null;
    }

    /** @return Result<never> */
    private static function failure(string $path, string $why): Result
    {
        return Result::fileSystemFailure('Could not take out the pictures a stretch shows before its first keyframe, in ' . LogText::path($path) . ': ' . $why)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
