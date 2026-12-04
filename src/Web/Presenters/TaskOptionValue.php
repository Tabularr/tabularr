<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * One task in the list beside a run option's switch on Settings → Tasks: the value it runs
 * with, and whether that value comes from the switch or from the task itself.
 */
final readonly class TaskOptionValue
{
    public function __construct(
        public string $key,
        public string $label,
        public bool $on,
        public bool $followsSwitch,
    ) {}
}
