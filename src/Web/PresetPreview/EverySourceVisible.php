<?php

declare(strict_types=1);

namespace App\Web\PresetPreview;

use App\Web\Services\SourceGroupVisibility;

/**
 * Counts every service as connected, so a preset that reads any of them is drawn.
 */
final readonly class EverySourceVisible implements SourceGroupVisibility
{
    public function isGroupVisible(string $groupKey): bool
    {
        return true;
    }

    public function unusableConnections(string $groupKey): array
    {
        return [];
    }
}
