<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\DatabaseDamageHealthCheck;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Health\HealthSeverity;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Status page error a damage marker raises, and its silence without one.
 */
final class DatabaseDamageHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private DatabaseDamageMarker $marker;

    protected function setUp(): void
    {
        $this->marker = DatabaseDamageMarker::in($this->createTemporaryDirectory('damage-check') . '/runtime');
    }

    public function testTheCheckNamesTheFileAndSqlitesWords(): void
    {
        $this->marker->narrow(['/data/databases/tabularr.db'], 'database disk image is malformed');
        $issues = (new DatabaseDamageHealthCheck($this->marker))->issues();

        self::assertCount(1, $issues);
        self::assertSame(DatabaseDamageHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Error, $issues[0]->severity);
        self::assertSame(
            'tabularr.db failed a read or an integrity check. SQLite said: database disk image is malformed.'
            . NameMark::fromStars(' Run *Optimize Databases* on the ') . NameMark::of(SettingsPath::Database->value) . ' page to check it again.'
            . ' If that check fails, restore a recent backup on the ' . NameMark::of(SettingsPath::Backups->value) . ' page.',
            $issues[0]->message,
        );
        self::assertSame('/settings/backups', $issues[0]->actionUrl);
    }

    /** A failed query on the connection both files share names both, and asks for the check that tells them apart. */
    public function testAReportOfBothFilesAsksForTheCheckThatNamesTheDamagedOne(): void
    {
        $this->marker->record(['/data/databases/tabularr.db', '/data/databases/runtime.db'], 'database disk image is malformed');
        $issues = (new DatabaseDamageHealthCheck($this->marker))->issues();

        self::assertSame(
            'tabularr.db or runtime.db failed a read. SQLite said: database disk image is malformed.'
            . ' The two files share one connection, so SQLite does not say which of them is damaged.'
            . NameMark::fromStars(' Run *Optimize Databases* on the ') . NameMark::of(SettingsPath::Database->value) . ' page, which checks each file by itself, names the damaged one,'
            . ' and says what repairs it.',
            $issues[0]->message ?? null,
        );
        self::assertSame('/settings/database', $issues[0]->actionUrl);
    }

    /** runtime.db is repaired by a start that sets it aside, never by a restore, which does not hold it. */
    public function testDamageInRuntimeAloneSaysWhatRepairsIt(): void
    {
        $this->marker->narrow(['/data/databases/runtime.db'], '*** in database runtime *** Page 9: btreeInitPage() returns error code 11');
        $message = (new DatabaseDamageHealthCheck($this->marker))->issues()[0]->message ?? '';

        self::assertStringStartsWith('runtime.db failed an integrity check. SQLite said: ', $message);
        self::assertStringEndsWith(' ' . DatabaseDamageHealthCheck::RUNTIME_REPAIR, $message);
        self::assertStringNotContainsString('restore a recent backup', $message);
    }

    public function testTheCheckIsQuietWithoutAMarker(): void
    {
        self::assertSame([], (new DatabaseDamageHealthCheck($this->marker))->issues());
    }
}
