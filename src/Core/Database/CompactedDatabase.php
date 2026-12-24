<?php

declare(strict_types=1);

namespace App\Core\Database;

/** A database Optimize Databases can hold, as {@see DatabaseCompaction} says it to the other processes. */
enum CompactedDatabase: string
{
    case Main = 'main';
    case Runtime = 'runtime';
}
