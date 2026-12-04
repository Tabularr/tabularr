<?php

declare(strict_types=1);

namespace App\Tasks\System;

/**
 * What a backup copy's button does. `$path` is where the copy goes, which is also the path the
 * launch locks, and `$refusal` is the button's reason when it is grayed out.
 */
final readonly class BackupCopyAction
{
    public function __construct(
        public BackupCopyActionKind $kind,
        public string $path,
        public string $refusal,
    ) {}

    public function isRefused(): bool
    {
        return $this->refusal !== '';
    }
}
