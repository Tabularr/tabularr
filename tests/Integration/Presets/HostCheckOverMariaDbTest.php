<?php

declare(strict_types=1);

namespace Tests\Integration\Presets;

use PresetSite\Database\Schema;
use PresetSite\Host\HostCheck;
use PresetSite\Host\HostConfig;
use Tests\Support\Presets\MariaDbTestCase;

/**
 * Holds the database lines of the preset website's host check over MariaDB: the server, a whole preview,
 * the version of the tables, and the rights of the site's user.
 *
 * The check's other lines draw a preset at the website and ask GitHub, so only its database part runs.
 */
final class HostCheckOverMariaDbTest extends MariaDbTestCase
{
    public function testTheHostCheckReadsTheServerTheTablesAndTheRights(): void
    {
        $this->writeHost();
        $said = $this->check();
        self::assertStringContainsString('ok    The database is MariaDB 11.8.9.', $said);
        self::assertStringContainsString('ok    The database takes a whole preview.', $said);
        self::assertStringContainsString('ok    The tables are version ' . Schema::VERSION . '.', $said);
        self::assertStringContainsString('ok    The database user can change no table.', $said);

        $this->admin->exec('DELETE FROM schema_versions WHERE version = ' . Schema::VERSION);
        self::assertStringContainsString(sprintf('FAIL  The tables are version %d and this upload needs %d.', Schema::VERSION - 1, Schema::VERSION), $this->check());
    }

    /** What the check's database part prints for the tree's config. */
    private function check(): string
    {
        $config = HostConfig::load($this->tree);
        self::assertInstanceOf(HostConfig::class, $config);
        $check = new HostCheck($this->tree);
        ob_start();
        (fn() => $this->database($config))->call($check);

        return (string) ob_get_clean();
    }
}
