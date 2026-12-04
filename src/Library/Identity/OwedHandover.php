<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * One row of `runtime.scan_owed_handovers`: the files the scan that started at `$scanStartedAt`
 * relinked from item `$fromItemId` to item `$toItemId`. See {@see OwedHandoverRepository}.
 */
final readonly class OwedHandover
{
    public function __construct(
        public int $fromItemId,
        public int $toItemId,
        public string $scanStartedAt,
        public int $files,
    ) {}
}
