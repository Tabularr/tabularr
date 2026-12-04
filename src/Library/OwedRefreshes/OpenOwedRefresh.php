<?php

declare(strict_types=1);

namespace App\Library\OwedRefreshes;

use App\Core\Database\Migration\OwedRefresh;

/** One owed refresh the user has not dismissed, with the live libraries that still owe it. */
final readonly class OpenOwedRefresh
{
    /**
     * @param array<int, string> $libraries library id to name, in name order
     */
    public function __construct(
        public OwedRefresh $refresh,
        public array       $libraries,
    ) {}
}
