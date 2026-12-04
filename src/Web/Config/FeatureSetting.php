<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * One setting of a {@see Feature}: its key in {@see \App\Config\SettingsRegistry}, the name and
 * the description a person reads, and the control it is drawn with. Setup's Features step and the
 * feature's Settings page both draw the setting from this, so the two say the same thing, but
 * the step may show a shorter description, `$brief`, that says only what a new person needs to
 * choose, while the Settings page keeps the whole of it. A setting whose `$inSetup` is false is
 * left out of the step and kept on its Settings page, for a setting a new person should not turn on
 * while setting up, and the step then saves nothing for it, so it keeps the value it has.
 */
final readonly class FeatureSetting
{
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public FeatureControl $control = FeatureControl::Switch,
        public string $brief = '',
        public bool $inSetup = true,
    ) {}

    /** The description Setup's Features step shows: the brief one, or the whole one when there is none. */
    public function setupDescription(): string
    {
        return $this->brief !== '' ? $this->brief : $this->description;
    }
}
