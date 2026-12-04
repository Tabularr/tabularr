<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\Catalog;
use PresetSite\Database\Schema;
use PresetSite\Host\AccountSite;
use PresetSite\Host\Front;
use PresetSite\Host\HostCheck;
use PresetSite\Host\HostConfig;
use PresetSite\Host\SiteLog;
use PresetSite\Host\Switches;
use PresetSite\Http\WebRequest;
use PresetSite\Release\PresetTree;
use PresetSite\View\Pages;
use Site\View\SiteUrls;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds what the operator sets up on the preset website's host: the config, the switches, the log, and
 * the files of SQL.
 */
final class PresetHostTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../..';

    private const array CONFIG = [
        'url'             => 'https://presets.tabularr.com',
        'open'            => false,
        'operator_github_id' => 1001,
        'database'        => ['host' => 'localhost', 'name' => 'u1_presets', 'user' => 'u1_presets', 'password' => 'a-long-password-1'],
        'github'          => ['client_id' => 'Iv23', 'client_secret' => 'a-secret-of-forty-characters', 'webhook_secret' => 'another-long-secret'],
    ];

    public function testTheConfigIsRead(): void
    {
        $config = HostConfig::fromJson((string) json_encode(self::CONFIG));

        self::assertInstanceOf(HostConfig::class, $config);
        self::assertSame([false, 1001, 'localhost', 'a-long-password-1'], [$config->open, $config->operator, $config->databaseHost, $config->databasePassword]);
        self::assertSame('', $config->mailPassword);
        $mail = HostConfig::fromJson((string) json_encode(['mail' => ['password' => 'the-mailbox-password']] + self::CONFIG));
        self::assertInstanceOf(HostConfig::class, $mail);
        self::assertSame('the-mailbox-password', $mail->mailPassword);
    }

    /**
     * The mail goes through the mailbox noreply@tabularr.com, whose password the operator writes into the
     * private config, so a check before it is filled names the key and sends nothing.
     */
    public function testTheHostCheckNamesTheKeyOfTheMailboxPassword(): void
    {
        $config = HostConfig::fromJson((string) json_encode(self::CONFIG));
        self::assertInstanceOf(HostConfig::class, $config);
        $check = new HostCheck($this->createTemporaryDirectory('presets-mailbox-check'));
        ob_start();
        (fn() => $this->mailbox($config))->call($check);

        self::assertSame("FAIL  mail.password in private/config.json is empty. Fill it with the password of the mailbox noreply@tabularr.com, which hPanel sets under Emails. Until then no mail says that a preset waits.
", (string) ob_get_clean());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function problems(): iterable
    {
        yield 'no database' => [['database' => null], 'database.host is missing.'];
        yield 'no password' => [['database' => ['password' => ''] + self::CONFIG['database']], 'database.password is missing.'];
        yield 'the operator as text' => [['operator_github_id' => '1001'], 'operator_github_id must be a number without quotation marks.'];
        yield 'nobody as the operator' => [['operator_github_id' => 0], 'operator_github_id must be a number without quotation marks.'];
        yield 'open as text' => [['open' => 'no'], 'open must be true or false, without quotation marks.'];
        yield 'a plain address' => [['url' => 'http://presets.tabularr.com'], 'url must be an https address without a path and without a slash at its end.'];
        yield 'an address with a slash' => [['url' => 'https://presets.tabularr.com/'], 'url must be an https address without a path and without a slash at its end.'];
        yield 'a mailbox password that is no text' => [['mail' => ['password' => 5]], 'mail.password must be text in quotation marks.'];
        yield 'a short secret' => [['github' => ['webhook_secret' => 'short'] + self::CONFIG['github']], 'github.webhook_secret is too short.'];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('problems')]
    public function testEachProblemIsNamedWithoutAValue(array $change, string $problem): void
    {
        self::assertSame($problem, HostConfig::fromJson((string) json_encode($change + self::CONFIG)));
    }

    public function testAFileThatIsNotJsonIsNamedSo(): void
    {
        self::assertSame('The config file is not JSON. Look for a missing comma or quotation mark.', HostConfig::fromJson("{'url': 'x'}"));
    }

    public function testWithoutAConfigOrWithABrokenOneThereAreNoAccounts(): void
    {
        $tree = $this->createTemporaryDirectory('presets-host');
        self::assertNull(HostConfig::load($tree));

        mkdir($tree . '/private');
        file_put_contents($tree . '/private/config.json', '{');
        $pages = new Pages(self::ROOT . '/site/templates', self::ROOT . '/presets/templates', Catalog::fromArray($tree, ['version' => 'x', 'files' => 1, 'assets' => '', 'sections' => [], 'presets' => []]), new SiteUrls(SiteUrls::PRESETS));
        self::assertSame(404, AccountSite::load($tree, $pages, 1_796_151_600)->handle(WebRequest::get('/sign-in'))->status);
        self::assertSame("2026-12-01 19:00:00 The config file is not JSON. Look for a missing comma or quotation mark.\n", (string) file_get_contents($tree . '/private/log/2026-12.log'));

        file_put_contents($tree . '/private/config.json', (string) json_encode(self::CONFIG));
        self::assertSame(200, AccountSite::load($tree, $pages, 1_796_151_600)->handle(WebRequest::get('/sign-in'))->status);
        self::assertSame(200, AccountSite::load($tree, $pages, 1_796_151_600)->handle(WebRequest::get('/rules'))->status);
    }

    /**
     * The upload names the live website's folder, which holds `private/` while an upload that goes live by
     * renames holds none, so the check reads the config there and the rest from its own tree.
     */
    public function testTheHostCheckReadsThePrivateFolderOfTheFolderItIsGiven(): void
    {
        $live = $this->createTemporaryDirectory('presets-live');
        mkdir($live . '/private');
        file_put_contents($live . '/private/config.json', '{');
        $said = static function (?string $folder = null): string {
            $process = proc_open([PHP_BINARY, self::ROOT . '/presets/bin/check-host.php', ...($folder === null ? [] : [$folder])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $out = (string) stream_get_contents($pipes[1]);
            proc_close($process);

            return $out;
        };

        self::assertStringContainsString('FAIL  Make private/config.json as the guide says.', $said());
        self::assertStringContainsString('ok    The folder private is there and can be written.', $said($live . '/'));
        self::assertStringContainsString('FAIL  The config file is not JSON.', $said($live));
    }

    public function testASwitchIsAFileBesideTheConfig(): void
    {
        $tree = $this->createTemporaryDirectory('presets-host');
        mkdir($tree . '/private');
        self::assertEquals(new Switches(), Switches::load($tree));
        touch($tree . '/private/READ-ONLY');
        self::assertEquals(new Switches(readOnly: true), Switches::load($tree));
        touch($tree . '/private/NO-SIGN-IN');
        self::assertEquals(new Switches(true, true), Switches::load($tree));
    }

    public function testTheLogIsOneLineForEachEntryAndKeepsThreeMonths(): void
    {
        $tree = $this->createTemporaryDirectory('presets-host');
        (new SiteLog($tree, 0))->write('Nothing is written without the operator\'s folder.');
        self::assertSame([], glob($tree . '/*'));

        mkdir($tree . '/private');
        foreach (['2026-08-01', '2026-09-01', '2026-10-01', '2026-11-01'] as $day) {
            (new SiteLog($tree, (int) strtotime($day . ' UTC')))->write("One\nline\x1B[31m");
        }
        self::assertSame("2026-11-01 00:00:00 One line [31m\n", (string) file_get_contents($tree . '/private/log/2026-11.log'));
        (new SiteLog($tree, 0))->trim();
        self::assertSame(['2026-09.log', '2026-10.log', '2026-11.log'], array_map(basename(...), glob($tree . '/private/log/*') ?: []));
    }

    public function testTheHostCheckTakesMariaDbFromTheTestedVersionAlone(): void
    {
        self::assertSame('11.8.9', HostCheck::MARIADB_FLOOR);
        foreach (['11.8.9-MariaDB-log' => true, '11.8.9-MariaDB-0+deb13u1 from Debian' => true, '11.8.10-MariaDB' => true, '12.1.2-MariaDB-log' => true, '5.5.5-11.8.9-MariaDB' => true, '11.8.8-MariaDB-log' => false, '11.4.5-MariaDB-log' => false, '10.11.6-MariaDB' => false, '8.4.13' => false, '9.5.0' => false, '8.4.13-log' => false, '' => false, 'x' => false] as $version => $isTaken) {
            self::assertSame($isTaken, HostCheck::serverProblem($version) === null, $version);
        }
        self::assertSame('MariaDB 11.8.9', HostCheck::server('11.8.9-MariaDB-log'));
        self::assertSame('MySQL 8.4.13', HostCheck::server('8.4.13-log'));
        self::assertNull(HostCheck::server('x'));
        self::assertSame('The database is MySQL 8.4.13. The website runs on MariaDB 11.8.9 or later alone.', HostCheck::serverProblem('8.4.13'));
        self::assertSame('The database is MariaDB 11.4.5. The website runs on MariaDB 11.8.9 or later.', HostCheck::serverProblem('11.4.5-MariaDB-log'));
        self::assertSame('The database answers its version as “x”, which names no server. The website runs on MariaDB 11.8.9 or later.', HostCheck::serverProblem('x'));
    }

    public function testEachVersionOfTheTablesIsOneFile(): void
    {
        $files = array_map(basename(...), glob(self::ROOT . '/presets/database/*.sql') ?: []);
        self::assertCount(Schema::VERSION, $files);
        foreach ($files as $index => $file) {
            self::assertStringStartsWith(sprintf('%03d-', $index + 1), $file);
            $sql = (string) file_get_contents(self::ROOT . '/presets/database/' . $file);
            // A file that may run again, which says that its second run ends without an error, keeps the version its first run wrote.
            $again = str_contains($sql, 'ends without an error') ? ' ON DUPLICATE KEY UPDATE version = version' : '';
            self::assertStringEndsWith('INSERT INTO schema_versions (version, applied_at) VALUES (' . ($index + 1) . ", UTC_TIMESTAMP()){$again};\n", $sql, $file);
            $tables = substr_count($sql, 'CREATE TABLE ');
            self::assertSame($tables, substr_count($sql, ') ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_bin;'), $file);
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function grants(): iterable
    {
        yield 'a user with nothing' => ["GRANT USAGE ON *.* TO `u`@`%` IDENTIFIED BY PASSWORD '*AB'", []];
        yield 'the site\'s user' => ['GRANT SELECT, INSERT, UPDATE, DELETE ON `presets`.* TO `u`@`%`', []];
        yield 'one that locks for a backup' => ['GRANT SELECT, INSERT, UPDATE, DELETE, LOCK TABLES ON `presets`.* TO `u`@`%`', []];
        yield "Hostinger's read and write grant" => ['GRANT SELECT, INSERT, UPDATE, DELETE, DELETE HISTORY, SHOW CREATE ROUTINE ON `u1_presets`.* TO `u1_presets`@`%`', []];
        yield "Hostinger's grant with a right that changes tables" => ['GRANT SELECT, INSERT, UPDATE, DELETE, DELETE HISTORY, SHOW CREATE ROUTINE, ALTER ON `u1_presets`.* TO `u1_presets`@`%`', ['ALTER']];
        yield 'one that may do everything' => ['GRANT ALL PRIVILEGES ON `presets`.* TO `u`@`%`', ['ALL PRIVILEGES']];
        yield 'one that may change tables' => ['GRANT SELECT, CREATE, DROP ON `presets`.* TO `u`@`%` WITH GRANT OPTION', ['CREATE', 'DROP', 'GRANT OPTION']];
        yield 'a role' => ['GRANT `admin` TO `u`@`%`', ['a role']];
    }

    /**
     * @param list<string> $needless
     */
    #[DataProvider('grants')]
    public function testAUserThatMayDoMoreIsNamed(string $grant, array $needless): void
    {
        self::assertSame($needless, Schema::needlessIn($grant));
    }

    public function testAnErrorNobodyExpectedIsWrittenDownByItsKind(): void
    {
        $tree = $this->createTemporaryDirectory('presets-host');
        mkdir($tree . '/private');
        mkdir($tree . '/data');
        file_put_contents($tree . '/data/presets.php', '<?php throw new DomainException("What a person typed");');
        $answer = Front::answer($tree, 1_796_151_600);

        self::assertSame(500, $answer->status);
        self::assertStringNotContainsString('typed', $answer->body);
        self::assertSame('max-age=31536000', $answer->headers['Strict-Transport-Security'] ?? '', 'A browser may come back over a plain address.');
        self::assertSame("2026-12-01 19:00:00 A page could not be answered: DomainException at presets.php:1.\n", (string) file_get_contents($tree . '/private/log/2026-12.log'));
    }

    /** Apache gives the files it serves itself, and its own answers, the header every page carries, as on the two other websites. */
    public function testTheStaticFilesAskForHttpsAloneForAYear(): void
    {
        self::assertStringContainsString('Header always set Strict-Transport-Security "max-age=31536000"', (string) file_get_contents(self::ROOT . '/presets/public/.htaccess'));
    }

    /** The tree holds the code that runs on the host, and nothing that draws or builds. */
    public function testTheTreeHoldsWhatRunsOnTheHost(): void
    {
        $tree = (new PresetTree(self::ROOT))->files();
        foreach (['src/AccountPages.php', 'src/Accounts/SignIn.php', 'src/GitHub/GitHub.php', 'src/Host/AccountSite.php', 'src/Database/Database.php', 'database/001-accounts.sql', 'database/002-submissions.sql', 'database/003-reviews.sql', 'database/004-ratings-and-reports.sql', 'database/007-collections.sql', 'src/CollectionPages.php', 'src/Collections/Collections.php', 'src/CommunityPages.php', 'src/Backup/Dump.php', 'src/Ratings/Ratings.php', 'src/Reports/Reports.php', 'src/Accounts/Address.php', 'bin/weekly.php', 'site/src/View/ShareCard.php', 'src/ReviewPages.php', 'src/Reviews/Reviews.php', 'src/Community/PublicPresets.php', 'src/Mail/WaitingMail.php', 'src/Releases/Redrawing.php', 'bin/hourly.php', 'src/SubmitPages.php', 'src/PageHandler.php', 'src/Submissions/Submissions.php', 'src/Drawings/DrawClient.php', 'src/Text/TextRules.php', 'public/draw.php', 'bin/check-host.php', 'bin/nightly.php', 'public/.user.ini', 'public/.htaccess', 'src/Mail/SmtpMailSender.php', 'site/src/Mail/Mailbox.php'] as $file) {
            self::assertArrayHasKey($file, $tree);
        }
        self::assertSame([], array_values(array_filter(array_keys($tree), static fn(string $path): bool => preg_match('~^(?:src/(?:Preview|Release|Drawer|Fetch)/|private/|bin/(?:build|fetch-backup|share-pictures|dev-router|check-tree|record-drawing|check-drawer))~', $path) === 1)));
    }
}
