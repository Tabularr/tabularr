<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * The connection to the main database, for code that needs nothing else of it.
 *
 * {@see MainDatabase} is the app's. The preset preview reads its invented library through another.
 */
interface MainConnection
{
    public function getDb(): SqliteConnection;
}
