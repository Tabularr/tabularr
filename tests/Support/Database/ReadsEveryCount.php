<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\BuiltQuery;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Reads every count a rollup of `CalculatedFieldCatalog` fills in each of the three forms a page can
 * read it in, the stored one, the one written into the statement, and the one for a page's own files,
 * and holds each to {@see CountedByHand}.
 *
 * @phpstan-require-extends TestCase
 */
trait ReadsEveryCount
{
    private function assertEveryCountIsRight(SqliteConnection $db, string $when): void
    {
        $counted = new CountedByHand($db);
        $live = $counted->liveFiles();
        self::assertNotSame([], $live);
        $expected = [];
        foreach ($live as $id) {
            $expected[$id] = array_map(self::number(...), $counted->valuesOf($id));
        }
        $fields = array_keys($expected[$live[0]]);
        self::assertSame([], array_values(array_diff(self::rollupFields(), $fields)), 'CountedByHand counts every field a rollup fills.');

        foreach ($fields as $field) {
            $wanted = array_map(static fn(array $values): float|string|null => $values[$field], $expected);
            self::assertSame($wanted, $this->values($db, $field, false), "{$field}, written into the statement, {$when}");
            self::assertSame($wanted, $this->values($db, $field, true), "{$field}, stored, {$when}");
            $paged = [];
            foreach (array_chunk($live, 25) as $page) {
                $paged += $this->ofPage($db, $field, $page);
            }
            ksort($paged);
            self::assertSame($wanted, $paged, "{$field}, of a page, {$when}");
        }
    }

    /** @return list<string> */
    private static function rollupFields(): array
    {
        $fields = [];
        foreach (array_keys(CalculatedFieldCatalog::subgroups()) as $source) {
            foreach (array_keys(CalculatedFieldCatalog::fieldsForSource($source)) as $field) {
                if (CalculatedFieldCatalog::derivedTablesFor($source, $field) !== []) {
                    $fields[] = $source . '.' . $field;
                }
            }
        }

        return $fields;
    }

    /** @return array<int, float|string|null> The field's value of every file on the disk, by its ID. */
    private function values(SqliteConnection $db, string $field, bool $stored): array
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->perPage = null;
        if ($stored) {
            foreach (CalculatedFieldCatalog::derivedTablesFor(...explode('.', $field, 2)) as $rollup) {
                $statements = CalculatedFieldCatalog::materializationStatements($rollup);
                self::assertNotNull($statements);
                foreach (['drop', 'create', 'index'] as $step) {
                    self::assertTrue($db->exec($statements[$step]), $db->lastErrorMsg());
                }
            }
            $state->useMaterializedCalcRollups = true;
        }

        return $this->byFile($db, (new MediaTableQueryBuilder())->buildDataQuery($state, [$field]), $field);
    }

    /**
     * @param list<int> $page
     * @return array<int, float|string|null>
     */
    private function ofPage(SqliteConnection $db, string $field, array $page): array
    {
        return $this->byFile($db, (new MediaTableQueryBuilder())->buildTemplateFieldValuesQuery($page, [$field]), $field);
    }

    /** @return array<int, float|string|null> */
    private function byFile(SqliteConnection $db, BuiltQuery $query, string $field): array
    {
        $values = [];
        foreach ($this->rowsOf($db, $query) as $row) {
            $value = $row['col_' . str_replace('.', '_', $field)] ?? null;
            $values[RowCast::int($row['id'] ?? $row['media_file_id'] ?? null)] = self::number(is_int($value) || is_float($value) || is_string($value) ? $value : null);
        }
        ksort($values);

        return $values;
    }

    /** A number as one type and to the digits both sides work out, because an average adds its files in another order. */
    private static function number(int|float|string|null $value): float|string|null
    {
        return is_int($value) || is_float($value) ? round((float) $value, 6) : $value;
    }

    /** @return list<array<string, mixed>> */
    private function rowsOf(SqliteConnection $db, BuiltQuery $query): array
    {
        $result = (new SqliteStatementRunner($db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'made-up library', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $query->sql);

        return array_map(Cast::toStringKeyedArray(...), $result->getValue());
    }
}
