<?php

declare(strict_types=1);

namespace App\Library\Release;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;

/** The release facts and local overrides for one file.
 * @phpstan-type ReleasePatch array{source?: ?string, resolution?: ?int, quality_name?: ?string, streaming_service?: ?string, release_group?: ?string, edition?: ?string, proper?: bool, repack?: bool, version?: ?string, notes?: ?string, revision_real?: ?int}
 */
final readonly class ReleaseFacts
{
    /** @var list<string> */
    public const array FIELDS = ['source', 'resolution', 'quality_name', 'streaming_service', 'release_group', 'edition', 'proper', 'repack', 'version', 'revision_real', 'notes'];

    public function __construct(
        public ?string $source,
        public ?int $resolution,
        public ?string $qualityName,
        public ?string $streamingService,
        public ?string $releaseGroup,
        public ?string $edition,
        public bool $proper,
        public bool $repack,
        public ?string $version,
        public ?string $notes = null,
        public ?int $revisionReal = null,
        /** @var list<string> */
        public array $overrides = [],
    ) {}

    public static function empty(): self
    {
        return new self(null, null, null, null, null, null, false, false, null);
    }

    /** @param ReleasePatch $changed */
    public function withChanged(array $changed, bool $markOverrides = true): self
    {
        return new self(
            array_key_exists('source', $changed) ? $changed['source'] : $this->source,
            array_key_exists('resolution', $changed) ? $changed['resolution'] : $this->resolution,
            array_key_exists('quality_name', $changed) ? $changed['quality_name'] : $this->qualityName,
            array_key_exists('streaming_service', $changed) ? $changed['streaming_service'] : $this->streamingService,
            array_key_exists('release_group', $changed) ? $changed['release_group'] : $this->releaseGroup,
            array_key_exists('edition', $changed) ? $changed['edition'] : $this->edition,
            array_key_exists('proper', $changed) ? $changed['proper'] : $this->proper,
            array_key_exists('repack', $changed) ? $changed['repack'] : $this->repack,
            array_key_exists('version', $changed) ? $changed['version'] : $this->version,
            array_key_exists('notes', $changed) ? $changed['notes'] : $this->notes,
            array_key_exists('revision_real', $changed) ? $changed['revision_real'] : $this->revisionReal,
            $markOverrides ? array_values(array_unique([...$this->overrides, ...array_keys($changed)])) : $this->overrides,
        );
    }

    /** @param list<string> $fields */
    public function withoutOverrides(array $fields): self
    {
        return new self(
            $this->source,
            $this->resolution,
            $this->qualityName,
            $this->streamingService,
            $this->releaseGroup,
            $this->edition,
            $this->proper,
            $this->repack,
            $this->version,
            $this->notes,
            $this->revisionReal,
            array_values(array_diff($this->overrides, $fields)),
        );
    }

    public function value(string $field): string|int|bool|null
    {
        return match ($field) {
            'source' => $this->source, 'resolution' => $this->resolution, 'quality_name' => $this->qualityName,
            'streaming_service' => $this->streamingService, 'release_group' => $this->releaseGroup,
            'edition' => $this->edition, 'proper' => $this->proper, 'repack' => $this->repack,
            'version' => $this->version, 'notes' => $this->notes, 'revision_real' => $this->revisionReal,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $overridesJson = RowCast::string($row['overrides_json'] ?? '[]');
        $overrides = trim($overridesJson) === '' ? [] : Json::decodeValue($overridesJson, $jsonError);
        if (!is_array($overrides)) {
            $problems[] = StoredJsonProblem::row('media_file_releases', 'overrides_json', RowCast::int($row['media_file_id'] ?? null), $jsonError ?? 'Expected an array or object.', 'no release overrides');
            $overrides = [];
        }
        $model = new self(
            self::nullableString($row, 'source'),
            self::nullableInt($row, 'resolution'),
            self::nullableString($row, 'quality_name'),
            self::nullableString($row, 'streaming_service'),
            self::nullableString($row, 'release_group'),
            self::nullableString($row, 'edition'),
            RowCast::bool($row['proper'] ?? false),
            RowCast::bool($row['repack'] ?? false),
            self::nullableString($row, 'version'),
            self::nullableString($row, 'notes'),
            self::nullableInt($row, 'revision_real'),
            array_values(array_filter(
                $overrides,
                static fn(mixed $field): bool => is_string($field) && in_array($field, self::FIELDS, true),
            )),
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** @param array<string, mixed> $row */
    private static function nullableString(array $row, string $key): ?string
    {
        $value = RowCast::string($row[$key] ?? '');

        return $value !== '' ? $value : null;
    }

    /** @param array<string, mixed> $row */
    private static function nullableInt(array $row, string $key): ?int
    {
        if (!isset($row[$key]) || $row[$key] === '') {
            return null;
        }

        return RowCast::int($row[$key]);
    }
}
