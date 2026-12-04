<?php

declare(strict_types=1);

namespace App\Nfo\Storage;

use App\Core\Utils\RowCast;
use App\Nfo\Scan\NfoRole;

/** The columns of an `nfo_files` row that a scan compares and reads by. */
final readonly class NfoFileRow
{
    public function __construct(
        public int $id,
        public string $path,
        public ?NfoRole $role,
        public int $size,
        public int $mtime,
        public ?string $contentHash,
        public bool $deleted,
        public bool $owed,
        public bool $wasRead = false,
        public bool $written = false,
    ) {}

    /** The select list {@see fromRow()} reads. */
    public const string COLUMNS = 'id, file_path, role_kind, file_size, file_mtime, content_hash, deleted_at, read_owed, read_at, written_hash IS NOT NULL AS written';

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            RowCast::int($row['id'] ?? null),
            RowCast::string($row['file_path'] ?? null),
            NfoRole::tryFrom(RowCast::string($row['role_kind'] ?? null)),
            RowCast::int($row['file_size'] ?? null),
            RowCast::int($row['file_mtime'] ?? null),
            // Bytes, of which a text cast would trim some.
            is_string($row['content_hash'] ?? null) ? $row['content_hash'] : null,
            ($row['deleted_at'] ?? null) !== null,
            RowCast::int($row['read_owed'] ?? null) === 1,
            ($row['read_at'] ?? null) !== null,
            RowCast::int($row['written'] ?? null) === 1,
        );
    }
}
