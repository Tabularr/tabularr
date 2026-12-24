<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * One task in the list beside a run option's switch on Settings → Tasks: the value it runs
 * with, and whether that value comes from the switch or from the task itself. A run option
 * with more than two values names the value in `valueLabel`, and `on` then says whether its dot
 * is lit.
 */
final readonly class TaskOptionValue
{
    public function __construct(
        public string $key,
        public string $label,
        public bool $on,
        public bool $followsSwitch,
        public string $valueLabel = '',
        /** The task's own Finished Output, which gives way to a stricter setting, or an empty string. */
        public string $ownValue = '',
    ) {}

    /** The value as the list shows it: the named value, or On or Off. */
    public function shown(): string
    {
        return $this->valueLabel !== '' ? $this->valueLabel : ($this->on ? 'On' : 'Off');
    }
}
