<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\RowCast;

/** One catalog tag and its membership on the title being edited. */
final readonly class TitleAppTagEditorTag
{
    public function __construct(public string $key, public string $name, public bool $current) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(RowCast::string($row['remote_key'] ?? null), RowCast::string($row['name'] ?? null), RowCast::bool($row['current'] ?? null));
    }
}
