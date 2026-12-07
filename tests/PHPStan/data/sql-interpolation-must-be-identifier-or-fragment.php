<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Connections\Registry\ConnectionRole;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\MediaServer\MediaServerService;
use SQLite3;

/** A file-scope constant, so the fixture's own class does not have to be in the reflection provider. */
const FIXTURE_TABLE = 'media_files';

/**
 * Fixtures for {@see \Tests\PHPStan\Rules\SqlInterpolationMustBeIdentifierOrFragmentRule}.
 * The rule is configured in the test to treat this namespace as in-scope.
 */
final class SqlInterpolationSites
{
    public function __construct(
        private readonly SqliteStatementRunner $runner,
        private readonly SqliteConnection $db,
    ) {
    }

    /** OK: the whole statement is a literal, so there is no hole at all. */
    public function literal(): void
    {
        $this->runner->fetchAll('SELECT id FROM media_files', [], 'literal');
    }

    /** OK: a class constant folds to a constant string, which is the source itself. */
    public function classConstant(): void
    {
        $this->runner->fetchAll('SELECT id FROM ' . FIXTURE_TABLE, [], 'constant');
    }

    /** OK: an integer cannot carry SQL. */
    public function integerHole(int $limit): void
    {
        $this->runner->fetchAll('SELECT id FROM media_files LIMIT ' . $limit, [], 'int');
    }

    /** OK: the name is quoted, and the type says so wherever it lands. */
    public function quotedIdentifier(string $table): void
    {
        $quoted = SqlIdentifier::quote($table);
        $this->runner->fetchAll("SELECT id FROM {$quoted}", [], 'identifier');
    }

    /** OK: a fragment carries its own bindings. */
    public function fragment(SqlFragment $scope): void
    {
        $this->runner->fetchAll('SELECT id FROM media_files WHERE ' . $scope->sql, [], 'fragment');
    }

    /** OK: a finished query carries its own bindings too. */
    public function builtQuery(BuiltQuery $query): void
    {
        $this->runner->fetchAll($query->sql, [], 'built');
    }

    /** OK: an enum spells its own literal. */
    public function enumLiteral(ConnectionRole $role): void
    {
        $this->runner->fetchAll(
            'SELECT id FROM connections WHERE type IN (' . $role->sqlLiteral() . ')',
            [],
            'enum',
        );
    }

    /** OK: a literal class spells its own literal. */
    public function literalClass(MediaServerService $service): void
    {
        $this->runner->fetchAll(
            'SELECT id FROM mediaserver_titles WHERE service = ' . $service->sqlLiteral(),
            [],
            'literal class',
        );
    }

    /**
     * OK: a placeholder run built over array_fill holds nothing but placeholders.
     *
     * @param list<int> $ids
     */
    public function placeholderRun(array $ids): void
    {
        $this->db->prepare(
            'SELECT id FROM media_files WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
    }

    /**
     * OK: the marker vouches for a statement the rule cannot read through.
     *
     * @param list<string> $placeholders
     */
    public function markedRun(array $placeholders): void
    {
        /* sql-identifier: a run of named placeholders, one per bound id */
        $this->runner->fetchAll(
            'SELECT id FROM media_files WHERE id IN (' . implode(',', $placeholders) . ')',
            [],
            'marked',
        );
    }

    /** OK: the call is not on a statement runner. */
    public function notARunner(\DateTimeImmutable $clock, string $format): string
    {
        return $clock->format($format);
    }

    /** Flagged: a bare name interpolated into the statement. */
    public function unquotedTable(string $table): void
    {
        $this->runner->fetchAll('SELECT id FROM ' . $table, [], 'unquoted');
    }

    /**
     * Flagged: a run this rule cannot read, with no marker vouching for it.
     *
     * @param list<string> $placeholders
     */
    public function unmarkedRun(array $placeholders): void
    {
        $this->runner->fetchAll(
            'SELECT id FROM media_files WHERE id IN (' . implode(',', $placeholders) . ')',
            [],
            'unmarked',
        );
    }

    /** Flagged: a value escaped into a literal is exactly what binding is for. */
    public function escapedValue(string $name): void
    {
        $this->db->querySingle(
            "SELECT id FROM media_files WHERE filename = '" . SQLite3::escapeString($name) . "'"
        );
    }

    /** Allowed: the sql of a typed bound list is bound values, like a fragment's. */
    public function boundList(\App\Core\Database\SqlBoundList $ids): void
    {
        $this->runner->fetchAll('SELECT id FROM media_files WHERE ' . $ids->sql, $ids->bindings, 'bound list');
    }

    /** Allowed: the sql of a typed run of bound values is a placeholder run. */
    public function boundValues(\App\Core\Database\SqlBoundValues $ids): void
    {
        $this->runner->fetchAll('SELECT id FROM media_files WHERE id IN (' . $ids->sql . ')', $ids->bindings, 'bound values');
    }
}
