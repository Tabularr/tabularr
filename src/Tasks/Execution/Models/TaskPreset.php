<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Tasks\Naming\GeneratedName;
use App\Tasks\TrackEdit\Recipe\TrackRecipeRemoval;
use JsonSerializable;

/**
 * Typed model for a row in the task_presets table.
 *
 * lastRunStatus and lastRunAt are null on every row, because
 * {@see \App\Tasks\Execution\TaskPresetRepository} selects them as `NULL`. A built-in preset
 * carries the `builtin_key` of the task declaration it was written from, and nothing edits it.
 * The `uid` is the portable id a settings bundle matches on. See {@see \App\Tasks\Execution\TaskPresetUid}.
 */
final readonly class TaskPreset implements JsonSerializable
{
    public function __construct(
        public int     $id,
        public string  $presetName,
        public string  $taskKey,
        public ?string $description,
        /** @var array<string, mixed> */
        public array   $options,
        public string  $createdAt,
        public string  $updatedAt,
        public ?string $lastRunStatus,
        public ?string $lastRunAt,
        public ?string $builtinKey = null,
        public ?string $uid = null,
        /** The name Tabularr made from the task's label, or null for a name a person gave. */
        public ?GeneratedName $generatedName = null,
    ) {}

    /**
     * The preset with its options read as this version names them.
     *
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): self
    {
        return clone($this, ['options' => $options]);
    }

    /** Whether a task declares this preset, so it is read-only. */
    public function isBuiltIn(): bool
    {
        return $this->builtinKey !== null;
    }

    /** Whether it is a track preset whose recipe can remove a track. */
    public function removesTracks(): bool
    {
        return TrackRecipeRemoval::removesTracks($this->options['track_recipe'] ?? null);
    }

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $options = self::decodeOptions($row['options_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('task_presets', 'options_json', RowCast::int($row['id'] ?? null), $problem, 'no options');
        }

        $model = new self(
            id           : RowCast::int($row['id'] ?? null),
            presetName   : RowCast::string($row['preset_name'] ?? null),
            taskKey       : RowCast::string($row['task_key'] ?? null),
            description  : RowCast::nullableString($row['description'] ?? null),
            options      : $options,
            createdAt    : RowCast::string($row['created_at'] ?? null),
            updatedAt    : RowCast::string($row['updated_at'] ?? null),
            lastRunStatus: isset($row['last_run_status']) ? RowCast::nullableString($row['last_run_status']) : null,
            lastRunAt    : isset($row['last_run_at']) ? RowCast::nullableString($row['last_run_at']) : null,
            builtinKey   : RowCast::nullableString($row['builtin_key'] ?? null),
            uid          : RowCast::nullableString($row['uid'] ?? null),
            generatedName: GeneratedName::fromStored($row['name_kind'] ?? null, $row['name_prefix'] ?? null, $row['name_suffix'] ?? null),
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Serializes to the frontend JSON shape, with snake_case keys.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id'              => $this->id,
            'preset_name'     => $this->presetName,
            'task_key'         => $this->taskKey,
            'description'     => $this->description,
            'options'         => $this->options,
            'is_built_in'     => $this->isBuiltIn(),
            'removes_tracks'  => $this->removesTracks(),
            'last_run_status' => $this->lastRunStatus,
            'last_run_at'     => $this->lastRunAt,
            'updated_at'      => $this->updatedAt,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeOptions(mixed $value, ?string &$problem): array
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
        /** @var array<string, mixed> $decoded */
        return is_array($decoded) ? $decoded : [];
    }
}
