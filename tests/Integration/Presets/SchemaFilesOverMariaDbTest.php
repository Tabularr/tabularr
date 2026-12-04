<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use PresetSite\Database\Database;
use PresetSite\Database\Schema;
use Tests\Support\Presets\MariaDbTestCase;
use Tests\Support\ReadsFolders;

/**
 * Holds that a file of presets/database that an operator runs again, after a run that stopped between its statements
 * or after one that finished, makes what is missing and loses no row.
 */
#[ReadsFolders('presets/database')]
final class SchemaFilesOverMariaDbTest extends MariaDbTestCase
{
    /** The files whose first lines say that a run that stopped is finished by running the file again. */
    private const array FILES_THAT_MAY_RUN_AGAIN = ['005-the-list-for-the-app.sql', '007-collections.sql', '008-longer-descriptions.sql', '009-the-lists-counts.sql'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin->exec("INSERT INTO people VALUES (2002, 'person-2002', '2019-11-12', '2026-11-01', '2026-12-01')");
        $this->admin->exec("INSERT INTO presets (id, kind, author, made_at, public_number, public_since) VALUES ('aaaa0001', 'filter', 2002, '2026-10-30', 1, '2026-11-01')");
        $this->admin->exec("INSERT INTO versions (preset, number, state, name, category, description, words, license, made_with, json, json_hash, facts, sent_at, search, drawn_with, decided_at, changes, size, brackets) VALUES ('aaaa0001', 1, 'approved', 'One', 'Video', 'It finds.', '', 'CC0-1.0', 'Tabularr', '{}', '', '{}', '2026-10-30', '', 'x', '2026-11-01', 'Finds more.', 2, 1)");
        $this->admin->exec("INSERT INTO totals (preset, community, downloads, saves, ratings, stars) VALUES ('aaaa0001', 'aaaa0001', 9, 3, 5, 20)");
        $this->admin->exec("INSERT INTO collections (id, author, name, description, state, made_at) VALUES ('c0000001', 2002, 'Mine', 'Mine.', 'approved', '2026-11-20')");
        $this->admin->exec("INSERT INTO collection_presets (collection, preset, community, position) VALUES ('c0000001', 'aaaa0001', 'aaaa0001', 1), ('c0000001', '00000001', NULL, 2)");
    }

    public function testTheListForTheAppIsMadeWhenItsFileRunsAgainAfterAStop(): void
    {
        $this->admin->exec('ALTER TABLE versions DROP COLUMN changes');
        $this->admin->exec('DELETE FROM schema_versions WHERE version >= 5');

        $this->runFile('005-the-list-for-the-app.sql');

        self::assertSame(['', '3'], [$this->column('SELECT changes FROM versions')[0] ?? 'none', $this->column('SELECT saves FROM totals')[0] ?? ''], 'The saves counted since the stop stay.');
        self::assertContains('5', $this->column('SELECT version FROM schema_versions'));
    }

    public function testCollectionsAreMadeWhenTheirFileRunsAgainAfterAStop(): void
    {
        $this->admin->exec('DROP TABLE collection_presets');
        $this->admin->exec('DELETE FROM schema_versions WHERE version = 7');

        $this->runFile('007-collections.sql');

        self::assertSame(['1', '0'], [$this->column('SELECT COUNT(*) FROM collections')[0] ?? '', $this->column('SELECT COUNT(*) FROM collection_presets')[0] ?? '']);
        self::assertContains('7', $this->column('SELECT version FROM schema_versions'));
    }

    public function testTheListsCountsAreMadeWhenTheirFileRunsAgainAfterAStop(): void
    {
        $this->admin->exec('ALTER TABLE versions DROP COLUMN brackets');
        $this->admin->exec('DELETE FROM schema_versions WHERE version = 9');

        $this->runFile('009-the-lists-counts.sql');

        self::assertSame(['2', '1'], [$this->column('SELECT size FROM versions')[0] ?? '', $this->column('SELECT brackets FROM versions')[0] ?? ''], 'The file {} holds the one bracket of the version.');
        self::assertContains('9', $this->column('SELECT version FROM schema_versions'));
    }

    /** The tables are of a version once every file up to it ran, so that the host check names a file that stopped. */
    public function testTheTablesAreOfTheVersionWhoseFilesAllRan(): void
    {
        $database = new Database($this->host->config());
        self::assertSame(Schema::VERSION, Schema::version($database));

        $this->admin->exec('ALTER TABLE versions DROP COLUMN changes');
        $this->admin->exec('DELETE FROM schema_versions WHERE version = 5');
        self::assertSame(4, Schema::version($database), 'The file of version 5 stopped, and those after it ran.');

        $this->runFile('005-the-list-for-the-app.sql');
        self::assertSame(Schema::VERSION, Schema::version($database));
    }

    /** A second run changes nothing before it reaches its version, which the database holds already and refuses. */
    public function testASecondRunLosesNoRow(): void
    {
        $before = $this->everything();
        foreach (['005-the-list-for-the-app.sql', '006-tabularrs-own-unrated.sql', '007-collections.sql', '008-longer-descriptions.sql', '009-the-lists-counts.sql'] as $file) {
            $this->runFile($file, withVersion: false);
        }

        self::assertSame($before, $this->everything());
    }

    /**
     * A file that may run again ends without an error on its second whole run, because phpMyAdmin shows an
     * error in red and the guide tells the operator to stop and send it. Its version keeps the time of the
     * first run.
     */
    public function testASecondWholeRunOfAFileThatMayRunAgainEndsWithoutAnError(): void
    {
        $this->admin->exec("UPDATE schema_versions SET applied_at = '2026-01-01 00:00:00'");
        $before = $this->everything();
        foreach (self::FILES_THAT_MAY_RUN_AGAIN as $file) {
            $this->runFile($file);
        }

        self::assertSame($before, $this->everything());
    }

    /**
     * Runs a file's statements as an operator does.
     *
     * @param bool $withVersion Whether to run its last statement too, which writes its version.
     */
    private function runFile(string $file, bool $withVersion = true): void
    {
        foreach (self::statements((string) file_get_contents(self::ROOT . '/presets/database/' . $file)) as $statement) {
            if ($withVersion || !str_starts_with($statement, 'INSERT INTO schema_versions')) {
                $this->admin->exec($statement);
            }
        }
    }
}
