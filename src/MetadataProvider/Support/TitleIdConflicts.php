<?php

declare(strict_types=1);

namespace App\MetadataProvider\Support;

use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;

/**
 * The SQL of `media_title_id_conflicts`, the table that says which source of a title names other IDs
 * than the title's other sources, which the media table shows as ID Conflict. See
 * {@see \App\Core\Database\Schema\CurrentSchema::TITLE_ID_CONFLICTS}.
 *
 * A source is a metadata provider's row of the title, by its connection, or the title's NFO file,
 * whose connection is {@see NFO_FILE} as it is for the NFO file's people in `media_title_people`.
 * A row says the source conflicts, and a source with no row does not, so a provider row and an NFO
 * file keep only what their source gave, and the comparison Tabularr made of them lives here. The
 * provider's anchor writes its row's conflict with every write of the anchor, and
 * {@see \App\MetadataProvider\NfoIds\NfoIdConflictFlags} writes the NFO file's when the merge
 * compares the file with the other sources.
 *
 * A title's deletion takes its rows by the foreign key, and a provider row's deletion takes the row of
 * its connection by a trigger, see {@see \App\Core\Database\Schema\CurrentSchema::TITLE_ID_CONFLICTS_PROVIDER_DELETED}.
 * Every alias is a code-built literal, and nothing here quotes a value.
 */
final class TitleIdConflicts
{
    public const string TABLE = 'media_title_id_conflicts';

    /** The connection of the title's NFO file, which is no connection. */
    public const int NFO_FILE = 0;

    /**
     * The SQL boolean that the source of the title `$titleExpr` names and of the connection
     * `$connectionExpr` names conflicts, as a seek on the table's key.
     */
    public static function existsSql(string $titleExpr, string $connectionExpr): string
    {
        return 'EXISTS (SELECT 1 FROM ' . self::TABLE . ' _tic WHERE _tic.media_title_id = ' . $titleExpr . ' AND _tic.connection_id = ' . $connectionExpr . ')';
    }

    /** The SQL boolean that the provider row under `$providerAlias` conflicts. */
    public static function providerSql(string $providerAlias): string
    {
        return self::existsSql($providerAlias . '.media_title_id', $providerAlias . '.connection_id');
    }

    /**
     * The flag of the source row under `$alias`, a provider row or an NFO file's `nfo_titles` row as
     * `$provider` says, as 1 or 0, and NULL where the alias holds no row, as the column of the row
     * read when the row stood alone, for a value or a condition the media table builds from a field.
     * The cast gives the flag the INTEGER affinity the column had, so a filter's value, which is bound
     * as text, compares as a number.
     */
    public static function flagSql(string $alias, bool $provider): string
    {
        return 'CAST(CASE WHEN ' . $alias . '.id IS NULL THEN NULL WHEN '
            . self::existsSql($alias . '.media_title_id', $provider ? $alias . '.connection_id' : (string) self::NFO_FILE)
            . ' THEN 1 ELSE 0 END AS INTEGER)';
    }

    /**
     * Writes whether the source of `$titleId` and `$connectionId` conflicts, inside the caller's
     * transaction. A source that keeps its answer writes nothing.
     *
     * @return Result<int> The rows written.
     */
    public static function write(SqliteStatementRunner $runner, int $titleId, int $connectionId, bool $conflict): Result
    {
        return $runner->execute(
            $conflict
                ? 'INSERT OR IGNORE INTO ' . self::TABLE . ' (media_title_id, connection_id) VALUES (:media_title_id, :connection_id)'
                : 'DELETE FROM ' . self::TABLE . ' WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'title id conflict write',
            LogCategory::forClass(self::class),
        );
    }
}
