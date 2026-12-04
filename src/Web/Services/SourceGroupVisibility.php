<?php

declare(strict_types=1);

namespace App\Web\Services;

/**
 * Whether a column or rule group's source is connected, so its rules apply.
 *
 * {@see MediaServerGroupVisibility} answers from the install's connections.
 */
interface SourceGroupVisibility
{
    public function isGroupVisible(string $groupKey): bool;
}
