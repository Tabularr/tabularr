<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Support;

use App\MetadataProvider\Support\MetadataProviderWinningRow;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every read in `src/` that picks a metadata provider's row by its lowest connection applies the one
 * rule of {@see MetadataProviderWinningRow}: the lowest connection that is on and not deleted.
 *
 * A read picks that way when its SQL orders the rows of a `metadataprovider_*` table by
 * `connection_id`, or takes the `MIN` of one, as a subquery that keeps the first row does and as a
 * list whose first row per title PHP keeps does. The scan reads each PHP statement's string
 * literals with the tokenizer, finds those picks at the depth of the `FROM` they belong to, and
 * holds the statement to one call of the rule per pick: {@see MetadataProviderWinningRow::connectionIsOn()},
 * or one of the class's subqueries where the statement only sorts the rows they picked. A read
 * that builds its pick wholly from those subqueries has no pick in its literals, so it passes. Migration steps are left out, because they describe the database of their
 * day and never run again.
 *
 * A read that lists every connection's row on purpose names its file and its reason below.
 */
final class ProviderRowPicksFollowOneRuleTest extends TestCase
{
    /**
     * Reads that order a provider's rows by connection because they list every connection's row,
     * on or off, and pick none. The number is how many such statements the file holds.
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const array LISTS_EVERY_CONNECTION = [
        'src/MetadataProvider/Repositories/MetadataProviderTitleRepository.php' => [2, "connectionIdsHolding() names every connection that holds a row, on or off, because a person's match decision applies to each of them, and episodeMedians() lists the episode runtimes of every connection, which recordFacts() keys to the row it picked by the rule."],
        'src/Library/Artwork/ArtworkSourceRepository.php' => [3, 'ProviderArtworkSources keeps only the rows of usable connections, which are on, and ranks them by the merge order.'],
        'src/MetadataProvider/Repositories/MetadataProviderMatchRepository.php' => [1, 'Metadata Matches lists the candidates of every connection, oldest attempt first, and picks none.'],
        'src/MetadataProvider/EpisodeOrders/EpisodeOrderRepository.php' => [1, "unscored() counts the orders of every connection again against that connection's own row, and picks none."],
    ];

    /** The methods of the rule a statement may build its pick from. */
    private const array RULE_METHODS = ['connectionIsOn', 'rowIdSql', 'episodesRowIdSql', 'episodesFirstRowIdSql', 'titleIdSubquery'];

    /**
     * Stands between two literals of a statement, so an `ORDER BY` list ends with its literal and
     * never runs on into the name of a bound value such as `:connection_id`.
     */
    private const string END_OF_LITERAL = "\x00";

    /** An `ORDER BY` list, up to the first parenthesis, quote, or end of its literal. */
    private const string ORDER_BY = '/\bORDER\s+BY\s+([^()\'"\x00]*)/i';

    /** A `connection_id` in an `ORDER BY` list, with the alias that qualifies it. */
    private const string CONNECTION_COLUMN = '/(?:\b(\w+)\.)?\bconnection_id\b/i';

    /** The `MIN` of a `connection_id`, with the alias that qualifies it. */
    private const string MIN_OF_CONNECTION = '/\bMIN\(\s*(?:(\w+)\.)?connection_id\s*\)/i';

    /** A table a select reads, with its alias where it has one. */
    private const string TABLE = '/\b(FROM|JOIN)\s+(?:"?\w+"?\.)?"?(\w+)"?(?:\s+(?:AS\s+)?(\w+))?/i';

    /** The words that follow a table where it has no alias. */
    private const array NOT_ALIASES = ['WHERE', 'JOIN', 'LEFT', 'INNER', 'CROSS', 'ON', 'ORDER', 'GROUP', 'LIMIT', 'USING', 'INDEXED', 'NOT', 'UNION', 'AND', 'NATURAL'];

    /** The fewest PHP files the scan must read, so a wrong root cannot pass by reading nothing. */
    private const int FEWEST_FILES = 1500;

    public function testEveryPickOfAProvidersRowByConnectionAppliesTheRule(): void
    {
        $root = dirname(__DIR__, 4);
        $files = 0;
        $unruled = [];
        $listed = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = 'src/' . ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/src'))), '/');
            if (str_starts_with($relative, 'src/Core/Database/Migration/') || $relative === 'src/MetadataProvider/Support/MetadataProviderWinningRow.php') {
                continue;
            }
            $files++;
            foreach (self::statements((string) file_get_contents($file->getPathname())) as $statement) {
                $picks = self::picks($statement['sql']);
                if ($picks === 0 || $statement['rule_calls'] >= $picks) {
                    continue;
                }
                $listed[$relative] = ($listed[$relative] ?? 0) + 1;
                $unruled[$relative][] = 'line ' . $statement['line'];
            }
        }

        self::assertGreaterThanOrEqual(self::FEWEST_FILES, $files, 'The scan read too few files to be reading src/.');
        $offenders = [];
        foreach ($unruled as $relative => $lines) {
            if (($listed[$relative] ?? 0) === (self::LISTS_EVERY_CONNECTION[$relative][0] ?? 0)) {
                continue;
            }
            $offenders[] = $relative . ' (' . implode(', ', $lines) . ')';
        }
        self::assertSame([], $offenders, "These reads pick a metadata provider's row by its lowest connection without "
            . 'MetadataProviderWinningRow::connectionIsOn(). Build the pick from MetadataProviderWinningRow, or name the rule in the statement, '
            . "or add the file to LISTS_EVERY_CONNECTION with a reason when it lists every connection's row and picks none.");
        foreach (self::LISTS_EVERY_CONNECTION as $relative => [$count]) {
            self::assertSame($count, $listed[$relative] ?? 0, $relative . ' no longer holds the listed reads it is excused for, so its entry goes.');
        }
    }

    /** The scan finds each form of the pick, and a statement that names the rule passes. */
    public function testTheScanFindsEachFormOfThePick(): void
    {
        $source = <<<'PHP'
            <?php
            $a = $r->fetchOne('SELECT p.id FROM media_titles mt LEFT JOIN metadataprovider_titles p ON p.id = (SELECT x.id FROM metadataprovider_titles x WHERE x.media_title_id = mt.id ORDER BY x.connection_id, x.id LIMIT 1)');
            $b = $r->fetchAll('SELECT o.id FROM metadataprovider_episode_orders o WHERE o.connection_id = (SELECT MIN(x.connection_id) FROM metadataprovider_episode_orders x WHERE x.media_title_id = o.media_title_id)');
            $c = $r->fetchAll('SELECT p.media_title_id FROM metadataprovider_titles p WHERE ' . $in . ' AND ' . MetadataProviderWinningRow::connectionIsOn('p.connection_id') . ' ORDER BY p.media_title_id, p.connection_id');
            $d = $r->fetchAll('SELECT s.id FROM mediaserver_titles s WHERE EXISTS (SELECT 1 FROM metadataprovider_titles m WHERE m.media_title_id = s.media_title_id) ORDER BY s.connection_id');
            $e = $r->fetchAll('SELECT p.id FROM metadataprovider_titles p WHERE p.id = ' . MetadataProviderWinningRow::rowIdSql('p.media_title_id', 'p.service') . ' ORDER BY p.media_title_id');
            PHP;
        $found = array_map(static fn(array $statement): array => [self::picks($statement['sql']), $statement['rule_calls']], self::statements($source));

        self::assertSame([[1, 0], [1, 0], [1, 1], [0, 0], [0, 1]], $found);
    }

    /**
     * The statements of a PHP source, each with the text of its string literals, the line it starts
     * on, and how many times it calls the rule.
     *
     * @return list<array{sql: string, line: int, rule_calls: int}>
     */
    private static function statements(string $source): array
    {
        $statements = [];
        $sql = '';
        $line = 0;
        $calls = 0;
        $tokens = token_get_all($source);
        foreach ($tokens as $index => $token) {
            if ($token === ';') {
                $statements[] = ['sql' => $sql, 'line' => $line, 'rule_calls' => $calls];
                $sql = '';
                $line = 0;
                $calls = 0;
                continue;
            }
            if (!is_array($token)) {
                continue;
            }
            $line = $line === 0 ? $token[2] : $line;
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $sql .= self::END_OF_LITERAL . substr($token[1], 1, -1);
            } elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
                $sql .= self::END_OF_LITERAL . $token[1];
            } elseif ($token[0] === T_STRING && in_array($token[1], self::RULE_METHODS, true) && self::calledOnTheRule($tokens, $index)) {
                $calls++;
            }
        }

        return $statements;
    }

    /**
     * Whether the name at `$index` follows `MetadataProviderWinningRow::`.
     *
     * @param list<mixed> $tokens
     */
    private static function calledOnTheRule(array $tokens, int $index): bool
    {
        $colon = $tokens[$index - 1] ?? null;
        $class = $tokens[$index - 2] ?? null;

        return is_array($colon) && $colon[0] === T_DOUBLE_COLON && is_array($class)
            && in_array($class[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED], true)
            && is_string($class[1]) && str_ends_with($class[1], 'MetadataProviderWinningRow');
    }

    /**
     * How many picks of a provider's row by connection the SQL holds: an `ORDER BY` that names a
     * `connection_id`, or a `MIN` of one, of a `metadataprovider_*` table that its own select reads.
     */
    private static function picks(string $sql): int
    {
        $depths = self::depths($sql);
        $picks = 0;
        preg_match_all(self::ORDER_BY, $sql, $orders, PREG_OFFSET_CAPTURE);
        foreach ($orders[1] as [$list, $offset]) {
            preg_match_all(self::CONNECTION_COLUMN, $list, $columns, PREG_SET_ORDER);
            $tables = $columns === [] ? [] : self::tablesOfSelect($sql, $depths, $offset);
            foreach ($columns as $column) {
                if (str_starts_with($tables[strtolower($column[1] ?? '')] ?? '', 'metadataprovider_')) {
                    $picks++;
                    break;
                }
            }
        }
        preg_match_all(self::MIN_OF_CONNECTION, $sql, $mins, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($mins as $min) {
            $tables = self::tablesOfSelect($sql, self::depths($sql), $min[0][1]);
            if (str_starts_with($tables[strtolower($min[1][0] ?? '')] ?? '', 'metadataprovider_')) {
                $picks++;
            }
        }

        return $picks;
    }

    /**
     * The nesting depth of each character of the SQL, counted by parentheses.
     *
     * @return list<int>
     */
    private static function depths(string $sql): array
    {
        $depths = [];
        $depth = 0;
        foreach (str_split($sql) as $char) {
            if ($char === ')') {
                $depth = max(0, $depth - 1);
            }
            $depths[] = $depth;
            if ($char === '(') {
                $depth++;
            }
        }

        return $depths;
    }

    /**
     * The tables the select that holds the clause at `$offset` reads, by alias and lowercase, with
     * the table of its `FROM` under the empty alias too, so a bare `connection_id` finds it. The
     * select reaches as far as its parentheses on each side, and a table counts when its `FROM` or
     * `JOIN` stands at the select's own depth rather than inside one of its subqueries.
     *
     * @param list<int> $depths
     * @return array<string, string>
     */
    private static function tablesOfSelect(string $sql, array $depths, int $offset): array
    {
        $depth = $depths[$offset] ?? 0;
        $start = $offset;
        while ($start > 0 && $depths[$start - 1] >= $depth) {
            $start--;
        }
        $end = $offset;
        while ($end < count($depths) - 1 && $depths[$end + 1] >= $depth) {
            $end++;
        }
        preg_match_all(self::TABLE, substr($sql, $start, $end - $start + 1), $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $tables = [];
        foreach ($found as $match) {
            if (($depths[$start + $match[0][1]] ?? -1) !== $depth) {
                continue;
            }
            $table = strtolower($match[2][0]);
            $alias = strtolower($match[3][0] ?? '');
            $tables[$alias === '' || in_array(strtoupper($alias), self::NOT_ALIASES, true) ? $table : $alias] = $table;
            if (strtoupper($match[1][0]) === 'FROM') {
                $tables[''] ??= $table;
            }
        }

        return $tables;
    }
}
