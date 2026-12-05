<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\SqliteConnection;
use App\Core\Models\Result;

/**
 * Backs up the main database before the first step of an update changes it.
 *
 * {@see SchemaMigrator} asks it before its first step, and an update that gets no backup changes
 * nothing. The backups live a layer above the schema, so this port is the one thing the migrator
 * knows of them, and {@see \App\Backup\PreUpdateBackup} implements it.
 */
interface UpdateBackup
{
    /**
     * Copies the database `$db` opens, whose file is `$dbPath` and whose schema is `$fromVersion`.
     *
     * @return Result<string> The path of the whole copy, or a failure whose message says why no
     *                        copy was made and what a person does about it.
     */
    public function take(SqliteConnection $db, string $dbPath, int $fromVersion): Result;

    /**
     * Why this install makes no backup before an update, as the end of a sentence that starts
     * "No backup was made before the update, because", or '' when it makes one. Only a data root
     * that holds throwaway data skips it.
     */
    public function skippedBecause(): string;
}
