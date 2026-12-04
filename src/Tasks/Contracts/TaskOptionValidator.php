<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

/** Refuses an invalid combination of task options before a run exists. */
interface TaskOptionValidator
{
    /** @param array<string, mixed> $options */
    public static function optionRefusal(array $options): ?string;
}
