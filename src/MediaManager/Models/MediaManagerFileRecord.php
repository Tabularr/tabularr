<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;

/**
 * The one typed model for a row in the mediamanager_files table.
 *
 * {@see \App\Connections\Servarr\Models\ServarrApiFile} is the separate API ingest DTO, carrying HTTP JSON in API-shaped
 * fields and never a row, and {@see \App\Connections\Servarr\Services\ServarrSyncService} derives this
 * row's payload from it.
 *
 * `languages` and `custom_formats` hold the reduced forms rather than the API's. The sync
 * service narrows both before writing: languages are stored as bare names such as
 * `["English","Japanese"]`, and custom formats as remote ids such as `[95,87]`, because the
 * names live once in `mediamanager_custom_formats` rather than being repeated on every file row.
 * The ids are rows of `mediamanager_file_custom_formats`, which the repository reads back as
 * `custom_formats_json` in list order.
 */
final readonly class MediaManagerFileRecord
{
    public function __construct(
        public int     $id,
        public int     $mediaFileId,
        public int     $connectionId,
        public string  $service,
        public string  $remoteFileId,
        public ?string $remoteAddedAt,
        public ?string $releaseGroup,
        /** @var list<string> language names, as stored */
        public array   $languages,
        public ?string $qualityName,
        public ?string $qualitySource,
        public ?int    $qualityResolution,
        /** @var list<int> mediamanager_custom_formats ids, as stored */
        public array   $customFormats,
        public int     $customFormatScore,
        public bool    $qualityCutoffNotMet,
        public ?string $edition,
        public string  $createdAt,
        public string  $updatedAt,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $languages = self::decodeLanguages($row['languages_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediamanager_files', 'languages_json', RowCast::int($row['id'] ?? null), $problem, 'no languages');
        }
        $customFormats = self::decodeCustomFormats($row['custom_formats_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('mediamanager_files', 'custom_formats_json', RowCast::int($row['id'] ?? null), $problem, 'no custom formats');
        }

        $model = new self(
            id                 : RowCast::int($row['id'] ?? null),
            mediaFileId        : RowCast::int($row['media_file_id'] ?? null),
            connectionId       : RowCast::int($row['connection_id'] ?? null),
            service            : RowCast::string($row['service'] ?? null),
            remoteFileId       : RowCast::string($row['remote_file_id'] ?? null),
            remoteAddedAt      : RowCast::nullableString($row['remote_added_at'] ?? null),
            releaseGroup       : RowCast::nullableString($row['release_group'] ?? null),
            languages          : $languages,
            qualityName        : RowCast::nullableString($row['quality_name'] ?? null),
            qualitySource      : RowCast::nullableString($row['quality_source'] ?? null),
            qualityResolution  : RowCast::nullableInt($row['quality_resolution'] ?? null),
            customFormats      : $customFormats,
            customFormatScore  : RowCast::int($row['custom_format_score'] ?? null),
            qualityCutoffNotMet: RowCast::bool($row['quality_cutoff_not_met'] ?? null),
            edition            : RowCast::nullableString($row['edition'] ?? null),
            createdAt          : RowCast::string($row['created_at'] ?? null),
            updatedAt          : RowCast::string($row['updated_at'] ?? null),
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The row as a flat map from column to value, matching the `SELECT *` column names. The
     * diagnostic XML dump, which serializes rows generically, uses it.
     *
     * The key order matters, because the dump renders attributes in array order, so this
     * matches the table's column order. The two JSON
     * columns are handed back encoded, because the dump writes XML attributes and an array is
     * not a value an attribute can hold.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'                     => $this->id,
            'media_file_id'          => $this->mediaFileId,
            'connection_id'          => $this->connectionId,
            'service'                => $this->service,
            'remote_file_id'         => $this->remoteFileId,
            'remote_added_at'        => $this->remoteAddedAt,
            'release_group'          => $this->releaseGroup,
            'languages_json'         => Json::encodeDisplayValue($this->languages),
            'quality_name'           => $this->qualityName,
            'quality_source'         => $this->qualitySource,
            'quality_resolution'     => $this->qualityResolution,
            'custom_formats_json'    => Json::encodeDisplayValue($this->customFormats),
            'custom_format_score'    => $this->customFormatScore,
            'quality_cutoff_not_met' => $this->qualityCutoffNotMet,
            'edition'                => $this->edition,
            'created_at'             => $this->createdAt,
            'updated_at'             => $this->updatedAt,
        ];
    }

    /**
     * @return list<string>
     */
    private static function decodeLanguages(mixed $value, ?string &$problem): array
    {
        $problem = null;
        return Cast::toStringList(self::decodeList($value, $problem), stringsOnly: true);
    }

    /**
     * @return list<int>
     */
    private static function decodeCustomFormats(mixed $value, ?string &$problem): array
    {
        $problem = null;
        $out = [];
        foreach (self::decodeList($value, $problem) as $entry) {
            if (is_int($entry)) {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * @return list<mixed>
     */
    private static function decodeList(mixed $value, ?string &$problem): array
    {
        $problem = null;
        $s = is_scalar($value) ? (string) $value : '';
        if ($s === '') {
            return [];
        }

        $decoded = Json::decodeValue($s, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }

        // A JSON object is not a list, and array_values() on one invents entries out of its
        // values, turning `{"a":1}` into `[1]`, a custom-format id that was never stored.
        return is_array($decoded) && array_is_list($decoded) ? $decoded : [];
    }
}
