<?php

declare(strict_types=1);

namespace App\Web\Services\PinnedTasks;

/**
 * How the pinned tasks are ordered wherever they are listed.
 *
 * Alphabetical sorts them by label. Custom keeps the order the user dragged them into, and a
 * task pinned after that goes to the bottom.
 */
enum PinnedTaskOrder: string
{
    case Alphabetical = 'alphabetical';
    case Custom = 'custom';
}
