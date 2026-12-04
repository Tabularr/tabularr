<?php

declare(strict_types=1);

// Not flagged: the current schema declares the stored values.

namespace App\Core\Database\Schema;

final class SchemaFixture
{
    public function sql(): string
    {
        return "CREATE TABLE t (kind TEXT CHECK (kind IN ('movie', 'series', 'album')))";
    }
}
