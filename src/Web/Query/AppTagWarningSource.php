<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Utils\RowCast;
use App\Library\TitleTags\Remote\RemoteTagRole;

/** One stored setting or rule that uses an app tag. */
final readonly class AppTagWarningSource
{
    public function __construct(
        public RemoteTagRole $role,
        public string $name,
        public bool $removeAutomatically,
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): ?self
    {
        $role = RemoteTagRole::tryFrom(RowCast::string($row['role'] ?? null));
        if ($role === null) {
            return null;
        }

        return new self(
            $role,
            RowCast::string($row['name'] ?? null),
            RowCast::bool($row['remove_automatically'] ?? null),
        );
    }
}
