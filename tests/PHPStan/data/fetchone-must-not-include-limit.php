<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;

/**
 * Fixtures for {@see \Tests\PHPStan\Rules\FetchOneMustNotIncludeLimitRule}.
 */
final class FetchOneLimitOffenders
{
    public function __construct(
        private readonly SqliteStatementRunner $runner,
    ) {
    }

    /**
     * Flagged: the shipped TaskPresetRepository::deletePreset() shape. A trailing
     * top-level LIMIT that made every delete fail to prepare.
     */
    public function scheduleReferenceCheck(int $presetId): void
    {
        $this->runner->fetchOne(
            'SELECT s.schedule_name FROM schedules s
             INNER JOIN schedule_task_presets stp ON stp.schedule_id = s.id
             WHERE stp.preset_id = :preset_id LIMIT 1',
            [':preset_id' => [$presetId, SQLITE3_INTEGER]],
            '[fixture] schedule reference check'
        );
    }

    /** Flagged: lower-case keyword. */
    public function lowerCaseLimit(): void
    {
        $this->runner->fetchOne('SELECT id FROM media_files limit 1', [], '[fixture] lower');
    }

    /** Flagged: top-level LIMIT that trails a legitimate subquery. */
    public function topLevelAfterSubquery(): void
    {
        $this->runner->fetchOne(
            'SELECT id FROM media_files WHERE library_id IN (SELECT id FROM libraries LIMIT 5) LIMIT 1',
            [],
            '[fixture] after subquery'
        );
    }

    /** Flagged: LIMIT with an OFFSET tail is still a top-level LIMIT. */
    public function limitWithOffset(): void
    {
        $this->runner->fetchOne('SELECT id FROM media_files LIMIT 1 OFFSET 4', [], '[fixture] offset');
    }

    /** Flagged: SQL concatenated from literals still resolves to a constant string. */
    public function concatenatedLimit(): void
    {
        $this->runner->fetchOne('SELECT id FROM media_files' . ' ORDER BY id' . ' LIMIT 1', [], '[fixture] concat');
    }

    /** Flagged: fetchScalarInt() delegates straight to fetchOne(). */
    public function scalarIntWithLimit(): void
    {
        $this->runner->fetchScalarInt('SELECT COUNT(*) FROM media_files LIMIT 1', [], '[fixture] scalar');
    }

    /** Flagged: exists() routes through fetchOne() too. */
    public function existsWithLimit(): void
    {
        $this->runner->exists('SELECT 1 FROM media_files WHERE id = 1 LIMIT 1', [], '[fixture] exists');
    }

    /** Flagged: a named $sql argument is not a blind spot. */
    public function namedArgument(): void
    {
        $this->runner->fetchOne(
            bindings: [],
            sql: 'SELECT id FROM media_files LIMIT 1',
            context: '[fixture] named'
        );
    }
}

/**
 * None of these may be flagged.
 */
final class FetchOneLimitAllowed
{
    public function __construct(
        private readonly SqliteStatementRunner $runner,
        private readonly SqliteConnection $db,
    ) {
    }

    /**
     * OK: the MediaFileRepository shape. LIMIT confined to a correlated subquery.
     * This is the case a bare /LIMIT/ match would wrongly flag.
     */
    public function limitInsideSubquery(): void
    {
        $this->runner->fetchOne(
            'SELECT mf.id,
                    (SELECT mei.media_entry_id FROM media_entry_items mei
                      WHERE mei.media_item_id = mf.media_item_id AND mei.position = 1 LIMIT 1) AS primary_entry
             FROM media_files mf WHERE mf.id = :id',
            [':id' => [1, SQLITE3_INTEGER]],
            '[fixture] subquery limit'
        );
    }

    /** OK: LIMIT inside a CTE's parenthesised body. */
    public function limitInsideCte(): void
    {
        $this->runner->fetchOne(
            'WITH recent AS (SELECT id FROM media_files ORDER BY id DESC LIMIT 10)
             SELECT id FROM recent',
            [],
            '[fixture] cte'
        );
    }

    /** OK: the word LIMIT only appears inside a SQL string literal. */
    public function limitInsideStringLiteral(): void
    {
        $this->runner->fetchOne("SELECT id FROM media_files WHERE filename = 'LIMIT 1'", [], '[fixture] literal');
    }

    /** OK: an escaped quote must not end the string literal early. */
    public function limitInsideStringLiteralWithEscapedQuote(): void
    {
        $this->runner->fetchOne("SELECT id FROM t WHERE name = 'it''s LIMIT 1'", [], '[fixture] escaped');
    }

    /** OK: LIMIT is only a substring of an identifier. */
    public function limitAsIdentifierSubstring(): void
    {
        $this->runner->fetchOne('SELECT rate_limit FROM api_tokens WHERE id = 1', [], '[fixture] identifier');
    }

    /** OK: a quoted identifier that happens to be named "limit". */
    public function quotedLimitIdentifier(): void
    {
        $this->runner->fetchOne('SELECT "limit" FROM api_tokens WHERE id = 1', [], '[fixture] quoted');
    }

    /** OK: the word only appears in a comment. */
    public function limitInsideComment(): void
    {
        $this->runner->fetchOne(
            'SELECT id FROM media_files -- LIMIT 1 would break this
             WHERE id = 1',
            [],
            '[fixture] comment'
        );
    }

    /** OK: fetchAll() appends nothing, so its own LIMIT is legal. */
    public function fetchAllWithLimit(): void
    {
        $this->runner->fetchAll('SELECT id FROM media_files LIMIT 50', [], '[fixture] fetchAll');
    }

    /** OK: execute() appends nothing either. */
    public function executeWithLimit(): void
    {
        $this->runner->execute('DELETE FROM media_files WHERE id IN (SELECT id FROM t LIMIT 5)', [], '[fixture] execute');
    }

    /** OK: a direct prepare() is not the runner's single-row path. */
    public function directPrepare(): void
    {
        $this->db->prepare('SELECT id FROM media_files LIMIT 1');
    }

    /** OK: a direct query() likewise. */
    public function directQuery(): void
    {
        $this->db->query('SELECT id FROM media_files LIMIT 1');
    }

    /** OK: SQL built from a runtime value is not a constant string. Never guessed at. */
    public function dynamicSql(string $tail): void
    {
        $this->runner->fetchOne('SELECT id FROM media_files ' . $tail, [], '[fixture] dynamic');
    }

    /** OK: no top-level LIMIT at all. */
    public function plainQuery(): void
    {
        $this->runner->fetchOne('SELECT id FROM media_files WHERE id = :id', [], '[fixture] plain');
    }
}

/**
 * OK: a fetchOne() that belongs to some other class entirely.
 */
final class NotTheStatementRunner
{
    /** @param array<string, mixed> $bindings */
    public function fetchOne(string $sql, array $bindings, string $context): ?string
    {
        return null;
    }

    public function callsOwnFetchOne(): void
    {
        $this->fetchOne('SELECT id FROM media_files LIMIT 1', [], '[fixture] other class');
    }
}
