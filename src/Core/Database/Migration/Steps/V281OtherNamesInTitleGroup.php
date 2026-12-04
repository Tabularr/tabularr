<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v280 to v281: a metadata provider's Other Names column moves from its Details group to its Title
 * group, so a saved preset, rule, or template that names it follows.
 *
 * Every connection stores a title's other names, and Detailed adds only each name's language,
 * country, or type, so Other Names now shows with Standard too, which needs a group that Standard
 * brings. A saved column, sort, or template names the field by its key, such as
 * `themoviedb_details.other_names`, and a filter, style, or tag rule names the group and the field
 * apart, so the step rewrites both shapes in every store that holds them. A value it cannot read
 * as JSON is left as it is, because Tabularr reads it the same way, and the step reads each value
 * without turning an empty object into an empty list, so nothing else in a row changes.
 */
final class V281OtherNamesInTitleGroup implements MigrationStep
{
    /** The field that moves. */
    private const string FIELD = 'other_names';

    /**
     * Each provider's Details group and the Title group the field moves to, written out here
     * rather than read from the provider registry, so the step does the same work whatever later
     * versions add or rename.
     */
    private const array GROUPS = [
        'themoviedb_details' => 'themoviedb_title',
        'thetvdb_details' => 'thetvdb_title',
    ];

    /** Each table and JSON column that can name a media table field, with the table's key column. */
    private const array STORES = [
        ['ui_presets', 'id', 'config_json'],
        ['tag_definitions', 'id', 'config_json'],
        ['tag_groups', 'id', 'join_filters_json'],
        ['tag_sync_connections', 'connection_id', 'filters_json'],
        ['task_presets', 'id', 'options_json'],
    ];

    public function targetVersion(): int
    {
        return 281;
    }

    public function describe(): string
    {
        return 'Moving the Other Names column of TMDB and TVDB to their Title groups';
    }

    /**
     * The old key of each provider's Other Names and its new key.
     *
     * @return array<string, string>
     */
    public static function movedKeys(): array
    {
        $keys = [];
        foreach (self::GROUPS as $old => $new) {
            $keys[$old . '.' . self::FIELD] = $new . '.' . self::FIELD;
        }

        return $keys;
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::STORES as [$table, $idColumn, $jsonColumn]) {
            if (!$ddl->columnExists($table, $jsonColumn) || !$ddl->columnExists($table, $idColumn)) {
                continue;
            }
            $moved = self::moveStore($db, $table, $idColumn, $jsonColumn);
            if ($moved->isFailure()) {
                return $moved;
            }
        }

        /** @var Result<null> */
        return Result::success('Other Names moved to the Title groups.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The value with every old key replaced, as JSON text, or null when it names none or is no JSON.
     */
    public static function moved(string $json): ?string
    {
        $value = Json::decodeValue($json, $problem, false);
        if ($problem !== null) {
            return null;
        }
        $changed = false;
        $result = self::walk($value, $changed);

        return $changed ? Json::encodeValue($result) : null;
    }

    /** @return Result<null> */
    private static function moveStore(SqliteConnection $db, string $table, string $idColumn, string $jsonColumn): Result
    {
        /* sql-identifier: the table and columns are this step's own constants */
        $select = $db->prepare('SELECT ' . $idColumn . ' AS id, ' . $jsonColumn . " AS stored FROM {$table} WHERE " . $jsonColumn . " LIKE '%" . self::FIELD . "%'");
        /* sql-identifier: the table and columns are this step's own constants */
        $update = $db->prepare("UPDATE {$table} SET " . $jsonColumn . ' = :stored WHERE ' . $idColumn . ' = :id');
        if ($select === false || $update === false) {
            return self::failure('Could not prepare the move of Other Names in ' . $table . ': ' . $db->lastErrorMsg());
        }
        $result = $select->execute();
        $rows = $result === false ? false : $result->fetchAll(SQLITE3_ASSOC);
        if ($result !== false) {
            $result->finalize();
        }
        $select->close();
        if ($rows === false) {
            $update->close();

            return self::failure('Could not read ' . $table . ': ' . $db->lastErrorMsg());
        }
        foreach ($rows as $row) {
            $moved = self::moved(RowCast::string($row['stored'] ?? null));
            if ($moved === null) {
                continue;
            }
            $update->reset();
            $update->bindValue(':stored', $moved, SQLITE3_TEXT);
            $update->bindValue(':id', RowCast::int($row['id'] ?? null), SQLITE3_INTEGER);
            if ($update->execute() === false) {
                $update->close();

                return self::failure('Could not move Other Names in ' . $table . ': ' . $db->lastErrorMsg());
            }
        }
        $update->close();

        /** @var Result<null> */
        return Result::success('Other Names moved in ' . $table . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The value with each old key in a string replaced, and each object that names an old group
     * and the field apart, as a rule does, moved to the new group.
     */
    private static function walk(mixed $value, bool &$changed): mixed
    {
        if (is_string($value)) {
            $replaced = strtr($value, self::movedKeys());
            $changed = $changed || $replaced !== $value;

            return $replaced;
        }
        if (is_array($value)) {
            foreach ($value as $index => $item) {
                $value[$index] = self::walk($item, $changed);
            }

            return $value;
        }
        if (!$value instanceof \stdClass) {
            return $value;
        }
        $source = $value->source ?? null;
        $field = $value->field ?? null;
        foreach (get_object_vars($value) as $name => $item) {
            $value->{$name} = self::walk($item, $changed);
        }
        if (is_string($source) && $field === self::FIELD && isset(self::GROUPS[$source])) {
            $value->source = self::GROUPS[$source];
            $changed = true;
        }

        return $value;
    }

    /** @return Result<null> */
    private static function failure(string $message): Result
    {
        /** @var Result<null> */
        return Result::databaseFailure($message)->withCategory(LogCategory::forClass(self::class));
    }
}
