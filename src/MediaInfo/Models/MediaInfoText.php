<?php

declare(strict_types=1);

namespace App\MediaInfo\Models;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;

final readonly class MediaInfoText
{
    /** @param array<string, mixed> $extra */
    /** @param array<string, mixed> $misc */
    public function __construct(
        public ?int    $id = null,
        public int     $mediaFileId = 0,
        public ?int    $streamOrder = null,
        public ?int    $streamKindOrder = null,
        public ?int    $trackId = null,
        public ?string $uniqueId = null,
        public ?string $format = null,
        public ?string $codecId = null,
        public ?float  $duration = null,
        public ?int    $bitRate = null,
        public ?float  $frameRate = null,
        public ?int    $frameCount = null,
        public ?int    $elementCount = null,
        public ?string $compressionMode = null,
        public ?int    $streamSize = null,
        public ?string $title = null,
        public ?string $language = null,
        public ?string $languageNormalized = null,
        public ?string $serviceKind = null,
        public ?bool   $default = null,
        public ?bool   $forced = null,
        /** @var array<string, mixed> */
        public array   $extra = [],
        /** @var array<string, mixed> */
        public array   $misc = [],
        /**
         * MediaInfo's own value of each field of this track a derivation changed, by column, which
         * {@see \App\MediaInfo\MediaInfoDerivation} works the track out from again. It is empty when no
         * derivation changed a value, and on a row stored before Tabularr kept them.
         *
         * @var array<string, mixed>
         */
        public array   $given = [],
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $extra = RowCast::jsonToMap($row['extra_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_text_tracks', 'extra_json', RowCast::int($row['id'] ?? null), $problem, 'no extra fields');
        }
        $misc = RowCast::jsonToMap($row['misc_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_text_tracks', 'misc_json', RowCast::int($row['id'] ?? null), $problem, 'no miscellaneous fields');
        }
        $given = RowCast::jsonToMap($row['given_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediainfo_text_tracks', 'given_json', RowCast::int($row['id'] ?? null), $problem, "no values of MediaInfo's own");
        }

        $model = new self(
            id                   : RowCast::nullableInt($row['id'] ?? null),
            mediaFileId          : RowCast::int($row['media_file_id'] ?? null),
            streamOrder          : RowCast::nullableInt($row['stream_order'] ?? null),
            streamKindOrder      : RowCast::nullableInt($row['stream_kind_order'] ?? null),
            trackId              : RowCast::nullableInt($row['track_id'] ?? null),
            uniqueId             : RowCast::nullableString($row['unique_id'] ?? null),
            format               : RowCast::nullableString($row['format'] ?? null),
            codecId              : RowCast::nullableString($row['codec_id'] ?? null),
            duration             : RowCast::nullableFloat($row['duration'] ?? null),
            bitRate              : RowCast::nullableInt($row['bit_rate'] ?? null),
            frameRate            : RowCast::nullableFloat($row['frame_rate'] ?? null),
            frameCount           : RowCast::nullableInt($row['frame_count'] ?? null),
            elementCount         : RowCast::nullableInt($row['element_count'] ?? null),
            compressionMode      : RowCast::nullableString($row['compression_mode'] ?? null),
            streamSize           : RowCast::nullableInt($row['stream_size'] ?? null),
            title                : RowCast::nullableString($row['title'] ?? null),
            language             : RowCast::nullableString($row['language'] ?? null),
            languageNormalized   : RowCast::nullableString($row['language_normalized'] ?? null),
            serviceKind          : RowCast::nullableString($row['service_kind'] ?? null),
            default              : RowCast::nullableBool($row['default'] ?? null),
            forced               : RowCast::nullableBool($row['forced'] ?? null),
            extra                : $extra,
            misc                 : $misc,
            given                         : $given,
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Build from a parsed MediaInfo JSON text track.
     *
     * `$language` and `$languageNormalized` are pre-processed by the parser through
     * parseLanguage(). `$misc` is the already-extracted misc map.
     *
     * @param array<string, mixed> $track decoded MediaInfo JSON track
     * @param array<string, mixed> $misc remaining unmapped fields from extractMisc()
     */
    public static function fromMediaInfoTrack(
        array   $track,
        int     $mediaFileId,
        int     $streamKindOrder,
        ?string $language,
        ?string $languageNormalized,
        array   $misc,
    ): self {
        /** @var array<string, mixed> $extra */
        $extra = is_array($track['extra'] ?? null) ? $track['extra'] : [];

        return new self(
            mediaFileId          : $mediaFileId,
            streamOrder          : Cast::toIntOrNull($track['StreamOrder'] ?? null),
            streamKindOrder      : $streamKindOrder,
            trackId              : Cast::toIntOrNull($track['ID'] ?? null),
            uniqueId             : Cast::toStringOrNull($track['UniqueID'] ?? null),
            format               : Cast::toStringOrNull($track['Format'] ?? null),
            codecId              : Cast::toStringOrNull($track['CodecID'] ?? null),
            duration             : Cast::toFloatOrNull($track['Duration'] ?? null),
            bitRate              : Cast::toIntOrNull($track['BitRate'] ?? null),
            frameRate            : Cast::toFloatOrNull($track['FrameRate'] ?? null),
            frameCount           : Cast::toIntOrNull($track['FrameCount'] ?? null),
            elementCount         : Cast::toIntOrNull($track['ElementCount'] ?? null),
            compressionMode      : Cast::toStringOrNull($track['Compression_Mode'] ?? null),
            streamSize           : Cast::toIntOrNull($track['StreamSize'] ?? null),
            title                : Cast::toStringOrNull($track['Title'] ?? null),
            language             : $language,
            languageNormalized   : $languageNormalized,
            serviceKind          : Cast::toStringOrNull($track['ServiceKind'] ?? null),
            default              : Cast::toBoolOrNull($track['Default'] ?? null),
            forced               : Cast::toBoolOrNull($track['Forced'] ?? null),
            extra                : $extra,
            misc                 : $misc,
        );
    }

    /** A copy holding the track's length in seconds, which {@see \App\MediaInfo\LateClockLength} sets. */
    public function withDuration(?float $duration): self
    {
        return clone($this, ['duration' => $duration]);
    }

    /**
     * A copy holding the values `$values` names by property, which only
     * {@see \App\MediaInfo\MediaInfoDerivation} gives: the values it works out and MediaInfo's own
     * values of the fields it changed.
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
