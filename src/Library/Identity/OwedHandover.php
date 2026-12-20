<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * One `title-handover` row of the owed work ledger: the files the scan that started at `$scanStartedAt`
 * relinked from title `$fromTitleId` to line `$toItemId`. See {@see OwedHandoverRepository}.
 */
final readonly class OwedHandover
{
    public function __construct(
        public int $fromTitleId,
        public int $toItemId,
        public string $scanStartedAt,
        public int $files,
    ) {}
}
