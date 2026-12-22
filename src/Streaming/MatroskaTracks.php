<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;

/**
 * Reads what a Matroska file says of each of its tracks, with no tool, as the raw value of each field
 * by its element ID. It reads the file's header alone, whatever the size of the file.
 */
final class MatroskaTracks
{
    public const int ID_NAME = 0x536E;
    public const int ID_LANGUAGE = 0x22B59C;
    /** The language with its region, such as `es-419`, which the older field cannot hold. */
    public const int ID_LANGUAGE_BCP47 = 0x22B59D;
    public const int ID_ENABLED = 0xB9;
    /** Matroska's FlagDefault, for a track a player takes unless the person chooses another. */
    public const int ID_PLAYED_UNLESS_CHOSEN = 0x88;
    public const int ID_FORCED = 0x55AA;
    public const int ID_HEARING_IMPAIRED = 0x55AB;
    public const int ID_VISUAL_IMPAIRED = 0x55AC;
    public const int ID_TEXT_DESCRIPTIONS = 0x55AD;
    public const int ID_ORIGINAL = 0x55AE;
    public const int ID_COMMENTARY = 0x55AF;

    private const int ID_TRACK_ENTRY = 0xAE;
    private const int ID_CLUSTER = 0x1F43B675;
    private const int READ_AHEAD_BYTES = 4096;

    private function __construct() {}

    /**
     * The fields of each track, in the order the file lists the tracks.
     *
     * @return Result<list<array<int, string>>>
     */
    public static function read(string $path): Result
    {
        error_clear_last();
        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        $size = $handle === false ? false : (fstat($handle)['size'] ?? false);
        if ($handle === false || $size === false) {
            return self::unread($path, PhpErrorMessage::last('the file could not be opened'));
        }
        $payload = self::payload(new MediaFileWindow($handle, self::READ_AHEAD_BYTES), $size);
        fclose($handle);
        if ($payload === null) {
            return self::unread($path, 'its header lists none');
        }
        $tracks = [];
        foreach (EbmlReader::children($payload) as $entry) {
            if ($entry['id'] !== self::ID_TRACK_ENTRY) {
                continue;
            }
            $fields = [];
            foreach (EbmlReader::children($entry['data']) as $field) {
                $fields[$field['id']] ??= $field['data'];
            }
            $tracks[] = $fields;
        }

        return Result::successWithArray($tracks, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The Tracks element, which stands before the first cluster or where the file's SeekHead says. */
    private static function payload(MediaFileWindow $window, int $size): ?string
    {
        $opened = MatroskaSegment::open($window, $size);
        $segment = $opened->isSuccess() ? $opened->getValue() : null;
        $at = $segment->start ?? 0;
        $said = false;
        while ($segment !== null && $at < $segment->end) {
            $head = $window->read($at, MatroskaSegment::HEADER_BYTES);
            $header = $head === null ? null : EbmlReader::elementHeaderAt($head, 0);
            if ($header === null) {
                return null;
            }
            if ($header['id'] === MatroskaSegment::ID_TRACKS) {
                return $header['size'] === null ? null : MatroskaSegment::payload($window, $at + $header['length'], $header['size']);
            }
            if ($header['id'] === MatroskaSegment::ID_SEEK_HEAD && $header['size'] !== null) {
                $positions = $segment->seekPositions((string) MatroskaSegment::payload($window, $at + $header['length'], $header['size']), $size);
                $said = $positions[MatroskaSegment::ID_TRACKS] ?? $said;
            }
            if ($header['id'] === self::ID_CLUSTER || $header['size'] === null) {
                if ($said === false || $said <= $at) {
                    return null;
                }
                [$at, $said] = [$said, false];
                continue;
            }
            $at += $header['length'] + $header['size'];
        }

        return null;
    }

    /** @return Result<never> */
    private static function unread(string $path, string $why): Result
    {
        return Result::parsingFailure('Could not read the tracks of ' . LogText::path($path) . ', because ' . $why)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
