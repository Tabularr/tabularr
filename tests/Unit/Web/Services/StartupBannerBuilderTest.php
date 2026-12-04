<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\AppVersion;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Diagnostics\HostResources;
use App\Core\Diagnostics\StartupBanner;
use App\Core\Logging\LogClock;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ByteFormatter;
use App\Web\Services\StartupBannerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The banner is a claim about the running deployment, so what is tested is that it
 * reports resolved fact. The database path the app actually bound, the config file
 * it actually read. And that a fact it cannot obtain reads "unavailable" rather
 * than a plausible wrong number.
 */
final class StartupBannerBuilderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** A directory tree no host has, so realpath() cannot resolve anything beneath it. */
    private const string ABSENT_ROOT = '/srv/startup-banner-fixture-absent';

    private string $procRoot = '';

    protected function setUp(): void
    {
        $this->procRoot = $this->createTemporaryDirectory('banner-proc');

        // Pin the data root so the banner does not depend on where this checkout
        // lives. A deep absolute path would wrap onto a continuation line and
        // change the box's line count.
        putenv(AppDataRoot::ENV_VAR . '=' . self::ABSENT_ROOT);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();

        if (!is_dir($this->procRoot)) {
            return;
        }
        foreach (scandir($this->procRoot) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            unlink($this->procRoot . '/' . $entry);
        }
    }

    private function writeProcFixture(): void
    {
        file_put_contents($this->procRoot . '/meminfo', implode("\n", [
            'MemTotal:       131850000 kB',
            'MemAvailable:    38000000 kB',
        ]) . "\n");
        file_put_contents(
            $this->procRoot . '/cpuinfo',
            "processor\t: 0\n\nprocessor\t: 1\n\nprocessor\t: 2\n\nprocessor\t: 3\n",
        );
    }

    public function testDataRootSourceChangesWithTheEnvironmentOverride(): void
    {
        $this->writeProcFixture();
        $text = implode("\n", $this->builder()->build('background ready'));
        self::assertStringContainsString('(TABULARR_DATA_DIR)', $text);

        putenv(AppDataRoot::ENV_VAR . '= ');
        AppDataRoot::resetForTests();
        $default = implode("\n", $this->builder()->build('background ready'));
        self::assertStringContainsString('(default)', $default);
        self::assertStringNotContainsString('(TABULARR_DATA_DIR)', $default);
    }

    private function builder(?SqliteConnection $db = null, string $dbPath = '/data/tabularr.db'): StartupBannerBuilder
    {
        $config = self::createStub(Config::class);
        // Paths that cannot exist on any host, so realpath() falls through to the raw
        // value and the assertions below stay platform-independent.
        $config->method('getConfigJsonPath')->willReturn(self::ABSENT_ROOT . '/src/Config/config.json');
        $config->method('getLogDir')->willReturn(self::ABSENT_ROOT . '/logs');
        $config->method('getStringSetting')->willReturn('UTC');

        $library = self::createStub(MainDatabase::class);
        $library->method('getDatabasePath')->willReturn($dbPath);
        if ($db !== null) {
            $library->method('getDb')->willReturn($db);
        } else {
            $library->method('getDb')->willThrowException(new \RuntimeException('database is unopenable'));
        }

        return new StartupBannerBuilder(
            $config,
            $library,
            new StartupBanner(),
            new ByteFormatter(),
            new HostResources($this->procRoot, '/nonexistent-cgroup', HostPlatform::Linux),
            new LogClock($config),
        );
    }

    private function openDatabase(int $schemaVersion): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('PRAGMA user_version = ' . $schemaVersion);

        return $db;
    }

    /** @param list<string> $lines */
    private function findLine(array $lines, string $needle): string
    {
        foreach ($lines as $line) {
            if (str_contains($line, $needle)) {
                return $line;
            }
        }

        self::fail('No banner line contains "' . $needle . '". Got:' . "\n" . implode("\n", $lines));
    }

    /**
     * The banner is written at boot, before anything has proved which FrankenPHP
     * execution model this is, so the Runtime line has a third state and must use it.
     *
     * The suite runs under the CLI SAPI, where the extension is absent. So this pins
     * what it can: the SAPI branch names the SAPI, and none of the three ever prints an
     * unqualified claim. The observed states are pinned in FrankenPhpRuntimeTest, and
     * the pairing of the two was verified against FrankenPHP 1.12.6.
     */
    public function testTheRuntimeLineNamesTheSapiWhenFrankenPhpIsNotInvolved(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $line = $this->findLine($this->builder($db)->build('scheduler=ok watcher=ok'), 'Runtime:');

        self::assertStringContainsString(PHP_SAPI, $line);
        self::assertStringContainsString('one request per execution', $line);
        self::assertStringNotContainsString('FrankenPHP', $line);

        $db->close();
    }

    /**
     * The process line carries the uid, not only the account name.
     *
     * A name alone is ambiguous on a container that adopted `PUID`/`PGID`: the remap uses
     * `usermod -o`, which permits a uid another account already holds, so `PUID=33` makes
     * `posix_getpwuid()` answer `www-data` and `PUID=65534` answers `nobody`. Both read as a
     * misconfiguration and neither is one. Measured in the lab, where a `PUID=65534`
     * container's banner said exactly `user: nobody (uid 65534)`. The number is what the
     * operator set, so the number is always shown.
     *
     * Skipped where ext-posix is absent: the fallback there is `get_current_user()`, which
     * has no uid to report, and the deployment this line exists for is Linux.
     */
    public function testTheProcessLineCarriesTheUidBesideTheAccountName(): void
    {
        if (!function_exists('posix_geteuid')) {
            self::markTestSkipped('ext-posix is absent (Windows); there is no uid to print.');
        }

        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $line = $this->findLine($this->builder($db)->build('scheduler=ok watcher=ok'), 'Process:');

        self::assertMatchesRegularExpression(
            '/user: .+ \(uid \d+\)/',
            $line,
            'The banner reports an account name without the uid. On a PUID container that '
            . 'name can belong to an unrelated passwd entry, so the line reads as a fault '
            . 'the operator did not cause and hides the number they actually configured.',
        );

        $db->close();
    }

    /** The line a container's log gets names the build as the banner does. */
    public function testTheSummaryIsOneLineThatNamesTheBuild(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $summary = $this->builder($db)->summary();

        self::assertSame(
            AppVersion::NAME . ' ' . AppVersion::display() . ' (commit: ' . AppVersion::commit() . ', channel: ' . AppVersion::CHANNEL . ')',
            $summary,
        );

        $db->close();
    }

    public function testTitleNamesTheApplicationAndItsVersion(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $lines = $this->builder($db)->build('scheduler=ok watcher=ok');

        self::assertStringContainsString(AppVersion::NAME, $lines[2]);
        self::assertStringContainsString(AppVersion::display(), $lines[2]);

        $db->close();
    }

    /**
     * The version line has to identify the *build*, not just the release.
     *
     * Two installs both reporting `v0.1.0-beta` can be weeks of commits apart, and this
     * log is where somebody looks when they behave differently. The build number rides
     * inside display() once stamped; the commit is named separately because it is
     * deliberately not part of the version string ({@see AppVersion::COMMIT}).
     *
     * The suite runs from a checkout, which is exactly the state that used to print a
     * useless `commit: dev`; it now resolves to the checkout's own hash. Asserted through
     * {@see AppVersion::commit()} rather than against a literal so this pins the *wiring*.
     * that the banner asks the authority. While AppVersionTest pins what the authority
     * answers.
     */
    public function testTheVersionLineCarriesTheCommitAndChannel(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $line = $this->findLine($this->builder($db)->build('scheduler=ok watcher=ok'), 'Version:');

        self::assertStringContainsString(AppVersion::display(), $line);
        self::assertStringContainsString('commit: ' . AppVersion::commit(), $line);
        self::assertStringContainsString('channel: ' . AppVersion::CHANNEL, $line);

        $db->close();
    }

    /**
     * The two fields the banner earns its place with: a deployment reading a
     * different database or config.json than its operator assumes looks healthy from
     * every other angle, and these lines settle it without a debugging session.
     */
    public function testReportsTheResolvedDatabaseAndConfigPaths(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $lines = $this->builder($db, '/mnt/nas/databases/tabularr.db')->build('scheduler=ok watcher=ok');

        self::assertStringContainsString(
            'Database: /mnt/nas/databases/tabularr.db',
            $this->findLine($lines, 'Database:'),
        );
        self::assertStringContainsString(
            'Config File: ' . self::ABSENT_ROOT . '/src/Config/config.json',
            $this->findLine($lines, 'Config File:'),
        );
        self::assertStringContainsString(
            'Log Directory: ' . self::ABSENT_ROOT . '/logs',
            $this->findLine($lines, 'Log Directory:'),
        );

        $db->close();
    }

    /**
     * A path that exists is printed as the filesystem resolves it. Config derives its
     * own config.json path with a `..` still in it, and that string is not the one an
     * operator would go and look at.
     */
    public function testAnExistingPathIsPrintedResolved(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $indirect = $this->procRoot . '/../' . basename($this->procRoot) . '/meminfo';
        $lines = $this->builder($db, $indirect)->build('scheduler=ok watcher=ok');

        self::assertStringContainsString(
            (string) realpath($this->procRoot . '/meminfo'),
            $this->findLine($lines, 'Database:'),
        );
        self::assertStringNotContainsString('/../', $this->findLine($lines, 'Database:'));

        $db->close();
    }

    /**
     * The un-resolvable branch is where a mixed spelling can reach the banner: the
     * app joins with '/', so a Windows path that does not exist yet. A database
     * about to be created. Keeps its raw, half-converted form. realpath() would have
     * settled it, and here there is nothing to resolve, so the display rule does.
     */
    public function testAWindowsPathThatCannotBeResolvedIsStillPrintedWithOneSeparator(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $lines = $this->builder($db, 'C:\\ProgramData\\Banner/databases/tabularr.db')
            ->build('scheduler=ok watcher=ok');

        self::assertStringContainsString(
            'Database: C:\\ProgramData\\Banner\\databases\\tabularr.db',
            $this->findLine($lines, 'Database:'),
        );

        $db->close();
    }

    public function testReportsBothSchemaVersions(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $lines = $this->builder($db)->build('scheduler=ok watcher=ok');

        self::assertStringContainsString('database v38, config v', $this->findLine($lines, 'Schema:'));

        $db->close();
    }

    public function testReportsHostResources(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $lines = $this->builder($db)->build('scheduler=ok watcher=ok');

        self::assertStringContainsString('4 logical CPUs', $this->findLine($lines, 'Processor:'));
        self::assertStringContainsString('125.74 GB', $this->findLine($lines, 'Total Memory:'));
        self::assertStringContainsString('36.24 GB', $this->findLine($lines, 'Available Memory:'));

        $db->close();
    }

    public function testCarriesTheBackgroundServicesSummaryVerbatim(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $summary = 'scheduler=Launched pid 991 watcher=Check throttled';
        $lines = $this->builder($db)->build($summary);

        self::assertStringContainsString($summary, $this->findLine($lines, 'Background Services:'));

        $db->close();
    }

    /**
     * The boot whose banner is worth the most is the one where the database is the
     * broken thing. It must still print, and still name the path it failed on.
     */
    public function testDegradesWhenTheDatabaseCannotBeOpened(): void
    {
        $this->writeProcFixture();

        $lines = $this->builder(null, '/mnt/nas/databases/tabularr.db')->build('scheduler=ok watcher=ok');

        self::assertStringContainsString('database vunavailable', $this->findLine($lines, 'Schema:'));
        self::assertStringContainsString(
            '/mnt/nas/databases/tabularr.db',
            $this->findLine($lines, 'Database:'),
        );
    }

    /** No /proc (i.e. Windows): the memory figures say so rather than reading 0 B. */
    public function testReportsUnavailableRatherThanZeroWhenHostFiguresAreMissing(): void
    {
        $db = $this->openDatabase(38);

        $lines = $this->builder($db)->build('scheduler=ok watcher=ok');

        self::assertStringContainsString('unavailable', $this->findLine($lines, 'Total Memory:'));
        self::assertStringContainsString('unavailable', $this->findLine($lines, 'Available Memory:'));

        $db->close();
    }

    public function testEveryFieldLineIsPresentAndInOrder(): void
    {
        $this->writeProcFixture();
        $db = $this->openDatabase(38);

        $lines = $this->builder($db)->build('scheduler=ok watcher=ok');
        $labels = [
            'Version', 'Runtime', 'PHP', 'Platform', 'Processor', 'Total Memory',
            'Available Memory', 'Process', 'Log Timezone', 'Data Root', 'Config File',
            'Log Directory', 'Database', 'Schema', 'Background Services',
        ];

        // Every label appears exactly once, after the 5 header lines, in order.
        // Line positions are NOT fixed: a value longer than the box wraps onto
        // continuation lines, so a path-valued field can occupy more than one.
        $previous = 4;
        foreach ($labels as $label) {
            $found = null;
            foreach ($lines as $index => $line) {
                if (str_contains($line, $label . ': ')) {
                    self::assertNull($found, $label . ' appears on more than one line');
                    $found = $index;
                }
            }
            self::assertNotNull($found, $label . ' is missing from the banner');
            self::assertGreaterThan($previous, $found, $label . ' is out of order');
            $previous = $found;
        }

        self::assertCount(count($labels) + 6, $lines, 'no field is expected to wrap in this fixture');

        $db->close();
    }
}
