<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\SettingsRegistry;

/**
 * A media server type's measured cost of fetching one item by id and of walking one library
 * file, which a scoped pass weighs before it fetches titles by id, and the walk cost a scan's
 * progress bar spends.
 *
 * A type that declares none gets the slowest measured fetch and the cheapest measured walk, so
 * an uncalibrated server leans toward the walk. Its bar cost is the slowest measured walk, so
 * the bar never runs ahead of one.
 */
final readonly class ConnectionScopeCosts
{
    /**
     * @param int $targetedItemMicroseconds The mean cost of fetching one remote item by id.
     * @param int $walkFileMicroseconds The cheapest measured cost of walking one file of a library.
     * @param int $scanWalkFileMicroseconds The cost of walking one file of a library that a scan's
     *        progress bar spends, measured on a whole scan's walk.
     */
    public function __construct(
        public int $targetedItemMicroseconds = SettingsRegistry::MEDIASERVER_TARGETED_ITEM_COST_MICROSECONDS,
        public int $walkFileMicroseconds = SettingsRegistry::MEDIASERVER_WALK_FILE_COST_MICROSECONDS,
        public int $scanWalkFileMicroseconds = SettingsRegistry::MEDIASERVER_SCAN_WALK_FILE_COST_MICROSECONDS,
    ) {}
}
