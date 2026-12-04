<?php

declare(strict_types=1);

namespace App\Backup;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use JsonSerializable;

/**
 * Typed model for a row in the system_backups table.
 *
 * The `config*` fields are the config snapshot taken when the backup was written. They
 * live on this row because a separate table would be one to one with it, and retention
 * pruning would then orphan a snapshot row for every backup it removed.
 *
 * {@see jsonSerialize()} omits the snapshot. The backup-list API is a metadata listing,
 * and without the override `json_encode` would ship every row's full config.json text and
 * settings dump to the browser.
 */
final readonly class SystemBackup implements JsonSerializable
{
    public function __construct(
        public int     $id,
        public string  $backupName,
        public string  $backupPath,
        public int     $backupSizeBytes,
        public string  $status,
        /** @var array<string, mixed> */
        public array   $metadata,
        public ?string $configSourcePath,
        public ?string $configJson,
        /** @var array<string, mixed> */
        public array   $configSettings,
        public string  $createdAt,
    ) {}

    /**
     * @param array<string, mixed> $row raw SQLite ASSOC row
     * @return Result<self>
     */
    public static function fromRow(array $row): Result
    {
        $problems = [];
        $metadata = RowCast::jsonToMap($row['metadata_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('system_backups', 'metadata_json', RowCast::int($row['id'] ?? null), $problem, 'no backup metadata');
        }
        $configSettings = RowCast::jsonToMap($row['config_settings_json'] ?? null, $problem);
        if ($problem !== null) {
            $problems[] = StoredJsonProblem::row('system_backups', 'config_settings_json', RowCast::int($row['id'] ?? null), $problem, 'no settings snapshot');
        }

        $model = new self(
            id             : RowCast::int($row['id'] ?? null),
            backupName     : RowCast::string($row['backup_name'] ?? null),
            backupPath     : RowCast::string($row['backup_path'] ?? null),
            backupSizeBytes: RowCast::int($row['backup_size_bytes'] ?? null),
            status         : RowCast::string($row['status'] ?? null),
            metadata       : $metadata,
            configSourcePath: RowCast::nullableString($row['config_source_path'] ?? null),
            configJson     : RowCast::nullableString($row['config_json'] ?? null),
            configSettings : $configSettings,
            createdAt      : RowCast::string($row['created_at'] ?? null),
        );
        return Result::successWithObject($model, implode(' ', $problems), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether Restore takes this row: only a backup that finished and was checked. */
    public function isRestorable(): bool
    {
        return $this->status === BackupStatus::Created->value;
    }

    /**
     * The wire shape: backup metadata only, and never the config snapshot.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return [
            'id'              => $this->id,
            'backupName'      => $this->backupName,
            'backupPath'      => $this->backupPath,
            'backupSizeBytes' => $this->backupSizeBytes,
            'status'          => $this->status,
            'metadata'        => $this->metadata,
            'createdAt'       => $this->createdAt,
        ];
    }
}
