<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use PresetSite\Database\Database;
use PresetSite\Ratings\Scores;
use Site\Http\Response;
use Tests\Support\Presets\MariaDbTestCase;
use Tests\Support\Presets\OtherRequest;

/**
 * Holds what the preset website does when two people, or a person and the operator, act at the same moment.
 *
 * One of the two is a process of its own, which locks first and commits while the test's own request waits.
 */
final class RacesOverMariaDbTest extends MariaDbTestCase
{
    private const string ONE = 'aaaa0001';
    private const string TWO = 'aaaa0002';

    private const string LOCKS_AUTHOR = 'SELECT github_id FROM people WHERE github_id = 2002 FOR UPDATE';

    protected function setUp(): void
    {
        parent::setUp();
        $this->host->open = true;
        $this->host->be('stranger');
        $this->preset(self::ONE, 'Filter One');
        $this->host->be('operator-example');
    }

    public function testARatingIsTakenWhileTheScoreChanges(): void
    {
        $this->host->get('/p/' . self::ONE . '/filter-preset-filter-one.json');
        $other = OtherRequest::holding(["UPDATE totals SET downloads = downloads + 1 WHERE preset = '" . self::ONE . "'"]);
        self::assertSame(303, $this->post('/rate/' . self::ONE, ['stars' => '4'])->status, $this->host->log());
        $other->end();
        self::assertSame(['2 1 4'], $this->column("SELECT CONCAT_WS(' ', downloads, ratings, stars) FROM totals"));
    }

    public function testADownloadIsCountedWhileAnotherOneIs(): void
    {
        (new Scores(new Database($this->host->config())))->addDownload(self::ONE);
        $other = OtherRequest::holding(["UPDATE totals SET downloads = downloads + 1 WHERE preset = '" . self::ONE . "'"]);
        self::assertSame(200, $this->host->get('/p/' . self::ONE . '/filter-preset-filter-one.json')->status);
        $other->end();
        self::assertSame(['3'], $this->column('SELECT downloads FROM totals'), $this->host->log());
    }

    /** Of two I Use This of one preset sent at once, only the first counts toward the day. */
    public function testAnIUseThisSentWhileAnotherIsTakenCountsNothing(): void
    {
        $other = OtherRequest::holding(['SELECT github_id FROM people WHERE github_id = 1001 FOR UPDATE'], ["INSERT INTO person_downloads (person, preset, community) VALUES (1001, '" . self::ONE . "', '" . self::ONE . "')"]);
        self::assertSame(303, $this->post('/used/' . self::ONE, [])->status, $this->host->log());
        $other->end();
        self::assertSame([], $this->column("SELECT hits FROM limits WHERE what = 'used'"));
        self::assertSame(1, $this->rowsIn('person_downloads'));
    }

    public function testAVersionSentWhileItsPresetIsRemovedIsRemovedWithIt(): void
    {
        $other = OtherRequest::holding([self::LOCKS_AUTHOR], [self::version(self::ONE, 2, 'waiting')]);
        self::assertSame(303, $this->post('/review/' . self::ONE . '/remove', ['reason' => 'spam'])->status, $this->host->log());
        $other->end();
        self::assertSame(['1 removed', '2 removed'], $this->column("SELECT CONCAT_WS(' ', number, state) FROM versions ORDER BY number"));
    }

    public function testAPresetSentWhileTheThirdUpheldReportBlocksIsRefused(): void
    {
        $this->admin->exec("INSERT INTO decisions (made_at, what, person, preset) VALUES ('2026-11-01', 'uphold', 2002, 'bbbb0001'), ('2026-11-01', 'uphold', 2002, 'bbbb0002')");
        $this->admin->exec("INSERT INTO reports (preset, community, made_at, reason, state) VALUES ('aaaa0001', 'aaaa0001', '2026-11-01', 'spam', 'open')");
        $other = OtherRequest::holding([self::LOCKS_AUTHOR], ["INSERT INTO presets (id, kind, author, made_at) VALUES ('aaaa0002', 'filter', 2002, '2026-12-01')", self::version(self::TWO, 1, 'waiting')]);
        self::assertSame(303, $this->post('/review/' . self::ONE . '/remove', ['reason' => 'spam'])->status, $this->host->log());
        $other->end();
        self::assertSame(['2002'], $this->column('SELECT person FROM blocks'));
        self::assertSame(['refused'], $this->column("SELECT state FROM versions WHERE preset = 'aaaa0002'"), 'A blocked account has a preset that waits.');
    }

    public function testAPresetWhoseAuthorLeavesWhileItIsRemovedIsRemoved(): void
    {
        $other = OtherRequest::holding([self::LOCKS_AUTHOR], ['UPDATE presets SET author = NULL WHERE author = 2002', 'DELETE FROM people WHERE github_id = 2002']);
        self::assertSame(303, $this->post('/review/' . self::ONE . '/remove', ['reason' => 'spam'])->status, $this->host->log());
        $other->end();
        self::assertSame(['removed'], $this->column('SELECT state FROM versions'));
        self::assertSame(['remove'], $this->column('SELECT what FROM decisions WHERE person IS NULL'));
    }

    public function testARatingTakenBackWhileItsPresetIsDeletedLeavesNothing(): void
    {
        $this->host->get('/p/' . self::ONE . '/filter-preset-filter-one.json');
        $this->post('/rate/' . self::ONE, ['stars' => '4']);
        $other = OtherRequest::holding(["DELETE FROM presets WHERE id = '" . self::ONE . "'"]);
        $this->post('/rate/' . self::ONE, ['stars' => '']);
        $other->end();
        self::assertSame([], $this->column('SELECT preset FROM totals'));
    }

    /**
     * A locking read of a row that another request changed after this one began to read sees the newer row,
     * as on MySQL. MariaDB 11.8 would refuse it with error 1020 and the work would start again, but the
     * connection turns that off.
     */
    public function testWorkThatReadsARowAnotherRequestChangedSeesTheChange(): void
    {
        $this->admin->exec("INSERT INTO site_values (name, value) VALUES ('race', '1')");
        $database = new Database($this->host->config());
        $tries    = 0;
        $value    = $database->together(function () use ($database, &$tries): string {
            $tries++;
            $database->row("SELECT value FROM site_values WHERE name = 'race'");
            if ($tries === 1) {
                $this->admin->exec("UPDATE site_values SET value = '2' WHERE name = 'race'");
            }

            return (string) ($database->row("SELECT value FROM site_values WHERE name = 'race' FOR UPDATE")['value'] ?? '');
        });

        self::assertSame(['2', 1], [$value, $tries]);
    }

    /**
     * Reads at one moment see none of a change another request commits between them, also where the server starts
     * a connection at READ COMMITTED, which a host's own config can set. MariaDB ignores a consistent snapshot at
     * any level but REPEATABLE READ, so the snapshot asks for that level itself. The session's level is set here,
     * because a new connection takes the server's default as its own.
     */
    public function testReadsAtOneMomentSeeNoChangeMadeBetweenThemWhereTheServerReadsCommittedRows(): void
    {
        $this->admin->exec("INSERT INTO site_values (name, value) VALUES ('race', '1')");
        $database = new Database($this->host->config());
        $database->change('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $read = static fn(): string => (string) ($database->row("SELECT value FROM site_values WHERE name = 'race'")['value'] ?? '');

        $values = $database->snapshot(function () use ($read): array {
            $before = $read();
            $this->admin->exec("UPDATE site_values SET value = '2' WHERE name = 'race'");

            return [$before, $read()];
        });

        self::assertSame([['1', '1'], '2'], [$values, $read()]);
        self::assertSame('READ-COMMITTED', $database->row('SELECT @@session.transaction_isolation AS level')['level'] ?? null, 'The session keeps its own level for every other statement.');
    }

    /**
     * A download of a preset that other downloads change on every try is counted on the first try. MariaDB 11.8
     * would refuse each try with error 1020, because the transaction's first read came before the other download
     * changed the totals, and the download would be lost after three tries. The connection asks MariaDB to read
     * the newest row under the lock, as MySQL does.
     */
    public function testADownloadIsCountedWhileOtherDownloadsKeepChangingThePreset(): void
    {
        $database = new Database($this->host->config());
        $scores   = new Scores($database);
        $scores->addDownload(self::ONE);
        $tries = 0;
        $database->together(function () use ($database, $scores, &$tries): void {
            $tries++;
            $database->row('SELECT COUNT(*) AS found FROM limits');
            $this->admin->exec("UPDATE totals SET downloads = downloads + 1 WHERE preset = '" . self::ONE . "'");
            $scores->addDownload(self::ONE);
        });

        self::assertSame([['3'], 1], [$this->column('SELECT downloads FROM totals'), $tries]);
    }

    /** Makes a public preset of the stranger's. */
    private function preset(string $id, string $name): void
    {
        $this->admin->exec("INSERT INTO presets (id, kind, author, made_at, public_number, public_since) VALUES ('{$id}', 'filter', 2002, '2026-10-30', 1, '2026-11-01')");
        $this->admin->exec(self::version($id, 1, 'approved', $name));
    }

    private static function version(string $preset, int $number, string $state, string $name = 'Filter'): string
    {
        return "INSERT INTO versions (preset, number, state, name, category, description, words, license, made_with, json, json_hash, facts, sent_at, drawn_with) VALUES ('{$preset}', {$number}, '{$state}', '{$name}', 'Video', 'It finds.', '', 'CC0-1.0', '', '{}', '', '{}', '2026-10-30', '0.1.0-beta')";
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $path, array $fields): Response
    {
        return $this->host->post($path, $fields + ['form' => $this->host->formToken()]);
    }
}
