<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;
use JsonException;

/**
 * v96 to v97: people whose names differ only by case become one person.
 *
 * The media-server sync matched a name exactly while its pass cache ignored case, so one
 * person could be stored under two spellings and a credit named whichever the pass met first.
 * The lookup now ignores ASCII case, as SQLite's NOCASE does, and this step merges the rows it
 * treats as one name. A group whose rows carry two different MusicBrainz artist ids is two
 * artists, such as BIGBANG and BigBang, and stays apart.
 *
 * The survivor is the row holding the group's MusicBrainz id, else the row with the most
 * credits, else the lowest id. Each other row's credits move to it, a credit the survivor
 * already holds for the same title or entry and role is dropped, and the row is deleted. The
 * `fts5_search_people` delete trigger removes each deleted row from the search index, and the
 * survivors keep their names, so the index needs nothing else. One transaction covers the
 * step. See docs/DATABASE.md "Schema and migrations".
 */
final class V97CaseVariantPeople implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** @var array<string, string> credit table to the column that holds its title or entry id */
    private const array CREDIT_TABLES = [
        'media_title_people' => 'media_title_id',
        'media_entry_people' => 'media_entry_id',
    ];

    public function targetVersion(): int
    {
        return 97;
    }

    public function describe(): string
    {
        return 'Merging people whose names differ only by case';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('people', 'musicbrainz_artist_id')) {
            return Result::success('people absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach (self::CREDIT_TABLES as $table => $column) {
            if (!$ddl->columnExists($table, $column)) {
                return Result::success($table . ' absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $merged = $this->mergeAll($db);
        if ($merged->isFailure()) {
            $db->exec('ROLLBACK');
            return $merged;
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $logger->info($merged->getMessage(), LogCategory::forClass(self::CATEGORY));

        return Result::success('Case-variant people merged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** @return Result<null> */
    private function mergeAll(SqliteConnection $db): Result
    {
        $groups = $this->readGroups($db);
        if ($groups->isFailure()) {
            return Result::databaseFailure($groups->getMessage())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $mergedGroups = 0;
        $keptApart = 0;
        $removedPeople = 0;
        $droppedCredits = 0;
        foreach ($groups->getValue() as $rows) {
            $survivor = self::survivor($rows);
            if ($survivor === null) {
                $keptApart++;
                continue;
            }
            foreach ($rows as $row) {
                if ($row['id'] === $survivor) {
                    continue;
                }
                $moved = $this->mergeInto($db, $row['id'], $survivor);
                if ($moved->isFailure()) {
                    return Result::databaseFailure($moved->getMessage())->withCategory(LogCategory::forClass(self::CATEGORY));
                }
                $droppedCredits += $moved->getValue();
                $removedPeople++;
            }
            $mergedGroups++;
        }

        return Result::success(sprintf(
            'Merged %s of people whose names differ only by case, removing %s and %s. %s with different MusicBrainz IDs stay apart.',
            CountFormatter::withNoun($mergedGroups, 'group', 'groups'),
            CountFormatter::withNoun($removedPeople, 'row', 'rows'),
            CountFormatter::withNoun($droppedCredits, 'duplicate credit', 'duplicate credits'),
            CountFormatter::withNoun($keptApart, 'group', 'groups'),
        ))->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * The rows of every case-variant group, keyed by the ASCII-lowercased name. PHP's
     * `strtolower()` folds ASCII only, as NOCASE does, so the grouping matches the index the
     * lookup seeks.
     *
     * @return Result<array<string, list<array{id: int, mb: string|null, credits: int}>>>
     */
    private function readGroups(SqliteConnection $db): Result
    {
        $rowsJson = $db->querySingle(
            "SELECT COALESCE(json_group_array(json_object(
                        'id', id, 'name', name, 'mb', musicbrainz_artist_id, 'credits', credits)), '[]')
               FROM (SELECT p.id, p.name, p.musicbrainz_artist_id,
                            (SELECT COUNT(*) FROM media_title_people t WHERE t.person_id = p.id)
                          + (SELECT COUNT(*) FROM media_entry_people e WHERE e.person_id = p.id) AS credits
                       FROM people p
                      WHERE p.name COLLATE NOCASE IN (
                            SELECT name FROM people GROUP BY name COLLATE NOCASE HAVING COUNT(*) > 1))",
        );
        if (!is_string($rowsJson)) {
            return Result::databaseFailure('Could not read the case-variant people: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        try {
            $rows = json_decode($rowsJson, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            return Result::invalidJsonFailure('Could not decode the case-variant people: ' . $exception->getMessage())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $groups = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $mb = trim(RowCast::string($row['mb'] ?? null));
            $groups[strtolower(RowCast::string($row['name'] ?? null))][] = [
                'id'      => RowCast::int($row['id'] ?? null),
                'mb'      => $mb === '' ? null : $mb,
                'credits' => RowCast::int($row['credits'] ?? null),
            ];
        }

        return Result::successWithArray($groups);
    }

    /**
     * The id every row of a group merges into, or null when the rows carry two different
     * MusicBrainz ids and so name two artists.
     *
     * @param list<array{id: int, mb: string|null, credits: int}> $rows
     */
    private static function survivor(array $rows): ?int
    {
        $mbIds = array_unique(array_filter(array_column($rows, 'mb'), static fn(?string $mb): bool => $mb !== null));
        if (count($mbIds) > 1) {
            return null;
        }

        $best = null;
        foreach ($rows as $row) {
            if ($best === null || self::outranks($row, $best)) {
                $best = $row;
            }
        }

        return $best === null ? null : $best['id'];
    }

    /**
     * Whether `$row` makes a better survivor than `$best`: a MusicBrainz id first, then more
     * credits, then the lower id.
     *
     * @param array{id: int, mb: string|null, credits: int} $row
     * @param array{id: int, mb: string|null, credits: int} $best
     */
    private static function outranks(array $row, array $best): bool
    {
        if (($row['mb'] !== null) !== ($best['mb'] !== null)) {
            return $row['mb'] !== null;
        }

        if ($row['credits'] !== $best['credits']) {
            return $row['credits'] > $best['credits'];
        }

        return $row['id'] < $best['id'];
    }

    /**
     * Moves one person's credits to the survivor and deletes the person. Returns the number
     * of credits dropped because the survivor already held them.
     *
     * @return Result<int>
     */
    private function mergeInto(SqliteConnection $db, int $loser, int $survivor): Result
    {
        $dropped = 0;
        foreach (self::CREDIT_TABLES as $table => $column) {
            $quotedTable = SqlIdentifier::quote($table);
            $quotedColumn = SqlIdentifier::quote($column);
            $delete = $this->run(
                $db,
                'DELETE FROM ' . $quotedTable . ' WHERE person_id = :loser AND EXISTS (
                    SELECT 1 FROM ' . $quotedTable . ' s
                     WHERE s.person_id = :survivor
                       AND s.' . $quotedColumn . ' = ' . $quotedTable . '.' . $quotedColumn . '
                       AND s.role_kind = ' . $quotedTable . '.role_kind)',
                [':loser' => $loser, ':survivor' => $survivor],
            );
            if ($delete->isFailure()) {
                return $delete;
            }
            $dropped += $delete->getValue();

            $move = $this->run(
                $db,
                'UPDATE ' . $quotedTable . ' SET person_id = :survivor WHERE person_id = :loser',
                [':loser' => $loser, ':survivor' => $survivor],
            );
            if ($move->isFailure()) {
                return $move;
            }
        }

        $remove = $this->run($db, 'DELETE FROM people WHERE id = :loser', [':loser' => $loser]);
        if ($remove->isFailure()) {
            return $remove;
        }

        return Result::successWithInt($dropped);
    }

    /**
     * Runs one statement bound to person ids and returns the rows it changed.
     *
     * @param array<string, int> $ids
     * @return Result<int>
     */
    private function run(SqliteConnection $db, string $sql, array $ids): Result
    {
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare a people merge statement: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach ($ids as $name => $id) {
            $statement->bindValue($name, $id, SQLITE3_INTEGER);
        }
        if ($statement->execute() === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not merge person ' . ($ids[':loser'] ?? 0) . ': ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $changed = $db->changes();
        $statement->close();

        return Result::successWithInt($changed);
    }
}
