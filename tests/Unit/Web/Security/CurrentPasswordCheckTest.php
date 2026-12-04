<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Auth\LoginAttemptRepository;
use App\Auth\User;
use App\Auth\UserRepository;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\CommonPasswords;
use App\Web\Security\CurrentPasswordCheck;
use App\Web\Security\KnownBrowser;
use App\Web\Security\LoginRateLimiter;
use App\Web\Security\PasswordHasher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\UnusedTempPath;

final class CurrentPasswordCheckTest extends TestCase
{
    private const string MISSING = 'Type the current password.';

    private string $signInMethod = 'forms';

    private ?User $account = null;

    private int $recentFailures = 0;

    private int $recordedFailures = 0;

    private int $ceilingFailures = 0;

    /** @var list<string> */
    private array $failedBuckets = [];

    private string $knownBrowserKey;

    protected function setUp(): void
    {
        $_SERVER['REMOTE_ADDR'] = '192.168.1.20';
        $this->account = new User(1, 'owner', password_hash('stored-password', PASSWORD_DEFAULT), 1, null, '', '');
        $this->knownBrowserKey = UnusedTempPath::with('known-browser-', '.key');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        UnusedTempPath::sweep($this->knownBrowserKey);
    }

    private function check(): CurrentPasswordCheck
    {
        $config = self::createStub(Config::class);
        $config->method('getSecurityAuthenticationMethod')->willReturnCallback(fn(): string => $this->signInMethod);
        $users = self::createStub(UserRepository::class);
        $users->method('findFirst')->willReturnCallback(
            fn(): Result => $this->account === null ? Result::success() : Result::successWithObject($this->account),
        );
        $attempts = self::createStub(LoginAttemptRepository::class);
        $attempts->method('countRecentFailures')->willReturnCallback(
            fn(string $bucket): Result => Result::successWithInt(str_starts_with($bucket, LoginRateLimiter::BROWSER_PREFIX) ? 0 : $this->recentFailures),
        );
        $attempts->method('countRecentFailuresOutside')->willReturnCallback(fn(): Result => Result::successWithInt($this->ceilingFailures));
        $attempts->method('record')->willReturnCallback(function (string $bucket, string $username, bool $succeeded): Result {
            $this->recordedFailures += $succeeded ? 0 : 1;
            if (!$succeeded) {
                $this->failedBuckets[] = $bucket;
            }

            return Result::successWithInt(1);
        });

        return new CurrentPasswordCheck(
            $users,
            new PasswordHasher(new CommonPasswords()),
            new LoginRateLimiter($attempts, self::createStub(ResultHandler::class), self::createStub(LoggerInterface::class)),
            new AuthPolicyFactory($config),
            self::createStub(ResultHandler::class),
            \Tests\Support\KnownBrowsers::at($this->knownBrowserKey),
        );
    }

    /**
     * A request carrying `$body` and the known-browser cookie this install signed for a new browser.
     *
     * @param array<string, string> $body
     */
    private function knownRequest(array $body): Request
    {
        $value = (string) \Tests\Support\KnownBrowsers::at($this->knownBrowserKey)->value(null);

        return new Request('POST', '/settings/security/save', [], ['Cookie' => KnownBrowser::COOKIE . '=' . $value], $body);
    }

    /** @param array<string, string> $body */
    private static function request(array $body): Request
    {
        return new Request('POST', '/settings/security/save', body: $body);
    }

    public function testTheRightPasswordOpensTheChange(): void
    {
        self::assertTrue($this->check()->applies());
        self::assertNull($this->check()->refusal(self::request(['current_password' => 'stored-password']), self::MISSING));
        self::assertSame(0, $this->recordedFailures);
    }

    public function testAMissingPasswordIsRefusedWithTheCallersSentence(): void
    {
        self::assertSame(self::MISSING, $this->check()->refusal(self::request([]), self::MISSING));
        self::assertSame(0, $this->recordedFailures, 'an empty field is not a guess');
    }

    /** A wrong answer counts as a failed sign-in, so the field is no faster to guess than the sign-in page. */
    public function testAWrongPasswordIsRefusedAndCountsAsAFailedSignIn(): void
    {
        $refusal = $this->check()->refusal(self::request(['current_password' => 'not-it']), self::MISSING);

        self::assertSame('The current password is wrong.', $refusal);
        self::assertSame(1, $this->recordedFailures);
    }

    /** Past the sign-in limit even the right password is refused, as the sign-in page refuses it. */
    public function testTheSignInLimitHoldsTheField(): void
    {
        $this->recentFailures = 10;

        $refusal = $this->check()->refusal(self::request(['current_password' => 'stored-password']), self::MISSING);

        self::assertNotNull($refusal);
        self::assertStringContainsString('Too many failed sign-ins. Try again in 15 minutes.', $refusal);
    }

    /**
     * Past the ceiling across every address, a browser that signed in here before still opens
     * the change with the right password, and a browser that never did is refused, under
     * Basic as under Forms.
     */
    #[DataProvider('signInMethods')]
    public function testAKnownBrowserPassesTheCeilingAndAnUnknownOneDoesNot(string $method): void
    {
        $this->signInMethod = $method;
        $this->ceilingFailures = SettingsRegistry::LOGIN_GLOBAL_FAILURE_THRESHOLD;

        $unknown = $this->check()->refusal(self::request(['current_password' => 'stored-password']), self::MISSING);
        $known = $this->check()->refusal($this->knownRequest(['current_password' => 'stored-password']), self::MISSING);

        self::assertNotNull($unknown);
        self::assertStringContainsString('from many places', $unknown);
        self::assertNull($known);
    }

    /** A wrong answer from a known browser counts in that browser's own bucket, as at the sign-in. */
    public function testAKnownBrowsersWrongPasswordCountsInItsOwnBucket(): void
    {
        $refusal = $this->check()->refusal($this->knownRequest(['current_password' => 'not-it']), self::MISSING);

        self::assertSame('The current password is wrong.', $refusal);
        self::assertCount(1, $this->failedBuckets);
        self::assertStringStartsWith(LoginRateLimiter::BROWSER_PREFIX, $this->failedBuckets[0]);
    }

    /** @return array<string, array{0: string}> */
    public static function signInMethods(): array
    {
        return ['basic' => ['basic'], 'forms' => ['forms']];
    }

    /** While sign-in is off anyone the app answers can use it, so nothing is asked. */
    public function testNothingIsAskedWhileSignInIsOff(): void
    {
        $this->signInMethod = 'none';

        self::assertFalse($this->check()->applies());
        self::assertNull($this->check()->refusal(self::request([]), self::MISSING));
    }

    public function testNothingIsAskedWhileNoAccountExists(): void
    {
        $this->account = null;

        self::assertFalse($this->check()->applies());
        self::assertNull($this->check()->refusal(self::request([]), self::MISSING));
    }
}
