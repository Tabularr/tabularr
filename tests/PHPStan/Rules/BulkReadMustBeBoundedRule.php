<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use App\Config\SettingsRegistry;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags a `fetchAll()` / `fetchColumnList()` over a library-sized table whose WHERE
 * clause can match an unbounded number of rows.
 *
 * Two reads of this shape ran the web tier past its 256 MB limit. The folder-growth read
 * used 264 MB on a large folder
 * (`SELECT file_size, created_at, deleted_at FROM media_files WHERE (<path range>)`).
 * The move and copy dialog's folder expansion used 402 MB on a large music folder
 * (`SELECT * FROM media_files … WHERE deleted_at IS NULL AND (<path range>)`).
 *
 * {@see \App\Core\Database\QueryPlanAuditor} watches plan shape. This watches result
 * size. The folder expansion planned as a MULTI-INDEX OR seek and still returned
 * a whole music library's rows. A perfect index does not make a result set small.
 *
 * Binding parameters does not bound the result. Every
 * {@see \App\Core\Database\PathScopeCondition} scope binds, and a path prefix range is
 * how one folder means a third of the library. The bound column name is not a safety
 * signal either. {@see SettingsRegistry::ROW_IDENTIFYING_COLUMNS}: `library_id` has 13
 * distinct values with a biggest group of 63,400, and `connection_id` has 4 values
 * covering 105,000 rows. A `/_id$/` pattern would accept both.
 *
 * A read is accepted when the statement carries any one of: a top-level `LIMIT` (a
 * `LIMIT` inside a subquery bounds only that subquery); an `=` or `IN` test on a
 * row-identifying column at any parenthesis depth (`WHERE media_file_id = :id` over
 * `mediainfo_audio_tracks` is at most 23 rows); a projection that is nothing but aggregates,
 * with no top-level `GROUP BY` (one row by construction).
 *
 * `GROUP BY` on its own is not accepted. It reduces rows to groups, but a group per
 * row is still a row per row: `GROUP BY file_path` over `media_files` yields 138,000
 * groups. If a grouping is small, mark it with the bound and the number.
 *
 * Embed `/* bulk-read-allow *\/` in a verified-safe statement, next to a comment
 * saying what bounds it. Same idiom as {@see \App\Core\Database\QueryPlanAuditor}, and
 * a separate marker, because a statement can be plan-allowed and still be a memory
 * bug.
 *
 * `fetchUntil()` is the streaming alternative and is never flagged. A callback that
 * appends every row to an unbounded array is the same bug
 * (`MediaInfoRepository::getLiveMediaFiles()`). This rule does not inspect callback
 * control flow, because a guess would fire on compact accumulators that are why
 * streaming exists.
 *
 * Only SQL PHPStan resolves to a constant string is examined. SQL assembled from
 * runtime values is left alone. A concatenated scope fragment hides the WHERE. Both
 * shipped bugs were still visible: the table name and the absence of a `LIMIT` live
 * in the constant part.
 *
 * @implements Rule<MethodCall>
 */
final class BulkReadMustBeBoundedRule implements Rule
{
    /** Travels in the SQL, like QueryPlanAuditor's marker. */
    public const string ALLOW_MARKER = '/* bulk-read-allow */';

    /**
     * The words that can follow a runtime hole the constant fragments leave after an `=`, so an
     * `=` followed by one of them was followed by a value the code bound, such as
     * `'WHERE id = ' . $id . ' AND ...'`.
     */
    private const array HOLE_FOLLOWERS = [
        ')', ',', 'and', 'or', 'order', 'group', 'limit', 'having', 'union', 'where', 'join',
        'left', 'inner', 'cross', 'on', 'then', 'else', 'when', 'end', 'collate',
    ];

    private const array AGGREGATE_FUNCTIONS = [
        'count', 'sum', 'min', 'max', 'avg', 'total', 'group_concat',
    ];

    /**
     * @param string $runnerClass Fully-qualified name of the statement runner whose
     *                            bulk-read helpers materialize every row.
     * @param string[] $methods Helpers that return the whole result set at once.
     */
    public function __construct(
        private readonly string $runnerClass = 'App\\Core\\Database\\SqliteStatementRunner',
        private readonly array  $methods = ['fetchAll', 'fetchColumnList'],
    ) {}

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof MethodCall);

        if (!$node->name instanceof Identifier) {
            return [];
        }

        $methodName = $this->matchMethod($node->name->toString());
        if ($methodName === null) {
            return [];
        }

        if (!(new ObjectType($this->runnerClass))->isSuperTypeOf($scope->getType($node->var))->yes()) {
            return [];
        }

        $sqlArg = $this->findSqlArg($node);
        if ($sqlArg === null) {
            return [];
        }

        // A statement with runtime holes may hide its bound in one, so only a whole constant
        // statement is held to a pin on a value, see constrainsRowIdentifyingColumn(). A shipped
        // migration step never changes, so it cannot take a marker, and it runs once, so it keeps
        // the reading it shipped under.
        $whole = $scope->getType($sqlArg)->getConstantStrings() !== []
            && !\str_starts_with($scope->getNamespace() ?? '', 'App\\Core\\Database\\Migration\\');
        foreach ($this->readableSqlTexts($sqlArg, $scope) as $sql) {
            // The marker may carry its reason, `/* bulk-read-allow: one row per library */`.
            if (\str_contains($sql, self::ALLOW_MARKER) || \str_contains($sql, '/* bulk-read-allow:')) {
                continue;
            }

            $table = $this->largestLibraryScaledTable($sql);
            if ($table === null || $this->isBounded($sql, $whole)) {
                continue;
            }

            return [$this->error($methodName, $table, $node->getStartLine())];
        }

        return [];
    }

    /**
     * Every SQL text the rule can read out of $sqlArg.
     *
     * A fully constant string is returned as itself. A concatenation with runtime
     * holes is returned as its constant fragments, joined by a space so two fragments
     * can never fuse into a word that appears in neither.
     *
     * Both shipped OOMs were written as
     * `'SELECT … FROM media_files WHERE deleted_at IS NULL AND (' . $scope->sql . ')'`,
     * which PHPStan resolves to no constant string. A rule that examined only constant
     * SQL would miss both.
     *
     * The table name, the `LIMIT`, and the `= :id` that would bound the read are
     * written literally. What goes in a hole is a generated predicate: a scope, or a
     * placeholder run for an `IN (…)`, with the `IN` keyword itself in the constant
     * part. A bound hiding entirely inside a hole is possible but not a shape that
     * occurs here. An unbounded scope hiding inside a hole is the norm.
     *
     * @return list<string>
     */
    private function readableSqlTexts(Node\Expr $sqlArg, Scope $scope): array
    {
        $texts = [];
        foreach ($scope->getType($sqlArg)->getConstantStrings() as $constantString) {
            $texts[] = $constantString->getValue();
        }
        if ($texts !== []) {
            return $texts;
        }

        $fragments = $this->constantFragments($sqlArg, $scope);

        return $fragments === [] ? [] : [\implode(' ', $fragments)];
    }

    /**
     * The literal pieces of a concatenation, in order, skipping the runtime holes.
     *
     * Only `.` concatenation is walked. An interpolated double-quoted string ("… $x …")
     * parses as an `Encapsed` node whose literal parts are just as readable, so it is
     * walked too. The codebase writes both spellings.
     *
     * @return list<string>
     */
    private function constantFragments(Node\Expr $expr, Scope $scope): array
    {
        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            return \array_merge(
                $this->constantFragments($expr->left, $scope),
                $this->constantFragments($expr->right, $scope),
            );
        }

        if ($expr instanceof Node\Scalar\Encapsed) {
            $fragments = [];
            foreach ($expr->parts as $part) {
                if ($part instanceof Node\Scalar\EncapsedStringPart) {
                    $fragments[] = $part->value;
                }
            }

            return $fragments;
        }

        $fragments = [];
        foreach ($scope->getType($expr)->getConstantStrings() as $constantString) {
            $fragments[] = $constantString->getValue();
        }

        return $fragments;
    }

    private function error(string $methodName, string $table, int $line): IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            '%s() materializes every row of a query over %s (~%s rows on a real library), and '
            . 'nothing in the statement bounds how many come back — no top-level LIMIT, no `=` '
            . 'or IN on a row-identifying column, and the projection is not a bare aggregate. '
            . 'This is the shape that exhausted the 256 MB web-tier limit twice (the folder-growth '
            . 'read at 264 MB, the folder expansion at 402 MB); note that binding the parameters '
            . 'does not help, since a bound path range is how one folder becomes a third of the '
            . 'library. Stream it with fetchUntil() and keep only what you need, add a LIMIT, or — '
            . 'if the read really is bounded — mark the statement with %s and say what bounds it.',
            $methodName,
            $table,
            \number_format(SettingsRegistry::LIBRARY_SCALED_TABLES[$table] ?? 0),
            self::ALLOW_MARKER,
        ))
            ->identifier('sqlite.unboundedBulkRead')
            ->line($line)
            ->build();
    }

    /**
     * The biggest library-scaled table the statement mentions, or null when it touches
     * none. The biggest one is named in the message because it is the one that decides
     * the worst case.
     */
    private function largestLibraryScaledTable(string $sql): ?string
    {
        $found = null;
        $rows = 0;
        foreach (SettingsRegistry::LIBRARY_SCALED_TABLES as $table => $tableRows) {
            if ($tableRows <= $rows) {
                continue;
            }
            if (\preg_match('/\b' . \preg_quote($table, '/') . '\b/i', $sql) === 1) {
                $found = $table;
                $rows = $tableRows;
            }
        }

        return $found;
    }

    /** Whether the statement carries any of the three accepted bounds. */
    private function isBounded(string $sql, bool $whole): bool
    {
        $tokens = $this->tokenize($sql);

        return $this->hasTopLevelWord($tokens, 'limit')
            || $this->constrainsRowIdentifyingColumn($tokens, $whole)
            || $this->isAggregateOnlyProjection($tokens);
    }

    /**
     * True when some row-identifying column is pinned with `=` or `IN`, and NO
     * row-identifying column is left open by a range test.
     *
     * Depth is not consulted for the equality: a scope inside parentheses (`WHERE
     * deleted_at IS NULL AND (id = :a OR id = :b)`) bounds the read exactly as well as
     * one at the top level. A qualified name (`mf.media_file_id`) matches on its last
     * segment, since the tokenizer drops the dot.
     *
     * A range voids the equality. A {@see \App\Core\Database\PathScopeCondition}
     * directory scope reads `((file_path >= :lo AND file_path < :hi) OR file_path = :eq)`.
     * It carries an equality on a row-identifying column, next to the prefix range that
     * returns a third of the library. The two are OR-branches, so the union is as big
     * as the biggest branch and the equality bounds nothing. Rather than model OR
     * semantics, the rule takes the conservative reading: if any row-identifying column
     * is compared with `<`, `>`, `<=`, `>=` or `BETWEEN`, the statement can sweep an
     * interval and the equality evidence does not count.
     *
     * A keyset page (`WHERE id > :cursor ORDER BY id LIMIT 50`) is unaffected. Its
     * `LIMIT` is checked first.
     *
     * Known blind spot: an equality OR'd with an unbounded sibling that is not a range
     * (`WHERE id IN (…) OR deleted_at IS NULL`) still reads as bounded. Deciding that
     * properly means modeling OR across the whole predicate tree. The laundering shape
     * this codebase produces is the scope predicate above, which the range check
     * already covers.
     *
     * In a whole constant statement (`$whole`) a pin compares the column with a value, a
     * placeholder, a number, a text, a function call or a scalar subquery, or with a list
     * of them, see {@see isBoundValue()} and {@see isBoundList()}. A join's `ON d.id =
     * m.dir_id` compares it with every row of another table, and `IN (SELECT id FROM
     * temp.changed)` with as many rows as that table holds, so neither bounds the read:
     * the kept Folder view's catch-up read 316,000 rows through both and ran a web worker
     * out of its 256 MB. A statement with runtime holes takes any `=` or `IN` as a pin,
     * because the value it compares with is often the hole itself, such as
     * `'WHERE ' . $in->sql`.
     *
     * @param list<array{word: string, depth: int}> $tokens
     */
    private function constrainsRowIdentifyingColumn(array $tokens, bool $whole): bool
    {
        $identifying = \array_map('strtolower', SettingsRegistry::ROW_IDENTIFYING_COLUMNS);
        $pinned = false;

        foreach ($tokens as $index => $token) {
            if (!\in_array($token['word'], $identifying, true)) {
                continue;
            }
            $next = $tokens[$index + 1]['word'] ?? '';
            if ($next === '=' && (!$whole || $this->isBoundValue($tokens, $index + 2))) {
                $pinned = true;
                continue;
            }
            if ($next === 'in' && (!$whole || $this->isBoundList($tokens, $index + 2))) {
                $pinned = true;
                continue;
            }
            if ($next === '<' || $next === '>' || $next === '<=' || $next === '>=' || $next === 'between') {
                return false;
            }
            // `:id = mf.id` pins the column as well as `mf.id = :id` does.
            $before = $tokens[$index - 1]['word'] ?? '';
            if ($before === '=' && self::isValueToken($tokens[$index - 2]['word'] ?? '')) {
                $pinned = true;
            }
        }

        return $pinned;
    }

    /**
     * Whether the token at `$at`, after an `=`, is one value: a placeholder, a number, a quoted
     * text, a scalar subquery or a function call, or a runtime hole the constant fragments leave,
     * which is a placeholder this codebase writes. A column name, as in a join's
     * `ON mi.id = mf.media_item_id`, pins nothing, because it is every row of the other table.
     *
     * @param list<array{word: string, depth: int}> $tokens
     */
    private function isBoundValue(array $tokens, int $at): bool
    {
        $word = $tokens[$at]['word'] ?? '';
        if ($word === '' || self::isValueToken($word) || $word === '(' || \in_array($word, self::HOLE_FOLLOWERS, true)) {
            return true;
        }

        // A bare word followed by `(` is a function call, as in `= lower(:name)`. A word
        // followed by another word is a qualified column, which the tokenizer split at its dot.
        return ($tokens[$at + 1]['word'] ?? '') === '(';
    }

    /**
     * Whether the parenthesized list that opens at `$at`, after an `IN`, is bounded: a list of
     * placeholders, numbers, or texts, a runtime hole the constant fragments leave, or a subquery
     * over a list PHP binds (`json_each(:ids)`) or one that is itself bounded. `IN (SELECT id FROM
     * temp.changed)` is as big as that table, which nothing in the statement bounds: the kept
     * Folder view's catch-up read 316,000 rows through it.
     *
     * @param list<array{word: string, depth: int}> $tokens
     */
    private function isBoundList(array $tokens, int $at): bool
    {
        if (($tokens[$at]['word'] ?? '') !== '(') {
            return false;
        }
        $first = $tokens[$at + 1]['word'] ?? '';
        if ($first === ')' || self::isValueToken($first)) {
            return true;
        }
        if ($first !== 'select') {
            return false;
        }
        $depth = $tokens[$at]['depth'];
        $inner = [];
        for ($index = $at + 1; isset($tokens[$index]); $index++) {
            if ($tokens[$index]['word'] === ')' && $tokens[$index]['depth'] === $depth) {
                break;
            }
            $inner[] = ['word' => $tokens[$index]['word'], 'depth' => $tokens[$index]['depth'] - $depth - 1];
        }
        foreach ($inner as $token) {
            if ($token['word'] === 'json_each' || $token['word'] === 'carray') {
                return true;
            }
        }

        return $this->hasTopLevelWord($inner, 'limit') || $this->constrainsRowIdentifyingColumn($inner, true);
    }

    /** Whether `$word` is a placeholder, a number, or a quoted text, as the tokenizer emits them. */
    private static function isValueToken(string $word): bool
    {
        return \str_starts_with($word, ':') || $word === '#' || $word === "'";
    }

    /**
     * True when everything the top-level SELECT projects is an aggregate call and there
     * is no top-level GROUP BY. I.e. the statement returns exactly one row.
     *
     * Conservative by construction: the projection is accepted only when EVERY
     * comma-separated item at the projection's own depth opens with an aggregate
     * function name. Anything it cannot read that way (a CTE, a compound SELECT, a bare
     * column alongside the aggregate) falls through to "not bounded", which errs toward
     * asking rather than toward silence.
     *
     * @param list<array{word: string, depth: int}> $tokens
     */
    private function isAggregateOnlyProjection(array $tokens): bool
    {
        if ($this->hasTopLevelWord($tokens, 'group')) {
            return false;
        }

        $start = null;
        $end = null;
        foreach ($tokens as $index => $token) {
            if ($token['depth'] !== 0) {
                continue;
            }
            if ($start === null && $token['word'] === 'select') {
                $start = $index + 1;
                continue;
            }
            if ($start !== null && $token['word'] === 'from') {
                $end = $index;
                break;
            }
        }
        if ($start === null || $end === null || $start >= $end) {
            return false;
        }

        // The projection sits one level below any parenthesis its items open, so its own
        // depth is the depth of the SELECT keyword: 0.
        $expectFunction = true;
        for ($index = $start; $index < $end; $index++) {
            $word = $tokens[$index]['word'];
            if ($tokens[$index]['depth'] !== 0) {
                continue; // inside an aggregate's own parentheses
            }
            if ($word === ',') {
                $expectFunction = true;
                continue;
            }
            if (!$expectFunction) {
                continue; // an alias tail (`AS n`) after an accepted aggregate
            }
            if ($word === 'distinct') {
                return false; // SELECT DISTINCT … projects rows, not an aggregate
            }
            if (!\in_array($word, self::AGGREGATE_FUNCTIONS, true)) {
                return false;
            }
            if (($tokens[$index + 1]['word'] ?? '') !== '(') {
                return false; // a column that merely shares an aggregate's name
            }
            $expectFunction = false;
        }

        return true;
    }

    /**
     * @param list<array{word: string, depth: int}> $tokens
     */
    private function hasTopLevelWord(array $tokens, string $word): bool
    {
        foreach ($tokens as $token) {
            if ($token['depth'] === 0 && $token['word'] === $word) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split $sql into lower-cased significant tokens, each tagged with the parenthesis
     * depth it sits at.
     *
     * Comments, string literals and quoted identifiers are skipped whole, so a `LIMIT`
     * spelled inside `WHERE name = 'LIMIT 1'` is not a LIMIT, and `rate_limit` is not
     * `limit`. Words, `(`, `)`, `,` and `=` are the only tokens emitted. That is
     * everything the three bound checks read. `(` and `)` carry the depth OUTSIDE the
     * parentheses they open or close, so a token's depth is the nesting level it belongs
     * to. (Same scanner idea as {@see FetchOneMustNotIncludeLimitRule}, generalized from
     * "is there a top-level LIMIT" to a token stream, because these checks need to see
     * neighbors.)
     *
     * @return list<array{word: string, depth: int}>
     */
    private function tokenize(string $sql): array
    {
        $tokens = [];
        $length = \strlen($sql);
        $depth = 0;
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];

            if ($char === '-' && $i + 1 < $length && $sql[$i + 1] === '-') {
                $newline = \strpos($sql, "\n", $i);
                $i = $newline === false ? $length : $newline + 1;
                continue;
            }

            if ($char === '/' && $i + 1 < $length && $sql[$i + 1] === '*') {
                $end = \strpos($sql, '*/', $i + 2);
                $i = $end === false ? $length : $end + 2;
                continue;
            }

            // A single-quoted text is a value, which a pin reads, so it leaves one token.
            if ($char === "'") {
                $i = $this->skipQuoted($sql, $i, "'", "'");
                $tokens[] = ['word' => "'", 'depth' => $depth];
                continue;
            }

            // A placeholder is a value, `:name` or `?`, kept apart from the column it names.
            if (($char === ':' || $char === '@' || $char === '$') && $i + 1 < $length && ($sql[$i + 1] === '_' || \ctype_alpha($sql[$i + 1]))) {
                $start = ++$i;
                while ($i < $length && ($sql[$i] === '_' || \ctype_alnum($sql[$i]))) {
                    $i++;
                }
                $tokens[] = ['word' => ':' . \strtolower(\substr($sql, $start, $i - $start)), 'depth' => $depth];
                continue;
            }
            if ($char === '?') {
                $tokens[] = ['word' => ':?', 'depth' => $depth];
                $i++;
                continue;
            }

            // A number is a value, `#`.
            if (\ctype_digit($char)) {
                while ($i < $length && (\ctype_digit($sql[$i]) || $sql[$i] === '.')) {
                    $i++;
                }
                $tokens[] = ['word' => '#', 'depth' => $depth];
                continue;
            }

            $closing = match ($char) {
                '"', '`' => $char,
                '[' => ']',
                default => null,
            };
            if ($closing !== null) {
                $i = $this->skipQuoted($sql, $i, $char, $closing);
                continue;
            }

            if ($char === '(') {
                $tokens[] = ['word' => '(', 'depth' => $depth];
                $depth++;
                $i++;
                continue;
            }

            if ($char === ')') {
                $depth = \max(0, $depth - 1);
                $tokens[] = ['word' => ')', 'depth' => $depth];
                $i++;
                continue;
            }

            if ($char === ',') {
                $tokens[] = ['word' => ',', 'depth' => $depth];
                $i++;
                continue;
            }

            // Comparison operators are emitted as a whole run, so `>=` is `>=` and never
            // a bare `=`. Without this, `file_path >= :lo`. The first half of every
            // PathScopeCondition directory range, and the shape of both shipped OOMs.
            // reads as an equality on a row-identifying column and the read looks bounded.
            if ($char === '<' || $char === '>' || $char === '=' || $char === '!') {
                $start = $i;
                while ($i < $length && \str_contains('<>=!', $sql[$i])) {
                    $i++;
                }
                $tokens[] = ['word' => \substr($sql, $start, $i - $start), 'depth' => $depth];
                continue;
            }

            if ($char === '_' || \ctype_alpha($char)) {
                $start = $i;
                while ($i < $length && ($sql[$i] === '_' || \ctype_alnum($sql[$i]))) {
                    $i++;
                }
                $tokens[] = ['word' => \strtolower(\substr($sql, $start, $i - $start)), 'depth' => $depth];
                continue;
            }

            $i++;
        }

        return $tokens;
    }

    /**
     * Index just past the quoted run starting at $start. A doubled quote inside a
     * same-delimiter run (`''`, `""`) is an escaped quote, not the end of the run.
     */
    private function skipQuoted(string $sql, int $start, string $open, string $close): int
    {
        $length = \strlen($sql);
        $i = $start + 1;

        while ($i < $length) {
            if ($sql[$i] !== $close) {
                $i++;
                continue;
            }

            if ($open === $close && $i + 1 < $length && $sql[$i + 1] === $close) {
                $i += 2;
                continue;
            }

            return $i + 1;
        }

        // Unterminated: consume the rest rather than re-scanning it as SQL.
        return $length;
    }

    /** Resolve the called name against the configured list, case-insensitively. */
    private function matchMethod(string $calledName): ?string
    {
        foreach ($this->methods as $method) {
            if (\strcasecmp($method, $calledName) === 0) {
                return $method;
            }
        }

        return null;
    }

    /**
     * The `$sql` parameter is first on every one of these helpers. PHP requires
     * positional arguments to precede named ones, so the first positional argument is
     * always argument 0; named arguments are matched on `sql` so they are not a blind
     * spot. Unpacked arguments (`...$args`) carry no per-argument expression to inspect.
     */
    private function findSqlArg(MethodCall $node): ?Node\Expr
    {
        foreach ($node->getArgs() as $arg) {
            if ($arg->unpack) {
                continue;
            }

            if (!$arg->name instanceof Identifier) {
                return $arg->value;
            }

            if ($arg->name->toString() === 'sql') {
                return $arg->value;
            }
        }

        return null;
    }
}
