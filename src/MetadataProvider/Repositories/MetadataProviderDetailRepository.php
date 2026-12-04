<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\ProviderDetailSchema;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Details\LinkSite;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;

/**
 * Writes and deletes the rows of the Detailed tables {@see ProviderDetailSchema} declares, which
 * hang off the `metadataprovider_titles` row of one title and one connection.
 *
 * A fetch replaces the title's rows with the answer's, so an item the provider dropped goes with
 * the next fetch. A deleted provider row takes its Detailed rows by `ON DELETE CASCADE`, and
 * {@see forgetConnection()} deletes the Detailed rows of a connection that stops keeping Detailed,
 * a bounded number of titles at a time, so a task can delete a large library's rows without
 * holding the write lock for long.
 */
class MetadataProviderDetailRepository
{
    /** The provider row of one title and one connection, which every write names. */
    private const string PROVIDER_ROW = '(SELECT id FROM metadataprovider_titles WHERE media_title_id = :media_title_id AND connection_id = :connection_id)';

    private readonly SqliteStatementRunner $runner;

    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Makes one title's Detailed rows from one connection the answer's, in one savepoint. A title
     * the connection holds no row for writes nothing, and neither does one whose rows already hold
     * the answer, so a fetch that brings the same details again writes no row.
     *
     * @return Result<int> The rows written.
     */
    public function replace(int $mediaTitleId, int $connectionId, MetadataProviderTitleDetails $details): Result
    {
        $key = [
            ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
            ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
        ];

        /** @var Result<int> */
        return $this->transactions->runSavepoint(
            function () use ($key, $details): Result {
                $rows = self::rowsOf($details);
                $held = $this->holds($key, $rows);
                if ($held instanceof Result) {
                    return $held;
                }
                if ($held) {
                    return Result::successWithInt(0, 'The detailed rows hold the answer already.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
                }
                foreach (ProviderDetailSchema::TABLES as $table) {
                    $deleted = $this->runner->execute(
                        /* sql-identifier: the table names are ProviderDetailSchema's literals */
                        'DELETE FROM ' . $table . ' WHERE provider_title_id = ' . self::PROVIDER_ROW,
                        $key,
                        'detailed rows delete',
                        LogCategory::forClass(self::class),
                    );
                    if ($deleted->isFailure()) {
                        return $deleted;
                    }
                }

                $written = 0;
                foreach ($rows as [$table, $bindings]) {
                    $sql = 'INSERT INTO ' . $table . ' (provider_title_id, ' . implode(', ', array_map(static fn(string $name): string => substr($name, 1), array_keys($bindings))) . ')
                        SELECT id, ' . implode(', ', array_keys($bindings)) . ' FROM ' . self::PROVIDER_ROW . ' AS p';
                    /* sql-identifier: rowsOf() names each table and column with literals */
                    $inserted = $this->runner->execute($sql, [...$key, ...$bindings], 'detailed row insert', LogCategory::forClass(self::class));
                    if ($inserted->isFailure()) {
                        return $inserted;
                    }
                    $written += $inserted->getValue();
                }

                return Result::successWithInt($written, 'Detailed rows written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            },
            'detailed rows replace',
        );
    }

    /**
     * The Detailed rows one connection holds, by table, for the dialog that says how many rows
     * turning Detailed off deletes. The other names count the names whose country, type, or
     * language a Detailed fetch filled.
     *
     * @return Result<array<string, int>>
     */
    public function countForConnection(int $connectionId): Result
    {
        $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $counts = [];
        foreach (ProviderDetailSchema::TABLES as $table) {
            $count = $this->runner->fetchScalarInt(
                /* sql-identifier: the table names are ProviderDetailSchema's literals */
                'SELECT COUNT(*) FROM ' . $table . ' d JOIN metadataprovider_titles p ON p.id = d.provider_title_id WHERE p.connection_id = :connection_id',
                $bindings,
                'detailed rows count',
                LogCategory::forClass(self::class),
            );
            if ($count->isFailure()) {
                return $count;
            }
            $counts[$table] = $count->getValue();
        }
        $names = $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM media_title_names WHERE connection_id = :connection_id
                AND (country IS NOT NULL OR name_kind IS NOT NULL OR language IS NOT NULL)',
            $bindings,
            'detailed names count',
            LogCategory::forClass(self::class),
        );
        if ($names->isFailure()) {
            return $names;
        }
        $counts['media_title_names'] = $names->getValue();

        return Result::successWithArray($counts, 'Detailed rows counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the Detailed rows of up to `$titleLimit` of one connection's titles in each table,
     * and empties the country, the type, and the language of up to that many of its names. A
     * caller repeats it until it answers 0.
     *
     * @return Result<int> The rows deleted or emptied.
     */
    public function forgetConnection(int $connectionId, int $titleLimit): Result
    {
        $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':limit' => [$titleLimit, SQLITE3_INTEGER]];

        /** @var Result<int> */
        return $this->transactions->runSavepoint(
            function () use ($bindings): Result {
                $changed = 0;
                foreach (ProviderDetailSchema::TABLES as $table) {
                    $deleted = $this->runner->execute(
                        /* sql-identifier: the table names are ProviderDetailSchema's literals */
                        'DELETE FROM ' . $table . ' WHERE provider_title_id IN (
                            SELECT DISTINCT d.provider_title_id FROM ' . $table . ' d
                              JOIN metadataprovider_titles p ON p.id = d.provider_title_id
                             WHERE p.connection_id = :connection_id
                             LIMIT :limit)',
                        $bindings,
                        'detailed rows forget',
                        LogCategory::forClass(self::class),
                    );
                    if ($deleted->isFailure()) {
                        return $deleted;
                    }
                    $changed += $deleted->getValue();
                }
                $names = $this->runner->execute(
                    'UPDATE media_title_names SET country = NULL, name_kind = NULL, language = NULL
                      WHERE id IN (SELECT id FROM media_title_names
                                    WHERE connection_id = :connection_id
                                      AND (country IS NOT NULL OR name_kind IS NOT NULL OR language IS NOT NULL)
                                    LIMIT :limit)',
                    $bindings,
                    'detailed names forget',
                    LogCategory::forClass(self::class),
                );
                if ($names->isFailure()) {
                    return $names;
                }

                return Result::successWithInt($changed + $names->getValue(), 'Detailed rows forgotten.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            },
            'detailed rows forget',
        );
    }

    /**
     * Whether the provider row's Detailed rows are exactly `$rows`, table by table, compared as each
     * value is bound, so a write of them would change nothing.
     *
     * @param array<string, array{0: int, 1: int}> $key the title and connection of the provider row
     * @param list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}> $rows
     * @return Result<never>|bool a failure, or the answer
     */
    private function holds(array $key, array $rows): Result|bool
    {
        foreach (ProviderDetailSchema::TABLES as $table) {
            $wanted = array_values(array_map(static fn(array $row): array => $row[1], array_filter($rows, static fn(array $row): bool => $row[0] === $table)));
            // A table the answer leaves empty compares by its count, which needs no column.
            $names = $wanted === [] ? ['provider_title_id'] : array_map(static fn(string $name): string => substr($name, 1), array_keys($wanted[0]));
            $stored = $this->runner->fetchAll(
                /* sql-identifier: the table is a literal of ProviderDetailSchema and every column a binding name of rowsOf() */
                'SELECT ' . implode(', ', $names) . ' FROM ' . $table . ' WHERE provider_title_id = ' . self::PROVIDER_ROW,
                $key,
                'detailed rows compare',
                LogCategory::forClass(self::class),
            );
            if ($stored->isFailure()) {
                return $stored;
            }
            if (count($stored->getValue()) !== count($wanted)) {
                return false;
            }
            $types = BoundRowCompare::columnTypes($wanted);
            $held = self::sorted(array_map(
                static fn(array $row): array => array_map(static fn(string $name): mixed => BoundRowCompare::typed($row[$name] ?? null, $types[':' . $name] ?? SQLITE3_TEXT), $names),
                $stored->getValue(),
            ));
            $given = self::sorted(array_map(
                static fn(array $row): array => array_map(static fn(string $name): mixed => BoundRowCompare::typed($row[':' . $name][0], $types[':' . $name] ?? SQLITE3_TEXT), $names),
                $wanted,
            ));
            if ($held !== $given) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<list<mixed>> $rows
     * @return list<string>
     */
    private static function sorted(array $rows): array
    {
        $encoded = array_map(static fn(array $row): string => serialize($row), $rows);
        sort($encoded);

        return $encoded;
    }

    /**
     * The table and the bindings of each row the answer's details make, each binding named for its
     * column, beside the `:media_title_id` and `:connection_id` the provider row is found by.
     *
     * @return list<array{0: string, 1: array<string, array{0: mixed, 1: int}>}>
     */
    private static function rowsOf(MetadataProviderTitleDetails $details): array
    {
        $rows = [];
        foreach ($details->releases as $position => $release) {
            $rows[] = ['metadataprovider_releases', [
                ':position'      => [$position, SQLITE3_INTEGER],
                ':country'       => [$release->country, SQLITE3_TEXT],
                ':release_date'  => [$release->date, SQLITE3_TEXT],
                ':release_kind'  => $release->type === null ? [null, SQLITE3_NULL] : [$release->type->value, SQLITE3_INTEGER],
                ':note'          => self::text($release->note),
                ':certification' => self::text($release->certification),
            ]];
        }
        foreach ($details->trailers as $position => $trailer) {
            $rows[] = ['metadataprovider_trailers', [
                ':position' => [$position, SQLITE3_INTEGER],
                ':name'     => self::text($trailer->name),
                ':url'      => [$trailer->url, SQLITE3_TEXT],
                ':language' => self::text($trailer->language),
            ]];
        }
        foreach ($details->awards as $position => $award) {
            $rows[] = ['metadataprovider_awards', [
                ':position' => [$position, SQLITE3_INTEGER],
                ':name'     => [$award->name, SQLITE3_TEXT],
                ':category' => self::text($award->awardCategory),
                ':year'     => $award->year === null ? [null, SQLITE3_NULL] : [$award->year, SQLITE3_INTEGER],
                ':won'      => [$award->won ? 1 : 0, SQLITE3_INTEGER],
            ]];
        }
        foreach ($details->inspirations as $position => $work) {
            $rows[] = ['metadataprovider_inspirations', [':position' => [$position, SQLITE3_INTEGER], ':kind' => [$work->kind, SQLITE3_TEXT], ':url' => self::text($work->url)]];
        }
        if ($details->links !== []) {
            $bindings = [];
            foreach (LinkSite::cases() as $site) {
                $bindings[':' . $site->value] = self::text($details->links[$site->value] ?? '');
            }
            $rows[] = ['metadataprovider_links', $bindings];
        }

        return $rows;
    }

    /** @return array{0: string|null, 1: int} */
    private static function text(string $value): array
    {
        return $value === '' ? [null, SQLITE3_NULL] : [$value, SQLITE3_TEXT];
    }

    /**
     * The Detailed rows of one title and one connection, by table, each in the answer's order,
     * which the tests and the measurements read back.
     *
     * @return Result<array<string, list<array<string, mixed>>>>
     */
    public function rowsFor(int $mediaTitleId, int $connectionId): Result
    {
        $key = [
            ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
            ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
        ];
        $out = [];
        foreach (ProviderDetailSchema::TABLES as $table) {
            $rows = $this->runner->fetchAll(
                /* sql-identifier: the table names are ProviderDetailSchema's literals */
                'SELECT * FROM ' . $table . ' WHERE provider_title_id = ' . self::PROVIDER_ROW . ' ORDER BY provider_title_id' . ($table === 'metadataprovider_links' ? '' : ', position'),
                $key,
                'detailed rows read',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            $out[$table] = array_map(static function (array $row): array {
                unset($row['provider_title_id']);

                return array_map(static fn(mixed $value): mixed => is_int($value) ? RowCast::int($value) : $value, $row);
            }, $rows->getValue());
        }

        return Result::successWithArray($out, 'Detailed rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
