<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Auth\SessionDataDecoder;
use App\Auth\SessionLifetime;
use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry;
use App\Connections\Registry\SignIn\ConnectionSignInRegistry;
use App\Connections\Registry\SignIn\HeldSignIns;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Tasks\Housekeeping\SessionFileSweeper;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeKeyAtSaveSignIn;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A session file is judged by what it holds. A sign-in lasts as long as the sign-in settings
 * promise, and a session without one lasts the TTL.
 */
final class SessionFileSweeperTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int NOW = 1_800_000_000;
    private const int DAY = 86400;

    private string $sessions = '';

    private FakeKeyAtSaveSignIn $jellyfin;

    /** @var array<string, int> */
    private array $settings = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->jellyfin = new FakeKeyAtSaveSignIn();
        $root = $this->createTemporaryDirectory('sessionsweeper') . '/root';
        $this->sessions = $root . '/runtime/sessions';
        mkdir($this->sessions, 0777, true);
        putenv(AppDataRoot::ENV_VAR . '=' . $root);
        AppDataRoot::resetForTests();

        $this->settings = [
            'security.session_idle_minutes' => 0,
            'security.session_max_age_days' => 0,
            'security.remember_me_days'     => 30,
        ];
    }

    protected function tearDown(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    public function testASessionWithoutASignInLastsTheTtl(): void
    {
        $fresh = $this->write('a', $this->anonymous(), 6 * self::DAY);
        $stale = $this->write('b', $this->anonymous(), 8 * self::DAY);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertFileExists($fresh);
        self::assertFileDoesNotExist($stale);
    }

    /** "Remember me" promised 30 days, so a week of silence does not end it. */
    public function testARememberedSignInOutlivesTheTtlUntilItsDeadline(): void
    {
        $remembered = $this->write('a', $this->signedIn([SessionLifetime::KEY_EXPIRES_AT => self::NOW + self::DAY]), 20 * self::DAY);
        $expired = $this->write('b', $this->signedIn([SessionLifetime::KEY_EXPIRES_AT => self::NOW - 1]), 20 * self::DAY);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertFileExists($remembered);
        self::assertFileDoesNotExist($expired);
    }

    public function testASignInPastItsIdleDeadlineGoes(): void
    {
        $this->settings['security.session_idle_minutes'] = 60;
        $idle = $this->write('a', $this->signedIn([SessionLifetime::KEY_LAST_SEEN => self::NOW - 8 * self::DAY]), 8 * self::DAY);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertFileDoesNotExist($idle);
    }

    public function testASignInPastItsMaxAgeGoesEvenWhenRemembered(): void
    {
        $this->settings['security.session_max_age_days'] = 7;
        $session = $this->signedIn([
            SessionLifetime::KEY_STARTED_AT => self::NOW - 10 * self::DAY,
            SessionLifetime::KEY_EXPIRES_AT => self::NOW + 20 * self::DAY,
        ]);
        $old = $this->write('a', $session, 8 * self::DAY);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertFileDoesNotExist($old);
    }

    /** No setting ends it, so the file lasts as long as the longest sign-in the app offers. */
    public function testASignInWithNoDeadlineLastsTheRememberMeDays(): void
    {
        $kept = $this->write('a', $this->signedIn([]), 29 * self::DAY);
        $gone = $this->write('b', $this->signedIn([]), 31 * self::DAY);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertFileExists($kept);
        self::assertFileDoesNotExist($gone);
    }

    /** A remember-me setting shorter than the TTL never shortens the TTL. */
    public function testTheTtlIsTheFloorForASignInWithNoDeadline(): void
    {
        $this->settings['security.remember_me_days'] = 1;
        $kept = $this->write('a', $this->signedIn([]), 6 * self::DAY);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertFileExists($kept);
    }

    /** A deadline that has passed does not take a file that was used within the TTL. */
    public function testARecentlyUsedFileIsKeptWhateverItHolds(): void
    {
        $recent = $this->write('a', $this->signedIn([SessionLifetime::KEY_EXPIRES_AT => self::NOW - self::DAY]), self::DAY);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertFileExists($recent);
    }

    /** A fault reading the file keeps the session rather than signing someone out. */
    public function testAFileItCannotReadIsKeptLikeASignIn(): void
    {
        $kept = $this->write('a', 'not session data', 20 * self::DAY);
        $gone = $this->write('b', 'not session data', 31 * self::DAY);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertFileExists($kept);
        self::assertFileDoesNotExist($gone);
    }

    public function testTheReportCountsWhatItKept(): void
    {
        $this->write('a', $this->signedIn([]), 20 * self::DAY);
        $this->write('b', $this->anonymous(), 20 * self::DAY);

        $result = $this->sweep();

        self::assertTrue($result->isSuccess());
        self::assertSame('Deleted 1 expired session file(s); 1 still active.', $result->getMessage());
    }

    /**
     * A browser that never came back left sign-ins of the connection dialog behind. The sweep ends
     * those whose time is up, leaves the file and its time alone, and keeps the rest of the session.
     */
    public function testAKeptFilesExpiredConnectionSignInsAreEndedAndTakenOut(): void
    {
        $path = $this->write('a', $this->signedIn([]) . $this->held(-60, 'expired') . 'plain|s:5:"value";', 2 * self::DAY);
        $fresh = $this->write('b', $this->anonymous() . $this->held(600, 'fresh'), 60);
        $before = (string) file_get_contents($fresh);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertSame([['session-expired'], ['secret-expired']], [$this->jellyfin->signedOut, array_column($this->jellyfin->abandoned, 'secret')]);
        clearstatcache();
        $kept = (string) file_get_contents($path);
        self::assertStringNotContainsString('session-expired', $kept);
        self::assertStringNotContainsString('secret-expired', $kept);
        $decoded = SessionDataDecoder::decode($kept);
        self::assertTrue($decoded->isSuccess(), $decoded->getMessage());
        self::assertSame(['value', 1, []], [$decoded->getValue()['plain'] ?? null, $decoded->getValue()[SessionLifetime::KEY_USER_ID] ?? null, $decoded->getValue()['connection_key_grants'] ?? null]);
        self::assertSame(self::NOW - 2 * self::DAY, filemtime($path));
        self::assertSame($before, file_get_contents($fresh));

        self::assertTrue($this->sweep()->isSuccess());
        self::assertCount(1, $this->jellyfin->signedOut, 'a second sweep has nothing to end');
    }

    /** A file that goes takes its sign-ins with it, expired or not. */
    public function testADeletedFilesConnectionSignInsAreEnded(): void
    {
        $path = $this->write('a', $this->anonymous() . $this->held(600, 'left'), 8 * self::DAY);

        self::assertTrue($this->sweep()->isSuccess());

        self::assertFileDoesNotExist($path);
        self::assertSame([['session-left'], ['secret-left']], [$this->jellyfin->signedOut, array_column($this->jellyfin->abandoned, 'secret')]);
    }

    /** A file a request holds locked is left whole, and its sign-ins wait for that browser's next page load. */
    public function testAFileInUseIsLeftAlone(): void
    {
        $path = $this->write('a', $this->signedIn([]) . $this->held(-60, 'busy'), 2 * self::DAY);
        $handle = fopen($path, 'r+b');
        self::assertNotFalse($handle);
        self::assertTrue(flock($handle, LOCK_EX));

        $result = $this->sweep();
        flock($handle, LOCK_UN);
        fclose($handle);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $this->jellyfin->signedOut);
        self::assertStringContainsString('session-busy', (string) file_get_contents($path));
    }

    /** A grant that holds a Jellyfin session and a sign-in that waits for approval, as the session file stores them. */
    private function held(int $expiresIn, string $name): string
    {
        $grants = ['g' => [
            'type' => 'jellyfin', 'targets' => ["192.168.1.30\0" . '8096'], 'key' => 'session-' . $name, 'sign_in' => 'qc',
            'held' => ['base_url' => 'http://192.168.1.30:8096', 'web_url' => '', 'client_id' => 'c', 'product' => 'Tabularr', 'version' => '', 'password' => false],
            'expires' => self::NOW + $expiresIn,
        ]];
        $waiting = ['w' => [
            'type' => 'jellyfin', 'base_url' => 'http://192.168.1.30:8096', 'web_url' => '', 'client_id' => 'c',
            'state' => ['base_path' => '', 'secret' => 'secret-' . $name], 'expires' => self::NOW + $expiresIn,
        ]];

        return 'connection_key_grants|' . serialize($grants) . 'connection_sign_ins|' . serialize($waiting);
    }

    private function heldSignIns(LoggerInterface $logger): HeldSignIns
    {
        return new HeldSignIns(new ConnectionSignInRegistry(['jellyfin' => $this->jellyfin]), new ConnectionPasswordSignInRegistry([]), new ResultHandler($logger), $logger);
    }

    /** @return \App\Core\Models\Result<int> */
    private function sweep(): \App\Core\Models\Result
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnCallback(
            fn(string $key): int => $this->settings[$key] ?? SettingsRegistry::defaultInt($key),
        );
        $logger = self::createStub(LoggerInterface::class);

        return (new SessionFileSweeper($logger, $config, new ResultHandler($logger), $this->heldSignIns($logger), static fn(): int => self::NOW))->run();
    }

    private function anonymous(): string
    {
        return '_csrf_token|s:64:"' . str_repeat('c', 64) . '";';
    }

    /** @param array<string, int> $stamps */
    private function signedIn(array $stamps): string
    {
        $data = $this->anonymous() . SessionLifetime::KEY_USER_ID . '|i:1;' . SessionLifetime::KEY_GENERATION . '|i:1;';
        foreach ($stamps as $key => $value) {
            $data .= $key . '|i:' . $value . ';';
        }

        return $data;
    }

    private function write(string $id, string $data, int $ageSeconds): string
    {
        $path = $this->sessions . '/sess_' . str_repeat($id, 32);
        file_put_contents($path, $data);
        touch($path, self::NOW - $ageSeconds);

        return $path;
    }
}
