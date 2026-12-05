<?php

declare(strict_types=1);

namespace Tests\Unit\Feedback;

use FeedbackSite\Host\FeedbackConfig;
use FeedbackSite\Host\HostCheck;
use FeedbackSite\Mail\Mail;
use FeedbackSite\Store\MessageStore;
use FeedbackSite\Store\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds what the host reads and sends without a database: the config, the check of the server, and the notice.
 */
final class FeedbackHostTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string INBOX = 'https://feedback.tabularr.com/inbox';

    public function testAConfigNamesTheAddressAndTheDatabase(): void
    {
        $config = FeedbackConfig::fromJson((string) json_encode(self::config()));

        self::assertInstanceOf(FeedbackConfig::class, $config);
        self::assertSame('https://feedback.tabularr.com', $config->url);
        self::assertSame(self::INBOX, $config->inbox());
        self::assertSame(['localhost', 3306, 'u1_feedback', 'u1_feedback'], [$config->databaseHost, $config->databasePort, $config->databaseName, $config->databaseUser]);
        $other = FeedbackConfig::fromJson((string) json_encode(self::config(['port' => 3307])));
        self::assertInstanceOf(FeedbackConfig::class, $other);
        self::assertSame(3307, $other->databasePort);
    }

    /** @return iterable<string, array{string, string}> */
    public static function wrongConfigs(): iterable
    {
        yield 'not JSON' => ['{"url": ', 'not JSON'];
        yield 'no address' => [(string) json_encode(['url' => ''] + self::config()), 'url is missing'];
        yield 'an address with a path' => [(string) json_encode(['url' => 'https://feedback.tabularr.com/'] + self::config()), 'url must be an https address'];
        yield 'plain http' => [(string) json_encode(['url' => 'http://feedback.tabularr.com'] + self::config()), 'url must be an https address'];
        yield 'no password' => [(string) json_encode(self::config(['password' => ''])), 'database.password is missing'];
        yield 'a port in quotes' => [(string) json_encode(self::config(['port' => '3306'])), 'database.port must be a number'];
        yield 'the operator without the App' => [(string) json_encode(['operator_github_id' => 1001] + self::config()), 'github.client_id is missing'];
        yield 'the App without the operator' => [(string) json_encode(['github' => self::GITHUB] + self::config()), 'operator_github_id is missing'];
        yield 'an operator in quotes' => [(string) json_encode(['operator_github_id' => '1001', 'github' => self::GITHUB] + self::config()), 'operator_github_id must be the number'];
        yield 'an operator of zero' => [(string) json_encode(['operator_github_id' => 0, 'github' => self::GITHUB] + self::config()), 'operator_github_id must be the number'];
        yield 'no client secret' => [(string) json_encode(['operator_github_id' => 1001, 'github' => ['client_secret' => ' '] + self::GITHUB] + self::config()), 'github.client_secret is missing'];
    }

    public function testTheInboxIsOnWithTheOperatorAndTheAppAloneAndKnowsTheId(): void
    {
        $off = FeedbackConfig::fromJson((string) json_encode(self::config()));
        $on  = FeedbackConfig::fromJson((string) json_encode(['operator_github_id' => 1001, 'github' => self::GITHUB] + self::config()));

        self::assertInstanceOf(FeedbackConfig::class, $off);
        self::assertFalse($off->hasInbox());
        self::assertInstanceOf(FeedbackConfig::class, $on);
        self::assertTrue($on->hasInbox());
        self::assertSame([1001, 'Iv23liExample'], [$on->operator, $on->clientId]);
    }

    #[DataProvider('wrongConfigs')]
    public function testAWrongConfigNamesTheSettingAndNoValue(string $json, string $said): void
    {
        $config = FeedbackConfig::fromJson($json);

        self::assertIsString($config);
        self::assertStringContainsString($said, $config);
        self::assertStringNotContainsString('secret-password', $config);
        self::assertStringNotContainsString('app-secret', $config);
    }

    public function testNoConfigIsNoStoreAndAWrittenOneIsRead(): void
    {
        $root = $this->createTemporaryDirectory('feedback-config');
        mkdir($root . '/private');

        self::assertNull(FeedbackConfig::load($root));
        file_put_contents($root . '/' . FeedbackConfig::FILE, (string) json_encode(self::config()));
        self::assertInstanceOf(FeedbackConfig::class, FeedbackConfig::load($root));
    }

    public function testTheHostCheckSaysWhetherTheInboxIsOn(): void
    {
        $root = $this->createTemporaryDirectory('feedback-inbox-check');
        mkdir($root . '/private');
        $said = static function (array $config) use ($root): string {
            file_put_contents($root . '/' . FeedbackConfig::FILE, (string) json_encode($config));
            ob_start();
            (new HostCheck($root))->run();

            return (string) ob_get_clean();
        };

        self::assertStringContainsString('note  The Inbox is off, because the config names no operator_github_id and github.', $said(self::config(['host' => '127.0.0.1', 'port' => 1])));
        $on = $said(['operator_github_id' => 1001, 'github' => self::GITHUB] + self::config(['host' => '127.0.0.1', 'port' => 1]));
        self::assertStringContainsString(extension_loaded('curl') ? 'ok    The Inbox is on, and the extension curl is on.' : 'FAIL  The Inbox needs the extension curl.', $on);
        self::assertStringNotContainsString('app-secret', $on);
    }

    /**
     * The notice goes through the mailbox noreply@tabularr.com, whose password the operator writes into the
     * private config, so a check before it is filled names the key and sends nothing.
     */
    public function testTheHostCheckNamesTheKeyOfTheMailboxPassword(): void
    {
        $root = $this->createTemporaryDirectory('feedback-mailbox-check');
        mkdir($root . '/private');
        file_put_contents($root . '/' . FeedbackConfig::FILE, (string) json_encode(self::config(['host' => '127.0.0.1', 'port' => 1])));
        ob_start();
        (new HostCheck($root))->run();
        $said = (string) ob_get_clean();

        self::assertStringContainsString("FAIL  mail.password in private/config.json is empty. Fill it with the password of the mailbox noreply@tabularr.com, which hPanel sets under Emails. Until then no notice says that messages arrived.
", $said);
        self::assertStringNotContainsString('PHP can send mail.', $said);
        self::assertStringContainsString(extension_loaded('openssl') ? 'ok    The extension openssl is on.' : 'FAIL  Turn on openssl', $said);

        $config = FeedbackConfig::fromJson((string) json_encode(['mail' => ['password' => 'the-mailbox-password']] + self::config()));
        self::assertInstanceOf(FeedbackConfig::class, $config);
        self::assertSame('the-mailbox-password', $config->mailPassword);
        $empty = FeedbackConfig::fromJson((string) json_encode(self::config()));
        self::assertInstanceOf(FeedbackConfig::class, $empty);
        self::assertSame('', $empty->mailPassword);
        self::assertSame('mail.password must be text in quotation marks.', FeedbackConfig::fromJson((string) json_encode(['mail' => ['password' => 5]] + self::config())));
    }

    /** @return iterable<string, array{string, bool, string}> */
    public static function servers(): iterable
    {
        yield 'the MariaDB of the host' => ['11.8.9-MariaDB-log', true, 'MariaDB 11.8.9'];
        yield 'the tested MariaDB' => ['11.8.9-MariaDB-0+deb13u1 from Debian', true, 'MariaDB 11.8.9'];
        yield 'a later MariaDB' => ['12.1.2-MariaDB', true, 'MariaDB 12.1.2'];
        yield 'an older 11.8' => ['11.8.8-MariaDB-log', false, 'MariaDB 11.8.8'];
        yield 'MariaDB 10.11' => ['10.11.14-MariaDB-0+deb12u2', false, 'MariaDB 10.11.14'];
        yield 'MySQL' => ['8.4.13', false, 'MySQL 8.4.13'];
        yield 'MySQL that looks newer' => ['12.0.0-commercial', false, 'MySQL 12.0.0'];
        yield 'no version' => ['unknown', false, ''];
    }

    #[DataProvider('servers')]
    public function testTheHostCheckTakesMariaDbFromTheTestedVersionAlone(string $version, bool $takes, string $server): void
    {
        self::assertSame('11.8.9', HostCheck::MARIADB_FLOOR);
        $problem = HostCheck::serverProblem($version);

        self::assertSame($takes, $problem === null, (string) $problem);
        self::assertSame($server === '' ? null : $server, HostCheck::server($version));
        if (!$takes) {
            self::assertStringContainsString($server === '' ? "“{$version}”" : "The database is {$server}.", (string) $problem);
            self::assertStringContainsString('The website runs on MariaDB 11.8.9 or later', (string) $problem);
        }
    }

    public function testTheSitesUserMayChangeRowsAndNoTable(): void
    {
        self::assertSame([], Schema::needlessIn('GRANT SELECT, INSERT, UPDATE, DELETE ON `u1_feedback`.* TO `u1_feedback`@`%`'));
        self::assertSame([], Schema::needlessIn('GRANT USAGE ON *.* TO `u1_feedback`@`%`'));
        self::assertSame(['ALTER', 'DROP', 'GRANT OPTION'], Schema::needlessIn('GRANT SELECT, ALTER, DROP ON `u1_feedback`.* TO `u1_feedback`@`%` WITH GRANT OPTION'));
        self::assertSame(['ALL PRIVILEGES'], Schema::needlessIn('GRANT ALL PRIVILEGES ON `u1_feedback`.* TO `u1_feedback`@`%`'));
    }

    /**
     * Hostinger's read and write grant adds two rights that hPanel cannot take away, and neither changes a table: DELETE
     * HISTORY deletes the history of a system-versioned table, which the website has none of, and SHOW CREATE ROUTINE
     * reads a routine's text. A right that changes a table beside them is still named.
     */
    public function testHostingersReadAndWriteGrantPassesAndARightThatChangesTablesStillFails(): void
    {
        self::assertSame([], Schema::needlessIn('GRANT SELECT, INSERT, UPDATE, DELETE, DELETE HISTORY, SHOW CREATE ROUTINE ON `u1_feedback`.* TO `u1_feedback`@`%`'));
        self::assertSame(['DROP'], Schema::needlessIn('GRANT SELECT, INSERT, UPDATE, DELETE, DELETE HISTORY, SHOW CREATE ROUTINE, DROP ON `u1_feedback`.* TO `u1_feedback`@`%`'));
        self::assertSame(['CREATE ROUTINE'], Schema::needlessIn('GRANT SELECT, DELETE HISTORY, SHOW CREATE ROUTINE, CREATE ROUTINE ON `u1_feedback`.* TO `u1_feedback`@`%`'));
    }

    /** A user without DELETE passes every other check, and then the nightly job deletes nothing. */
    public function testTheSitesUserMayDoWhatTheFormAndTheJobsNeed(): void
    {
        $to = ' TO `u1_feedback`@`%`';
        self::assertSame([], Schema::missingIn(['GRANT USAGE ON *.*' . $to, 'GRANT SELECT, INSERT, UPDATE, DELETE ON `u1_feedback`.*' . $to], 'u1_feedback'));
        self::assertSame(['DELETE'], Schema::missingIn(['GRANT USAGE ON *.*' . $to, 'GRANT SELECT, INSERT, UPDATE ON `u1_feedback`.*' . $to], 'u1_feedback'));
        self::assertSame(['SELECT', 'INSERT', 'UPDATE', 'DELETE'], Schema::missingIn(['GRANT USAGE ON *.*' . $to], 'u1_feedback'));
        self::assertSame([], Schema::missingIn(['GRANT ALL PRIVILEGES ON `u1\_feedback`.*' . $to], 'u1_feedback'));
        self::assertSame([], Schema::missingIn(['GRANT SELECT, INSERT, UPDATE, DELETE ON *.*' . $to], 'u1_feedback'));
        self::assertSame([], Schema::missingIn(['GRANT SELECT, INSERT, UPDATE, DELETE ON `u1\_%`.*' . $to], 'u1_feedback'));
        self::assertSame(['SELECT', 'INSERT', 'UPDATE', 'DELETE'], Schema::missingIn(['GRANT SELECT, INSERT, UPDATE, DELETE ON `u1_presets`.*' . $to], 'u1_feedback'), 'Rights on another database are none on this one.');
        self::assertSame(['DELETE'], Schema::missingIn(['GRANT SELECT, INSERT, UPDATE, DELETE ON `u1_feedback`.`notices`' . $to, 'GRANT SELECT, INSERT, UPDATE ON `u1_feedback`.*' . $to], 'u1_feedback'), 'A right on one table is not one on the messages.');
    }

    public function testTheNoticeSaysHowManyAndWhereAndNothingOfAMessage(): void
    {
        $one   = Mail::notice(1, 1, self::INBOX);
        $three = Mail::notice(3, 40, self::INBOX);

        self::assertSame('Tabularr feedback: 1 new message', $one->subject);
        self::assertSame('Tabularr feedback: 3 new messages', $three->subject);
        self::assertSame(<<<'TEXT'
            3 new messages arrived since the last notice. Read them in the Inbox:
            https://feedback.tabularr.com/inbox

            This mail holds no message and no address. It comes once an hour at most.

            TEXT, self::text($three));
        self::assertStringStartsWith("1 new message arrived since the last notice. Read it in the Inbox:\nhttps://feedback.tabularr.com/inbox\n", self::text($one), 'One message is "it", not "them".');
        self::assertSame(['From', 'MIME-Version', 'Content-Type', 'Content-Transfer-Encoding', 'Auto-Submitted'], array_keys($three->headers()));
        self::assertSame('Tabularr feedback <noreply@tabularr.com>', $three->headers()['From']);
        self::assertSame('contact@tabularr.com', Mail::TO);
        self::assertMatchesRegularExpression('~^(?:[A-Za-z0-9+/=]{1,76}\r\n)+$~D', $three->body());
    }

    public function testTheNoticeSaysWhenTheFormIsFull(): void
    {
        $full = self::text(Mail::notice(2, MessageStore::MOST, self::INBOX));

        self::assertStringContainsString('The Inbox holds 20,000 messages, the most it keeps, so the form takes no more until some are deleted.', $full);
        self::assertStringNotContainsString('the most it keeps', self::text(Mail::notice(2, MessageStore::MOST - 1, self::INBOX)));
    }

    /** The GitHub App of a config that turns the Inbox on. */
    private const array GITHUB = ['client_id' => 'Iv23liExample', 'client_secret' => 'app-secret-of-40-letters-0123456789abcd'];

    /**
     * @param array<string, string|int> $database What differs in the database's section.
     * @return array{url: string, database: array<string, string|int>}
     */
    private static function config(array $database = []): array
    {
        return ['url' => 'https://feedback.tabularr.com', 'database' => $database + ['host' => 'localhost', 'name' => 'u1_feedback', 'user' => 'u1_feedback', 'password' => 'secret-password-of-24-letters']];
    }

    private static function text(Mail $mail): string
    {
        return str_replace("\r\n", "\n", (string) base64_decode($mail->body(), true));
    }
}
