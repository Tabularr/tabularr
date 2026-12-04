<?php

declare(strict_types=1);

namespace App\ClockFixture;

use App\Config\SettingsRegistry;

function scratchAge(float $localStart): void
{
    $cutoff = time() - SettingsRegistry::BACKUP_SCRATCH_TTL_SECONDS;
    $elapsed = time() - $localStart;
}
