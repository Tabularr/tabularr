<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;

/** An {@see SqliteConnection} that records the text of every statement it prepares. */
final class PrepareRecordingSqliteConnection extends SqliteConnection
{
    /** @var list<string> */
    public array $prepared = [];

    public function prepare(string $query): SqliteStatement|false
    {
        $this->prepared[] = $query;

        return parent::prepare($query);
    }
}
