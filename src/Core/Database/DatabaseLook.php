<?php

declare(strict_types=1);

namespace App\Core\Database;

/** What {@see DatabaseStartupCheck::look()} found, for a command that only looks. */
final readonly class DatabaseLook
{
    public function __construct(
        public DatabaseFileInspection $main,
        /** Why a start would stop, or null when it would go on. */
        public ?DatabaseUnavailable   $unavailable,
    ) {}
}
