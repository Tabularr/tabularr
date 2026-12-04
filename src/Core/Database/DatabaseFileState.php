<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * What {@see DatabaseFileInspector} found at a database path before anything opened it for use.
 *
 * `DiskFull` and `NotBuilt` are a new database this start could not build, which
 * {@see \App\Kernel\Bootstrap} finds later. Only `Usable` lets a start go on unasked. `Missing` and `Empty` are a new install's normal
 * state, and {@see DatabaseStartupCheck} decides when they are not.
 */
enum DatabaseFileState: string
{
    case Usable = 'usable';
    case Missing = 'missing';
    case Empty = 'empty';
    case Unopenable = 'unopenable';
    case NotADatabase = 'not_a_database';
    case Damaged = 'damaged';
    case DiskFull = 'disk_full';
    case NotBuilt = 'not_built';

    /** Whether the file holds bytes SQLite refuses, so moving it aside loses nothing readable. */
    public function isUnreadable(): bool
    {
        return $this === self::NotADatabase || $this === self::Damaged;
    }

    /** A short sentence-case description for logs and the recovery page. */
    public function describe(): string
    {
        return match ($this) {
            self::Usable       => 'The database opens normally',
            self::Missing      => 'The database file is missing',
            self::Empty        => 'The database file is empty',
            self::Unopenable   => 'The database file cannot be opened',
            self::NotADatabase => 'The database file is not a SQLite database',
            self::Damaged      => 'The database file is damaged',
            self::DiskFull     => 'The database could not be created, because its disk is full',
            self::NotBuilt     => 'The database could not be created',
        };
    }
}
