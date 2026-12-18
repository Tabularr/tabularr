<?php

declare(strict_types=1);

namespace App\MediaInfo\Models;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\MediaInfo\MediaInfoParseSpeed;

final readonly class MediaInfoGeneral
{
    /**
     * A `misc` key marking a file no reader could describe.
     *
     * Set when mediainfo produced an unusable record or no media section and the ffprobe
     * fallback also came back empty or refused the file, and when mediainfo's own deadline
     * for the file passed. That is the verdict for the `.txt`, `.lnk` and `.rar` rows that
     * live in `media_files` beside real ones, and for a file mediainfo cannot open or read to
     * the end. Without it, {@see \App\MediaInfo\Services\MediaInfoService} reads those files
     * again on every scan, for a verdict that cannot change while the file does not.
     *
     * It rides in `misc` rather than a new column, because `media_files` takes no new
     * columns and this needs no query of its own, only an `instr()` test inside
     * {@see \App\MediaInfo\Database\MediaInfoRepository::UNUSABLE_MEDIAINFO_ROW}. The `_`
     * prefix keeps it from colliding with a real mediainfo field, since no mediainfo field
     * name begins with one, so `misc` keeps its job as the popularity radar for unrouted
     * fields.
     *
     * Its lifetime is the row's. Any real change to the file breaks the `source_size` and
     * `source_mtime` match, the row regenerates, and `replaceRecord()` rewrites `misc` from
     * the fresh parse, so the marker goes and the file is re-probed.
     */
    public const string UNREADABLE_MISC_KEY = '_ffprobe';

    /**
     * The value {@see UNREADABLE_MISC_KEY} carried for every file a read gave up on before the
     * marker told timeouts apart from a file no reader could describe. It may stand for either,
     * so it reads as {@see TIMED_OUT_MISC_VALUE}, and Scan & Update reads such a file once more,
     * which then stores a marker that says which. {@see DETAILED_UNREADABLE_MISC_KEY} carries
     * it too, with its own meaning.
     */
    public const string UNREADABLE_MISC_VALUE = 'unreadable';

    /**
     * The value {@see UNREADABLE_MISC_KEY} carries for a file whose reads met their time limit
     * twice while its folder answered. Every plain scan skips it as it skips the other, but a
     * share can stall on a file for hours and then serve it, so Scan & Update reads such a file
     * once more; see {@see \App\MediaInfo\Services\MediaInfoService::populateForMediaFileIds()}.
     */
    public const string TIMED_OUT_MISC_VALUE = 'timed_out';

    /**
     * The value {@see UNREADABLE_MISC_KEY} carries for a file no reader could describe, such as a
     * text file with a video's name, which no later read changes, so no scan reads it again.
     */
    public const string NO_MEDIA_MISC_VALUE = 'no_media';

    /**
     * The `misc` key that marks a row a fast read wrote whose detailed read failed for the
     * file's own reason, such as a read that timed out while its folder answered. The row
     * keeps what the fast read found, and Read Detailed MediaInfo leaves the file alone until the
     * file changes or a person runs the task on it. It carries {@see UNREADABLE_MISC_VALUE}.
     */
    public const string DETAILED_UNREADABLE_MISC_KEY = '_detailed';

    /** @param array<string, mixed> $extra */
    /** @param array<string, mixed> $misc */
    public function __construct(
        public ?int    $id = null,
        public int     $mediaFileId = 0,
        public int     $sourceMtime = 0,
        public int     $sourceSize = 0,
        public ?string $mediainfoHash = null,
        public ?string $mediainfoVersion = null,
        public ?string $uniqueId = null,
        public ?int    $videoCount = null,
        public ?int    $audioCount = null,
        public ?int    $textCount = null,
        public ?int    $imageCount = null,
        public ?int    $menuCount = null,
        public ?int    $otherCount = null,
        public ?string $fileExtension = null,
        public ?string $format = null,
        public ?string $formatVersion = null,
        public ?string $formatProfile = null,
        public ?string $codecId = null,
        public ?string $codecIdCompatible = null,
        public ?int    $fileSize = null,
        public ?float  $duration = null,
        public ?string $overallBitRateMode = null,
        public ?int    $overallBitRate = null,
        public ?float  $frameRate = null,
        public ?int    $frameCount = null,
        public ?int    $streamSize = null,
        public ?int    $headerSize = null,
        public ?int    $dataSize = null,
        public ?int    $footerSize = null,
        public ?bool   $isStreamable = null,
        public ?string $title = null,
        public ?string $encodedDate = null,
        public ?string $taggedDate = null,
        public ?string $encodedApplication = null,
        public ?string $encodedApplicationName = null,
        public ?string $encodedApplicationVersion = null,
        public ?string $encodedLibrary = null,
        public ?string $encodedLibraryName = null,
        /** @var array<string, mixed> */
        public array   $extra = [],
        /** @var array<string, mixed> */
        public array   $misc = [],
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        /** The level mediainfo read the file at, or null for a row another prober wrote. */
        public ?MediaInfoParseSpeed $parseSpeed = null,
        /**
         * The version of {@see \App\MediaInfo\MediaInfoDerivation} whose rules worked out the values of
         * the file's rows that Tabularr works out rather than reads, or 0 for a row stored before a
         * version was kept and not worked out since.
         */
        public int     $derivationVersion = 0,
        /**
         * Whether a value Tabularr works out for the file waits for a read that MediaInfo does not
         * make, the program that wrote its statistics tags, which ffprobe reads.
         */
        public bool    $waitsForRead = false,
        /**
         * MediaInfo's own value of each field of this row a derivation changed, by column, or null
         * for a row stored before Tabularr kept them, which {@see \App\MediaInfo\MediaInfoDerivation}
         * reads as a file whose own values it does not know.
         *
         * @var array<string, mixed>|null
         */
        public ?array  $given = null,
    ) {}

    /**
     * Whether this General row describes nothing. It is the PHP half of
     * {@see \App\MediaInfo\Database\MediaInfoRepository::UNUSABLE_MEDIAINFO_ROW}.
     *
     * The test matches that constant's first six clauses in the same order: no format, no
     * duration, and every stream counter zero, `image_count` included, so artwork, which is
     * legitimately duration-less and stream-less, is never called empty.
     *
     * It is half the question, as the SQL is. The counters are General's own values, so a
     * row can carry real track rows while reading zero. The caller completes it by asking
     * the track tables through
     * {@see \App\MediaInfo\Database\MediaInfoRepository::hasAnyTrackOrMusicRow()}, or by
     * looking at the tracks it holds through
     * {@see \App\MediaInfo\Models\MediaInfoRecord::describesNoContent()}.
     * `MediaInfoRecordEmptinessParityTest` fails the build when the two halves disagree.
     */
    public function describesNoContent(): bool
    {
        return ($this->format === null || $this->format === '')
            && $this->duration === null
            && ($this->videoCount ?? 0) === 0
            && ($this->audioCount ?? 0) === 0
            && ($this->textCount ?? 0) === 0
            && ($this->imageCount ?? 0) === 0;
    }

    /** Whether MediaInfo explicitly reports truncated source bytes. */
    public function isTruncated(): bool
    {
        return ($this->extra['IsTruncated'] ?? null) === 'Yes';
    }

    /** Whether an earlier read gave up on this file, for either reason. See {@see UNREADABLE_MISC_KEY}. */
    public function hasUnreadableMarker(): bool
    {
        return in_array(
            $this->misc[self::UNREADABLE_MISC_KEY] ?? null,
            [self::NO_MEDIA_MISC_VALUE, self::TIMED_OUT_MISC_VALUE, self::UNREADABLE_MISC_VALUE],
            true,
        );
    }

    /**
     * Whether the marker stands for reads that timed out, which a marker written before the two
     * were told apart may, see {@see UNREADABLE_MISC_VALUE}.
     */
    public function readsTimedOut(): bool
    {
        return in_array($this->misc[self::UNREADABLE_MISC_KEY] ?? null, [self::TIMED_OUT_MISC_VALUE, self::UNREADABLE_MISC_VALUE], true);
    }

    /** Whether the file's detailed read failed for the file's own reason. See {@see DETAILED_UNREADABLE_MISC_KEY}. */
    public function hasDetailedUnreadableMarker(): bool
    {
        return ($this->misc[self::DETAILED_UNREADABLE_MISC_KEY] ?? null) === self::UNREADABLE_MISC_VALUE;
    }

    /** Whether a fast read wrote this row, so the file's Detailed MediaInfo is not read yet. */
    public function isFastRead(): bool
    {
        return $this->parseSpeed === MediaInfoParseSpeed::Fast;
    }

    /**
     * A copy carrying the marker for a file no prober could read, or, with `$timedOut`, for
     * one whose reads met their time limit.
     *
     * `clone with` rather than a 40-argument re-construction, because every other field must
     * survive verbatim and spelling them out gives a list that drops whichever column is
     * added next.
     */
    public function withUnreadableMarker(bool $timedOut = false): self
    {
        return clone($this, ['misc' => [
            ...$this->misc,
            self::UNREADABLE_MISC_KEY => $timedOut ? self::TIMED_OUT_MISC_VALUE : self::NO_MEDIA_MISC_VALUE,
        ]]);
    }

    /**
     * A copy holding the file's length in seconds, which {@see \App\MediaInfo\LateClockLength} sets,
     * with the bit rate of that length. MediaInfo gives the bit rate of a file as its size over its
     * length, so a copy whose length changes takes the bit rate of its size over the new length, or
     * the old bit rate scaled by the two lengths where the size is not known.
     */
    public function withDuration(?float $duration): self
    {
        $bitRate = $this->overallBitRate;
        if ($duration !== null && $duration > 0 && $bitRate !== null) {
            $bitRate = $this->fileSize !== null && $this->fileSize > 0
                ? (int) round($this->fileSize * 8 / $duration)
                : ($this->duration !== null && $this->duration > 0 ? (int) round($bitRate * $this->duration / $duration) : $bitRate);
        }

        return clone($this, ['duration' => $duration, 'overallBitRate' => $bitRate]);
    }

    /** A copy holding `$frameCount` frames, the count of its video, which {@see \App\MediaInfo\LateClockLength} sets. */
    public function withFrameCount(?int $frameCount): self
    {
        return clone($this, ['frameCount' => $frameCount]);
    }

    /** A copy recording the level mediainfo read the file at. */
    public function withParseSpeed(?MediaInfoParseSpeed $parseSpeed): self
    {
        return clone($this, ['parseSpeed' => $parseSpeed]);
    }

    /**
     * @param array<string, mixed> $row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $extra = RowCast::jsonToMap($row['extra_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_general_tracks', 'extra_json', RowCast::int($row['id'] ?? null), $problem, 'no extra fields');
        }
        $misc = RowCast::jsonToMap($row['misc_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_general_tracks', 'misc_json', RowCast::int($row['id'] ?? null), $problem, 'no miscellaneous fields');
        }
        $given = null;
        if (($row['given_json'] ?? null) !== null) {
            $given = RowCast::jsonToMap($row['given_json'], $problem);
            if ($problem !== null) {
                $problems[] = StoredJsonProblem::row('mediainfo_general_tracks', 'given_json', RowCast::int($row['id'] ?? null), $problem, "no values of MediaInfo's own");
            }
        }

        $model = new self(
            id                       : RowCast::int($row['id'] ?? null),
            mediaFileId              : RowCast::int($row['media_file_id'] ?? null),
            sourceMtime              : RowCast::int($row['source_mtime'] ?? null),
            sourceSize               : RowCast::int($row['source_size'] ?? null),
            mediainfoHash            : RowCast::nullableString($row['mediainfo_hash'] ?? null),
            mediainfoVersion         : RowCast::nullableString($row['mediainfo_version'] ?? null),
            uniqueId                 : RowCast::nullableString($row['unique_id'] ?? null),
            videoCount               : RowCast::nullableInt($row['video_count'] ?? null),
            audioCount               : RowCast::nullableInt($row['audio_count'] ?? null),
            textCount                : RowCast::nullableInt($row['text_count'] ?? null),
            imageCount               : RowCast::nullableInt($row['image_count'] ?? null),
            menuCount                : RowCast::nullableInt($row['menu_count'] ?? null),
            otherCount               : RowCast::nullableInt($row['other_count'] ?? null),
            fileExtension            : RowCast::nullableString($row['file_extension'] ?? null),
            format                   : RowCast::nullableString($row['format'] ?? null),
            formatVersion            : RowCast::nullableString($row['format_version'] ?? null),
            formatProfile            : RowCast::nullableString($row['format_profile'] ?? null),
            codecId                  : RowCast::nullableString($row['codec_id'] ?? null),
            codecIdCompatible        : RowCast::nullableString($row['codec_id_compatible'] ?? null),
            fileSize                 : RowCast::nullableInt($row['file_size'] ?? null),
            duration                 : RowCast::nullableFloat($row['duration'] ?? null),
            overallBitRateMode       : RowCast::nullableString($row['overall_bit_rate_mode'] ?? null),
            overallBitRate           : RowCast::nullableInt($row['overall_bit_rate'] ?? null),
            frameRate                : RowCast::nullableFloat($row['frame_rate'] ?? null),
            frameCount               : RowCast::nullableInt($row['frame_count'] ?? null),
            streamSize               : RowCast::nullableInt($row['stream_size'] ?? null),
            headerSize               : RowCast::nullableInt($row['header_size'] ?? null),
            dataSize                 : RowCast::nullableInt($row['data_size'] ?? null),
            footerSize               : RowCast::nullableInt($row['footer_size'] ?? null),
            isStreamable             : RowCast::nullableBool($row['is_streamable'] ?? null),
            title                    : RowCast::nullableString($row['title'] ?? null),
            encodedDate              : RowCast::nullableString($row['encoded_date'] ?? null),
            taggedDate               : RowCast::nullableString($row['tagged_date'] ?? null),
            encodedApplication       : RowCast::nullableString($row['encoded_application'] ?? null),
            encodedApplicationName   : RowCast::nullableString($row['encoded_application_name'] ?? null),
            encodedApplicationVersion: RowCast::nullableString($row['encoded_application_version'] ?? null),
            encodedLibrary           : RowCast::nullableString($row['encoded_library'] ?? null),
            encodedLibraryName       : RowCast::nullableString($row['encoded_library_name'] ?? null),
            extra                    : $extra,
            misc                     : $misc,
            createdAt                : RowCast::nullableString($row['created_at'] ?? null),
            updatedAt                : RowCast::nullableString($row['updated_at'] ?? null),
            parseSpeed               : MediaInfoParseSpeed::tryFrom(RowCast::nullableString($row['parse_speed'] ?? null) ?? ''),
            derivationVersion        : RowCast::int($row['derivation_version'] ?? null),
            waitsForRead             : RowCast::int($row['waits_for_read'] ?? null) === 1,
            given                    : $given,
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many tracks of a kind MediaInfo reports. It leaves out the count of a kind the file has
     * none of, which is 0. The counts stay empty on a row no reader could read.
     *
     * @param array<string, mixed> $track
     */
    private static function trackCount(array $track, string $key): ?int
    {
        return array_key_exists($key, $track) ? Cast::toIntOrNull($track[$key]) : 0;
    }

    /**
     * @param array<string, mixed> $track
     * @param array<string, mixed> $extra
     * @param array<string, mixed> $misc
     */
    public static function fromMediaInfoTrack(
        array   $track,
        int     $mediaFileId,
        int     $sourceMtime,
        int     $sourceSize,
        ?string $version,
        array   $extra,
        array   $misc,
    ): self {
        return new self(
            mediaFileId              : $mediaFileId,
            sourceMtime              : $sourceMtime,
            sourceSize               : $sourceSize,
            uniqueId                 : Cast::toStringOrNull($track['UniqueID'] ?? null),
            videoCount               : self::trackCount($track, 'VideoCount'),
            audioCount               : self::trackCount($track, 'AudioCount'),
            textCount                : self::trackCount($track, 'TextCount'),
            imageCount               : self::trackCount($track, 'ImageCount'),
            menuCount                : self::trackCount($track, 'MenuCount'),
            otherCount               : self::trackCount($track, 'OtherCount'),
            fileExtension            : Cast::toStringOrNull($track['FileExtension'] ?? null),
            format                   : Cast::toStringOrNull($track['Format'] ?? null),
            formatVersion            : Cast::toStringOrNull($track['Format_Version'] ?? null),
            formatProfile            : Cast::toStringOrNull($track['Format_Profile'] ?? null),
            codecId                  : Cast::toStringOrNull($track['CodecID'] ?? null),
            codecIdCompatible        : Cast::toStringOrNull($track['CodecID_Compatible'] ?? null),
            fileSize                 : Cast::toIntOrNull($track['FileSize'] ?? null),
            duration                 : Cast::toFloatOrNull($track['Duration'] ?? null),
            overallBitRateMode       : Cast::toStringOrNull($track['OverallBitRate_Mode'] ?? null),
            overallBitRate           : Cast::toIntOrNull($track['OverallBitRate'] ?? null),
            frameRate                : Cast::toFloatOrNull($track['FrameRate'] ?? null),
            frameCount               : Cast::toIntOrNull($track['FrameCount'] ?? null),
            streamSize               : Cast::toIntOrNull($track['StreamSize'] ?? null),
            headerSize               : Cast::toIntOrNull($track['HeaderSize'] ?? null),
            dataSize                 : Cast::toIntOrNull($track['DataSize'] ?? null),
            footerSize               : Cast::toIntOrNull($track['FooterSize'] ?? null),
            isStreamable             : Cast::toBoolOrNull($track['IsStreamable'] ?? null),
            title                    : Cast::toStringOrNull($track['Title'] ?? null),
            encodedDate              : Cast::toStringOrNull($track['Encoded_Date'] ?? null),
            taggedDate               : Cast::toStringOrNull($track['Tagged_Date'] ?? null),
            encodedApplication       : Cast::toStringOrNull($track['Encoded_Application'] ?? null),
            encodedApplicationName   : Cast::toStringOrNull($track['Encoded_Application_Name'] ?? null),
            encodedApplicationVersion: Cast::toStringOrNull($track['Encoded_Application_Version'] ?? null),
            encodedLibrary           : Cast::toStringOrNull($track['Encoded_Library'] ?? null),
            encodedLibraryName       : Cast::toStringOrNull($track['Encoded_Library_Name'] ?? null),
            mediainfoVersion         : $version,
            extra                    : $extra,
            misc                     : $misc,
        );
    }

    /**
     * A copy holding the values `$values` names by property, which only
     * {@see \App\MediaInfo\MediaInfoDerivation} gives: the values it works out, the version of its
     * rules, and MediaInfo's own values of the fields it changed.
     *
     * @param array<string, mixed> $values
     */
    public function withDerived(array $values): self
    {
        return clone($this, $values);
    }

    /**
     * A copy holding `$misc`, which the parser works out once the columns are filled.
     *
     * @param array<string, mixed> $misc
     */
    public function withMisc(array $misc): self
    {
        return clone($this, ['misc' => $misc]);
    }
}
