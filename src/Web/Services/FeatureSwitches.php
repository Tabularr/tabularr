<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Web\Config\Feature;
use App\Web\Config\FeatureSetting;

/**
 * Whether each {@see Feature} is on, read from its switch.
 *
 * {@see TopbarCounts::alerts()} reads it to leave the alert page of a feature that is off out of
 * the top bar and its Pages menu.
 */
final readonly class FeatureSwitches
{
    public function __construct(private Config $config) {}

    /** Whether any of the feature's switches is on. */
    public function isOn(Feature $feature): bool
    {
        foreach ($feature->switches() as $switch) {
            if ($this->isSwitchOn($switch)) {
                return true;
            }
        }

        return false;
    }

    /** Whether one switch of a feature is on. */
    public function isSwitchOn(FeatureSetting $switch): bool
    {
        return $this->config->settingBool($switch->key);
    }
}
