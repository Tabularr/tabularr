<?php

declare(strict_types=1);

namespace App\Tasks\Contracts;

/** Supplies task option choices derived from the installed catalogs. */
interface TaskOptionSchemaProvider
{
    /** @return list<array<string, mixed>> */
    public static function taskOptionsSchema(): array;
}
