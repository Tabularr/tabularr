<?php

declare(strict_types=1);

namespace App\Web\Services;

/** Hashes a file selection independently of query delivery order. */
final class SelectionHash
{
    /** @param array<int> $ids */
    public static function ofIds(array $ids): string
    {
        sort($ids, SORT_NUMERIC);

        return hash('sha256', implode(',', $ids));
    }
}
