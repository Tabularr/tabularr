<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Auth\UserRepository;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\SignInWithoutAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sign-in turned on with no account, and the steps every place that reports it gives.
 */
final class SignInWithoutAccountTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT NOT NULL, password_hash TEXT NOT NULL)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function states(): iterable
    {
        yield 'sign-in off, no account' => ['none', false, false];
        yield 'forms, no account' => ['forms', false, true];
        yield 'basic, no account' => ['basic', false, true];
        yield 'forms, an account' => ['forms', true, false];
    }

    #[DataProvider('states')]
    public function testHoldsOnlyWhileSignInIsOnAndNoAccountExists(string $method, bool $account, bool $holds): void
    {
        if ($account) {
            $this->db->exec("INSERT INTO users (username, password_hash) VALUES ('owner', 'x')");
        }

        self::assertSame($holds, $this->state($method)->holds());
    }

    public function testTheStepsNameTheSettingTheRestartAndTheSecurityPageWithoutAPath(): void
    {
        $text = SignInWithoutAccount::instructions();

        self::assertStringContainsString('security_authentication_method to none', $text);
        self::assertStringContainsString('Restart Tabularr', $text);
        self::assertStringContainsString(SettingsPath::Security->value, $text);
        self::assertStringContainsString('set a username and a password', $text);
        self::assertStringContainsString(SignInWithoutAccount::GUIDE_URL, $text);
        self::assertStringNotContainsString('The log on the server', $text);
        self::assertStringNotContainsString('/var/lib', $text);
        self::assertStringNotContainsString(SignInWithoutAccount::SECURITY_PAGE, $text);
    }

    public function testTheStartsLinesNumberTheStepsAndNameTheConfigItRead(): void
    {
        $lines = SignInWithoutAccount::logLines('/var/lib/tabularr/config.json');

        self::assertCount(5, $lines);
        self::assertStringStartsWith('Sign-in is turned on in Tabularr, but no account exists', $lines[0]);
        self::assertStringStartsWith('1. On the computer Tabularr runs on', $lines[1]);
        self::assertStringStartsWith('2. Restart Tabularr', $lines[2]);
        self::assertStringStartsWith('3. Open ' . SettingsPath::Security->value, $lines[3]);
        self::assertStringContainsString('/var/lib/tabularr/config.json', $lines[4]);
        self::assertStringContainsString('#if-you-are-locked-out', $lines[4]);
    }

    private function state(string $method): SignInWithoutAccount
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturn($method);
        $config->method('getSecurityAuthenticationRequired')->willReturn('enabled');
        $config->method('getSecurityTrustedProxies')->willReturn('');
        $config->method('getSecurityNetworkAccess')->willReturn('local');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);

        return new SignInWithoutAccount(
            new AuthPolicyFactory($config),
            new UserRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            new ResultHandler($logger),
        );
    }
}
