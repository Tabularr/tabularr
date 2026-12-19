<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\DatabaseDamageWatch;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A query that meets damage on one of the app's databases leaves a marker the Status page reads.
 */
final class DatabaseDamageWatchTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private DatabaseDamageMarker $marker;
    /** @var list<string> */
    private array $stderr = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('damage-watch');
        $this->marker = DatabaseDamageMarker::in($this->dir . '/runtime');
        mkdir($this->dir . '/logs');
        file_put_contents($this->dir . '/config.json', (string) json_encode(['global_config' => ['log_dir' => $this->dir . '/logs']]));
        BootError::setConfigPath($this->dir . '/config.json');
        BootError::setStderrSink(function (string $text): void {
            $this->stderr[] = $text;
        });
    }

    protected function tearDown(): void
    {
        DatabaseDamageWatch::reset();
        BootError::setConfigPath(null);
        BootError::setStderrSink(null);
    }

    public function testAMalformedReadOnAWatchedDatabaseRecordsTheMarkerAndLogsOnce(): void
    {
        $path = DatabaseFileFixtures::dataDamaged($this->dir . '/tabularr.db');
        DatabaseDamageWatch::watch([$path], $this->marker, 'index');

        $this->readEveryRow($path);
        $this->readEveryRow($path);

        $damage = $this->marker->read();
        self::assertNotNull($damage);
        self::assertSame([$path], $damage['databases']);
        self::assertFalse($damage['checked']);
        self::assertStringContainsString('malformed', $damage['detail']);
        self::assertCount(1, $this->stderr);
        self::assertStringContainsString(NameMark::fromStars('Run *Optimize Databases* on the ') . NameMark::of(SettingsPath::Database->value) . ' page, which checks each file and names the damaged one.', $this->stderr[0]);
    }

    /**
     * runtime.db is attached to the connection of tabularr.db, and SQLite's answer on that
     * connection does not say which file it read, so damage in runtime.db names both files
     * rather than tabularr.db alone, whose advice is a restore that does not hold runtime.db.
     */
    public function testDamageOnAConnectionWithRuntimeAttachedNamesBothFiles(): void
    {
        $main = DatabaseFileFixtures::usable($this->dir . '/tabularr.db');
        $runtime = DatabaseFileFixtures::dataDamaged($this->dir . '/runtime.db');
        DatabaseDamageWatch::watch([$main, $runtime], $this->marker, 'index');

        $db = new SqliteConnection($main);
        $attach = $db->prepare('ATTACH DATABASE :path AS runtime');
        self::assertNotFalse($attach);
        $attach->bindValue(':path', $runtime, SQLITE3_TEXT);
        self::assertNotFalse($attach->execute());
        $attach->close();
        $db->recordAttached('runtime', $runtime);
        @$db->querySingle("SELECT SUM(length(v)) FROM runtime.t WHERE v > ''");
        $db->close();

        self::assertSame([$main, $runtime], $this->marker->read()['databases'] ?? null);
        self::assertStringContainsString($main . ' or ' . $runtime . ', which share one connection', $this->stderr[0] ?? '');
    }

    /** A long-lived worker reports damage again after a restore or a passing check cleared the marker. */
    public function testDamageAfterTheMarkerWasClearedIsReportedAgain(): void
    {
        $path = DatabaseFileFixtures::dataDamaged($this->dir . '/tabularr.db');
        DatabaseDamageWatch::watch([$path], $this->marker, 'index');
        $this->readEveryRow($path);

        $this->marker->clear();
        $this->readEveryRow($path);

        self::assertNotNull($this->marker->read());
        self::assertCount(2, $this->stderr);
    }

    public function testAnUnwatchedDatabaseLeavesNoMarker(): void
    {
        $watched = DatabaseFileFixtures::usable($this->dir . '/tabularr.db');
        $other = DatabaseFileFixtures::dataDamaged($this->dir . '/backup.db');
        DatabaseDamageWatch::watch([$watched], $this->marker, 'index');

        $this->readEveryRow($other);

        self::assertNull($this->marker->read());
        self::assertSame([], $this->stderr);
    }

    public function testOtherFailuresAreNotDamage(): void
    {
        $path = DatabaseFileFixtures::usable($this->dir . '/tabularr.db');
        DatabaseDamageWatch::watch([$path], $this->marker, 'index');

        $db = new SqliteConnection($path);
        @$db->querySingle('SELECT * FROM no_such_table');
        $db->close();

        self::assertNull($this->marker->read());
    }

    public function testTheMarkerKeepsTheFirstReportAndClears(): void
    {
        self::assertTrue($this->marker->record(['/data/tabularr.db'], 'first'));
        self::assertFalse($this->marker->record(['/data/runtime.db'], 'second'));
        self::assertSame('first', $this->marker->read()['detail'] ?? null);

        $this->marker->clear();

        self::assertNull($this->marker->read());
    }

    /** A check of each file replaces the report, and a restore of tabularr.db keeps what it does not replace. */
    public function testTheMarkerNarrowsToACheckedFileAndForgetsAReplacedOne(): void
    {
        self::assertTrue($this->marker->record(['/data/tabularr.db', '/data/runtime.db'], 'malformed'));

        $this->marker->forget('/data/tabularr.db');
        self::assertSame(['/data/runtime.db'], $this->marker->read()['databases'] ?? null);

        self::assertTrue($this->marker->narrow(['/data/tabularr.db'], 'page 4 is never used'));
        self::assertSame(['/data/tabularr.db'], $this->marker->read()['databases'] ?? null);
        self::assertTrue($this->marker->read()['checked'] ?? false);

        $this->marker->forget('/data/tabularr.db');
        self::assertNull($this->marker->read(), 'A report that named only the replaced file goes.');
    }

    public function testAnUnreadableMarkerIsNoMarker(): void
    {
        mkdir($this->dir . '/runtime');
        file_put_contents($this->dir . '/runtime/' . DatabaseDamageMarker::FILE_NAME, '{not json');

        self::assertNull($this->marker->read());
    }

    private function readEveryRow(string $path): void
    {
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        @$db->querySingle('SELECT COUNT(*) FROM t WHERE v > \'\'');
        @$db->querySingle('SELECT SUM(length(v)) FROM t');
        $db->close();
    }
}
