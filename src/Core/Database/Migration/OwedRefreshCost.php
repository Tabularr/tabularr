<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * How much an owed refresh costs to run, which decides whether its Run asks first.
 *
 * A heavy run shows the confirmation the Libraries header menu shows for its preset.
 */
enum OwedRefreshCost: string
{
    /** A run that finishes in about the time a scan takes. */
    case Light = 'light';

    /** A run that refreshes every title in scope and can take hours. */
    case Heavy = 'heavy';
}
