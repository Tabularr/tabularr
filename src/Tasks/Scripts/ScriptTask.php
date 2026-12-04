<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * One `script_tasks` row: a file the tasks folder has held, its state, the declaration the user
 * approved and what the latest probe answered.
 *
 * `$approvedDefinition` and `$probeDefinition` hold the probe's declaration array, which
 * {@see ScriptTaskDeclaration::fromArray()} reads. The probe columns describe the latest
 * answer, and `$probeError` is set when it refused the file. `$stateBeforeMissing` is the state
 * a Missing row had when its file left, and is null on every other row.
 */
final readonly class ScriptTask
{
    /**
     * @param array<mixed>|null $approvedDefinition
     * @param array<mixed>|null $probeDefinition
     */
    public function __construct(
        public int $id,
        public string $fileName,
        public ?string $taskKey,
        public ScriptTaskState $state,
        public ?string $approvedSha256,
        public ?array $approvedDefinition,
        public ?string $approvedAt,
        public ?string $probeSha256,
        public ?array $probeDefinition,
        public ?string $probeError,
        public ?string $probedAt,
        public ?ScriptTaskState $stateBeforeMissing,
        public string $stateChangedAt,
        public string $createdAt,
    ) {}

    /** @param array<string, mixed> $row raw SQLite ASSOC row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            fileName: RowCast::string($row['file_name'] ?? null),
            taskKey: RowCast::nullableString($row['task_key'] ?? null),
            state: ScriptTaskState::tryFrom(RowCast::string($row['state'] ?? null)) ?? ScriptTaskState::Failed,
            approvedSha256: RowCast::nullableString($row['approved_sha256'] ?? null),
            approvedDefinition: self::decode(RowCast::nullableString($row['approved_definition_json'] ?? null)),
            approvedAt: RowCast::nullableString($row['approved_at'] ?? null),
            probeSha256: RowCast::nullableString($row['probe_sha256'] ?? null),
            probeDefinition: self::decode(RowCast::nullableString($row['probe_definition_json'] ?? null)),
            probeError: RowCast::nullableString($row['probe_error'] ?? null),
            probedAt: RowCast::nullableString($row['probed_at'] ?? null),
            stateBeforeMissing: ScriptTaskState::tryFrom(RowCast::string($row['state_before_missing'] ?? null)),
            stateChangedAt: RowCast::string($row['state_changed_at'] ?? null),
            createdAt: RowCast::string($row['created_at'] ?? null),
        );
    }

    /**
     * Whether the latest answer describes the file as it reads now. $sha256 is the file's
     * fingerprint, or null when the app cannot read it, which an answer refused for that reason
     * describes. A Missing row describes no file, so a file that returns needs a look.
     */
    public function answers(?string $sha256): bool
    {
        if ($this->state === ScriptTaskState::Missing || $this->probeSha256 !== $sha256) {
            return false;
        }

        return $sha256 !== null || $this->probeError !== null;
    }

    /** @return array<mixed>|null */
    private static function decode(?string $json): ?array
    {
        return $json === null ? null : Json::decodeArrayOrEmpty($json);
    }
}
