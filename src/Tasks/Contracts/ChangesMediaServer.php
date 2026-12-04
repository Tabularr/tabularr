<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

use App\Connections\Registry\ConnectionChange;

/**
 * The change in a media server a built-in task exists to make.
 *
 * Where one media server type alone offers it, only a connection of that type serves the task,
 * and the task's label may name the product. The task asks the connection's permission itself.
 * It sits apart from {@see Task}, because a script cannot name the change.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final readonly class ChangesMediaServer
{
    public function __construct(public ConnectionChange $change) {}
}
