<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

/**
 * Runs `EXPLAIN QUERY PLAN` on a statement and logs a notice when the chosen plan has a shape
 * that is almost always a defect on a hot table.
 *
 * A planner that refused an index is then named in the log on the first execution of the
 * statement rather than surfacing as a quadratic slowdown under production data. The
 * refusal is visible in EQP at prepare time at any data size, and an empty in-memory
 * database shows the same bad plan, so what was missing was something to ask. This asks,
 * once per unique statement.
 *
 * The `job_files` regression is the worked example. The only covering index for
 * `(job_id, media_file_id)` is partial, under `WHERE media_file_id > 0`, and SQLite cannot
 * prove a bound parameter satisfies the index's WHERE, so it refused the index and scanned
 * every row of the job per call, at 1.2 billion row visits on a 34k-file run.
 *
 * There are three rules, over {@see SettingsRegistry::QUERY_PLAN_SCAN_WATCHLIST} and
 * {@see SettingsRegistry::QUERY_PLAN_KEY_SETS}:
 *
 *  1. a SCAN of a watchlist table;
 *  2. seek-incompleteness, where the statement constrains every column of a hot key set with
 *     `=` and the chosen seek references only a prefix. It is the `job_files` catcher, which
 *     planned as `SEARCH job_files USING INDEX ... (job_id=?)`, a seek-then-scan with no
 *     `SCAN` keyword that rule 1 alone misses. A statement that constrains two key sets and
 *     seeks the whole of one of them seeks no prefix, so it is clean;
 *  3. a run-time AUTOMATIC index on a watchlist table.
 *
 * A deliberate exception embeds the literal marker `/* plan-audit-allow *\/` in the
 * statement. It travels in the SQL, shows up in diffs, and cannot drift the way a separate
 * allowlist can.
 *
 * The class is observability alone. {@see audit()} never throws, never changes behavior and
 * returns nothing. An `->fetchArray()` on the EQP result is unavoidable, because the auditor
 * runs inside a prepare on the same connection and routing through
 * {@see SqliteStatementRunner} would re-enter, so this class is allowlisted in
 * {@see \Tests\PHPStan\Rules\NoRawFetchArrayInRepositoryRule}.
 */
final class QueryPlanAuditor
{
    /**
     * The verbs EXPLAIN QUERY PLAN accepts. Anything else, such as a PRAGMA, a CREATE, a
     * BEGIN or transaction control, is skipped without touching the connection.
     *
     * `WITH` is here because a CTE statement is as explainable as the SELECT, UPDATE or
     * DELETE it wraps, and leaving it out lets the leading keyword rather than the plan
     * decide whether a statement is audited. Two statements sat in that gap:
     * {@see \App\Library\Statistics\LibraryStatisticsCalculator}'s title aggregate, and
     * {@see \App\Library\Files\MediaFileRemovalRepository::dedupeDuplicateLivePathsInScope()}
     * once it was rewritten to drive from its scope. Neither raises a violation, and both
     * are now checked rather than skipped.
     */
    private const array EXPLAINABLE_VERBS = ['SELECT', 'UPDATE', 'DELETE', 'INSERT', 'WITH'];

    /**
     * The words the alias parser never treats as a table alias. They are the tokens that can
     * legally follow a table name in a FROM, JOIN, UPDATE or INTO clause.
     *
     * @var array<string, true>
     */
    private const array NON_ALIAS_WORDS = [
        'set' => true, 'where' => true, 'on' => true, 'using' => true, 'values' => true,
        'group' => true, 'order' => true, 'limit' => true, 'having' => true, 'as' => true,
        'left' => true, 'right' => true, 'inner' => true, 'outer' => true, 'cross' => true,
        'natural' => true, 'join' => true, 'union' => true, 'returning' => true,
        'and' => true, 'or' => true, 'select' => true, 'from' => true, 'into' => true,
        'update' => true, 'delete' => true, 'insert' => true, 'default' => true,
    ];

    /**
     * The optional collecting sink for the integration-suite gate.
     *
     * When it is not null, every violation is appended here as well as logged, and the gate
     * fails the build when the array is not empty at the end of the run. It is the static
     * accumulator pattern {@see \App\Core\Utils\PerfTrace} uses.
     *
     * @var list<QueryPlanViolation>|null
     */
    private static ?array $collected = null;

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /** Begins collecting violations across all connections, for the integration-suite gate. */
    public static function startCollecting(): void
    {
        self::$collected = [];
    }

    /**
     * Stops collecting and returns everything gathered since {@see startCollecting()}.
     *
     * @return list<QueryPlanViolation>
     */
    public static function stopCollecting(): array
    {
        $collected = self::$collected ?? [];
        self::$collected = null;

        return $collected;
    }

    /**
     * Audits one statement.
     *
     * $db is the live connection the statement will run on, so the plan reflects the real
     * attached schemas and statistics. It never throws.
     */
    public function audit(SqliteConnection $db, string $sql): void
    {
        try {
            $this->auditInner($db, $sql);
        } catch (\Throwable $e) {
            // The auditor observes only, so an audit failure never changes program
            // behavior.
            $this->logger->debug('audit skipped: ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
    }

    private function auditInner(SqliteConnection $db, string $sql): void
    {
        if (str_contains($sql, '/* plan-audit-allow */')) {
            return;
        }
        if (!in_array($this->leadingVerb($sql), self::EXPLAINABLE_VERBS, true)) {
            return;
        }
        if (!$this->mentionsAnyTableOfInterest($sql)) {
            return; // Nothing hot in this statement, so the EQP round-trip is skipped.
        }

        $details = $this->explain($db, $sql);
        if ($details === []) {
            return;
        }

        $aliasMap = $this->aliasMap($sql);
        $where = $this->whereClause($sql);

        foreach ($this->evaluate($sql, $details, $aliasMap, $where) as $violation) {
            $this->emit($violation);
        }
    }

    /**
     * @param list<string> $details
     * @param array<string, string> $aliasMap Maps an alias to a table, both lowercased.
     * @return list<QueryPlanViolation>
     */
    private function evaluate(string $sql, array $details, array $aliasMap, string $where): array
    {
        $violations = [];

        // Rule 1: a SCAN of a watchlist table.
        foreach ($details as $detail) {
            $scanned = $this->scannedTable($detail, $aliasMap);
            if ($scanned !== null && in_array($scanned, SettingsRegistry::QUERY_PLAN_SCAN_WATCHLIST, true)) {
                $violations[] = new QueryPlanViolation(
                    QueryPlanViolation::RULE_SCAN,
                    $scanned,
                    $sql,
                    $detail,
                    "full SCAN of hot table '$scanned' — add/repair an index it can seek, or "
                    . 'mark the statement with /* plan-audit-allow */ if the whole-table read is intended.',
                );
            }
        }

        // Rule 3: a run-time AUTOMATIC index on a watchlist table.
        foreach ($details as $detail) {
            if (!str_contains($detail, 'AUTOMATIC')) {
                continue;
            }
            foreach (SettingsRegistry::QUERY_PLAN_SCAN_WATCHLIST as $table) {
                if ($this->detailReferencesTable($detail, $table, $aliasMap)) {
                    $violations[] = new QueryPlanViolation(
                        QueryPlanViolation::RULE_AUTOMATIC_INDEX,
                        $table,
                        $sql,
                        $detail,
                        "run-time AUTOMATIC index on hot table '$table'. Add a persistent index "
                        . 'covering the join/lookup columns.',
                    );
                    break;
                }
            }
        }

        // Rule 2: a seek that leaves a hot key column unconstrained.
        foreach (SettingsRegistry::QUERY_PLAN_KEY_SETS as $table => $keySets) {
            $tableDetails = [];
            foreach ($details as $detail) {
                if ($this->detailReferencesTable($detail, $table, $aliasMap)) {
                    $tableDetails[] = $detail;
                }
            }
            if ($tableDetails === []) {
                continue; // this table is not in the plan for this statement.
            }

            $constrained = array_values(array_filter(
                $keySets,
                fn(array $columns): bool => $this->allColumnsEqualityConstrained($where, $columns, $table, $aliasMap),
            ));
            // A seek of the whole of any key set the statement constrains reads only the rows
            // that key names, so the statement is not a seek of a prefix, whichever set it chose.
            // A partial index can make that the only set it may seek, as the path index of
            // `job_files` is for a row with `media_file_id = 0`.
            $seeksAWholeKey = false;
            foreach ($constrained as $columns) {
                foreach ($tableDetails as $detail) {
                    $seek = $this->seekConstraints($detail);
                    if ($seek !== null && $this->allColumnsPresent($seek, $columns)) {
                        $seeksAWholeKey = true;
                        break 2;
                    }
                }
            }

            foreach ($constrained as $columns) {
                if (!$seeksAWholeKey) {
                    $columnList = implode(', ', $columns);
                    $violations[] = new QueryPlanViolation(
                        QueryPlanViolation::RULE_SEEK_INCOMPLETE,
                        $table,
                        $sql,
                        $tableDetails[0],
                        "statement constrains ($columnList) on '$table' with =, but the chosen plan "
                        . 'seeks only a prefix. The planner refused the covering index and scans the '
                        . 'rest of the group per call. Add a literal predicate that satisfies a partial '
                        . "index's WHERE (e.g. `AND media_file_id > 0`), fix the index, or mark the "
                        . 'statement with /* plan-audit-allow */.',
                    );
                }
            }
        }

        return $violations;
    }

    private function emit(QueryPlanViolation $violation): void
    {
        $line = sprintf(
            '%s: %s | plan: %s | sql: %s',
            $violation->rule,
            $violation->message,
            $violation->detail,
            $this->snippet($violation->sql),
        );

        // The blocking rules, seek-incomplete and automatic-index, log at notice. A plan
        // regression is the developer's to fix, the integration suite fails on it, and a user
        // reading the Events page can do nothing about it. A bare SCAN is a lower-confidence
        // advisory, because an aggregate or an integrity sweep legitimately scans, so it goes
        // to debug for someone hunting a regression.
        if ($violation->isBlocking()) {
            $this->logger->notice($line, LogCategory::forClass(self::class));
        } else {
            $this->logger->debug($line, LogCategory::forClass(self::class));
        }

        if (self::$collected !== null) {
            self::$collected[] = $violation;
        }
    }

    /**
     * Runs EXPLAIN QUERY PLAN and returns the `detail` column of each row.
     *
     * A prepare failure is expected, for instance when the statement references a schema not
     * yet attached on this connection, so it is logged at debug and the audit is skipped. A
     * genuinely broken statement fails on its own.
     *
     * @return list<string>
     */
    private function explain(SqliteConnection $db, string $sql): array
    {
        /* sql-identifier: the statement being explained is the one the runner is about to run, checked at its own call site */
        $stmt = $db->prepare('EXPLAIN QUERY PLAN ' . $sql);
        if ($stmt === false) {
            $this->logger->debug('EXPLAIN prepare failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return [];
        }

        $result = $stmt->execute();
        if ($result === false) {
            $this->logger->debug('EXPLAIN execute failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return [];
        }

        $details = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $detail = $row['detail'] ?? null;
            if (is_string($detail)) {
                $details[] = $detail;
            }
        }
        $result->finalize();

        return $details;
    }

    /** The leading SQL verb, uppercased, skipping a leading block comment. */
    private function leadingVerb(string $sql): string
    {
        if (preg_match('/^\s*(?:\/\*.*?\*\/\s*)?(\w+)/s', $sql, $m) === 1) {
            return strtoupper($m[1]);
        }

        return '';
    }

    /**
     * Whether the statement mentions any watchlist or key-set table.
     *
     * It is a textual pre-filter that avoids an EQP round-trip for most queries.
     */
    private function mentionsAnyTableOfInterest(string $sql): bool
    {
        $tables = array_unique(array_merge(
            SettingsRegistry::QUERY_PLAN_SCAN_WATCHLIST,
            array_keys(SettingsRegistry::QUERY_PLAN_KEY_SETS),
        ));
        foreach ($tables as $table) {
            if (preg_match('/\b' . preg_quote($table, '/') . '\b/i', $sql) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Maps an alias to a table, both lowercased, parsed from the FROM, JOIN, UPDATE and INTO
     * clauses. The schema qualifier and quotes are stripped, and a following keyword such as
     * SET or WHERE is never mistaken for an alias.
     *
     * The alias is matched in a lookahead, so the match consumes nothing past the table name.
     * A match that consumes the alias slot lets an unaliased table swallow the keyword after
     * it: `FROM ids JOIN media_files mf` then matches once, as table `ids` with alias `JOIN`,
     * and the parser never sees `media_files`. `SCAN mf` resolves to the bare string `mf`,
     * matches no watchlist entry, and the statement passes. The shape needs a table with no
     * alias, which is where a CTE appears.
     *
     * @return array<string, string>
     */
    private function aliasMap(string $sql): array
    {
        $map = [];
        $re = '/(?:FROM|JOIN|UPDATE|INTO)\s+(?:"?\w+"?\.)?"?(\w+)"?(?=(?:\s+(?:AS\s+)?"?(\w+)"?)?)/i';
        if (preg_match_all($re, $sql, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                $table = strtolower($m[1]);
                $alias = isset($m[2]) ? strtolower($m[2]) : '';
                if ($alias !== '' && !isset(self::NON_ALIAS_WORDS[$alias])) {
                    $map[$alias] = $table;
                }
            }
        }

        return $map;
    }

    /** The text after the first WHERE, which excludes the UPDATE SET clause. */
    private function whereClause(string $sql): string
    {
        if (preg_match('/\bWHERE\b(.*)$/is', $sql, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    /**
     * The bare table name a SCAN detail line targets, resolving an alias to its table, or
     * null when the line is not a table SCAN.
     *
     * @param array<string, string> $aliasMap
     */
    private function scannedTable(string $detail, array $aliasMap): ?string
    {
        if (preg_match('/\bSCAN\b\s+(?:TABLE\s+)?(?:\w+\.)?"?(\w+)"?/i', $detail, $m) !== 1) {
            return null;
        }
        $token = strtolower($m[1]);

        return $aliasMap[$token] ?? $token;
    }

    /**
     * Whether $detail references $table, by its bare name or through one of its aliases.
     *
     * @param array<string, string> $aliasMap
     */
    private function detailReferencesTable(string $detail, string $table, array $aliasMap): bool
    {
        $names = [$table];
        foreach ($aliasMap as $alias => $aliasTable) {
            if ($aliasTable === $table) {
                $names[] = $alias;
            }
        }
        foreach ($names as $name) {
            if (preg_match('/\b' . preg_quote($name, '/') . '\b/i', $detail) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The constraint list inside a SEARCH detail's parentheses, such as
     * `job_id=? AND media_file_id=?`, or null when the line is not a SEARCH with
     * constraints. A SCAN line yields null and so fails rule 2.
     */
    private function seekConstraints(string $detail): ?string
    {
        if (preg_match('/\bSEARCH\b.*\(([^()]*)\)/i', $detail, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * True when the WHERE portion constrains every key column of this table with `=`. An
     * unqualified column counts, and a column qualified by another table or alias does not.
     * @param list<string> $columns
     * @param array<string, string> $aliasMap
     */
    private function allColumnsEqualityConstrained(string $where, array $columns, string $table, array $aliasMap): bool
    {
        foreach ($columns as $column) {
            preg_match_all('/(?<![\w.])(?:(?:"?(\w+)"?)\s*\.\s*)?"?' . preg_quote($column, '/') . '"?\s*=/i', $where, $matches, PREG_SET_ORDER);
            $owned = false;
            foreach ($matches as $match) {
                $owner = strtolower($match[1] ?? '');
                if ($owner === '' || ($aliasMap[$owner] ?? $owner) === $table) {
                    $owned = true;
                    break;
                }
            }
            if (!$owned) {
                return false;
            }
        }

        return true;
    }

    /**
     * True when every column appears in a seek constraint list, matched on word boundaries.
     *
     * @param list<string> $columns
     */
    private function allColumnsPresent(string $constraints, array $columns): bool
    {
        foreach ($columns as $column) {
            if (preg_match('/\b' . preg_quote($column, '/') . '\b/i', $constraints) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** A one-line length-capped rendering of a statement, for the log. */
    private function snippet(string $sql): string
    {
        $flat = trim((string) preg_replace('/\s+/', ' ', $sql));

        return strlen($flat) > 200 ? substr($flat, 0, 200) . '…' : $flat;
    }
}
