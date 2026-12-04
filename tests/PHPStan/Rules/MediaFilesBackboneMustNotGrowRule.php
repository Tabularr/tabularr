<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags any attempt to add a column to `media_files`.
 *
 * `media_files` is the append-only backbone: no row is ever hard deleted, and
 * renames insert new rows rather than updating one. Every column is paid for on every
 * row of a table that only grows (~137k live rows on the reference library and
 * climbing). Twelve columns is the shape.
 *
 * A fact true of a subset of rows goes in a side table keyed by `media_file_id`.
 * Provenance goes in `media_file_events`. Regenerable data goes in the `mediainfo_*`
 * tables or a cache.
 *
 * {@see \Tests\Unit\Library\Database\MediaFilesBackboneColumnsTest} pins the
 * canonical column list, but a fresh install runs only `CurrentSchema`, never the
 * versioned steps, so a column added by a `MigrationStep` alone is invisible to it.
 * {@see \Tests\Integration\Core\Database\Migration\SchemaConvergenceTest} compares
 * migrated against fresh, so it catches that one-sided edit, then goes green if
 * `CurrentSchema` is widened to match. Both report a table that drifted, minutes into
 * a suite run, with no line to look at. This rule reports the ALTER itself.
 *
 * `media_file_trash_entries` is the worked example of a side table. It holds the trash
 * ledger's `trashed_path`, `deleted_at` and `deleted_reason`.
 *
 * Column additions naming `media_files` as a string literal are flagged, whether
 * written through {@see \App\Core\Database\Schema\SchemaDdlOperations} or as
 * raw SQL handed to `exec()` / `query()` / `prepare()`. Every string argument is
 * checked, not just the first, because a wrapper can carry the connection ahead of
 * the table ({@see \App\Core\Database\Schema\RuntimeDdlOperations::addColumnIfMissing()}). A table
 * name computed at runtime is out of scope.
 *
 * `addGeneratedColumnIfMissing()` is absent from the configured method list: a
 * generated column is computed on read and costs no per-row storage, which is why
 * `MediaFilesBackboneColumnsTest` excludes `directory`. `renameColumnIfExists()` and a
 * column drop are absent too. Neither makes the row wider.
 *
 * Two shapes widen the table without an `ALTER`. A column added to the fresh-install
 * `CREATE TABLE` in {@see \App\Core\Database\Schema\CurrentSchema::mediaFilesColumnSql()}
 * is a multi-line literal; `MediaFilesBackboneColumnsTest` pins the resulting list.
 * The SQLite rebuild pattern (`CREATE TABLE media_files_new`, copy, drop, rename)
 * never names `media_files` in an `ALTER … ADD` and can carry a new column in the
 * `_new` body. Convergence catches a rebuild that diverges from a fresh database, and
 * the column list catches the fresh shape, so widening both to agree still fails.
 *
 * @implements Rule<MethodCall>
 */
final class MediaFilesBackboneMustNotGrowRule implements Rule
{
    /**
     * @param string   $table            The fenced table.
     * @param string[] $addColumnMethods DDL-helper methods that take a table name.
     * @param string[] $sqlMethods       Methods that take raw SQL.
     */
    public function __construct(
        private readonly string $table,
        private readonly array $addColumnMethods = [],
        private readonly array $sqlMethods = [],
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

        $methodName = $node->name->toString();
        $isAddColumn = \in_array($methodName, $this->addColumnMethods, true);
        $isSql = \in_array($methodName, $this->sqlMethods, true);
        if (!$isAddColumn && !$isSql) {
            return [];
        }

        // EVERY string-literal argument, not just the first: a wrapper can carry the
        // connection ahead of the table, as `RuntimeDdlOperations::addColumnIfMissing($main,
        // $table, …)` does. That one only ever names runtime tables, so there is no
        // exposure today. But the position of the argument is not what makes this wrong.
        foreach ($this->stringArguments($node) as $argument) {
            if ($isAddColumn && $argument === $this->table) {
                return [$this->error($node, \sprintf('%s(…, \'%s\', …)', $methodName, $this->table))];
            }

            if ($isSql && $this->isAddColumnSql($argument)) {
                return [$this->error($node, 'ALTER TABLE ' . $this->table . ' ADD COLUMN')];
            }
        }

        return [];
    }

    /**
     * Recognizes `ALTER TABLE <table> ADD [COLUMN] …` against the fenced table, tolerating
     * the whitespace and optional double-quoting SQLite accepts.
     */
    private function isAddColumnSql(string $sql): bool
    {
        $pattern = '/\bALTER\s+TABLE\s+"?' . preg_quote($this->table, '/') . '"?\s+ADD\b/i';

        return preg_match($pattern, $sql) === 1;
    }

    /**
     * @return list<string>
     */
    private function stringArguments(MethodCall $node): array
    {
        $values = [];
        foreach ($node->getArgs() as $argument) {
            if ($argument->value instanceof String_) {
                $values[] = $argument->value->value;
            }
        }

        return $values;
    }

    private function error(MethodCall $node, string $what): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            '%s adds a column to the %s backbone, which is not allowed (owner rule, standing). '
            . 'This table is append-only and only ever grows, so every column is paid for on every '
            . 'row forever. Put a fact true of a SUBSET of rows in its own side table keyed by '
            . 'media_file_id (see media_file_trash_entries, which is where media_files.trashed_path was '
            . 'evicted to by V41EvictTrashedPathToSideTable); put "what happened to this file" in '
            . 'media_file_events; put regenerable data in the mediainfo_* tables or a cache. '
            . 'See CurrentSchema::mediaFilesColumnSql() and MediaFilesBackboneColumnsTest.',
            $what,
            $this->table,
        ))
            ->identifier('mediaFiles.backboneWidened')
            ->line($node->getStartLine())
            ->build();
    }
}
