<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Registry\ConnectionTarget;
use App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry;
use App\Connections\Registry\SignIn\ConnectionSignInRegistry;
use App\Connections\Registry\SignIn\HeldSignIns;
use App\Connections\Registry\SignIn\SignInRequest;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Web\Services\ConnectionSignInSessions;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeDeviceSignIn;
use Tests\Support\Connections\FakeKeyAtSaveSignIn;
use Tests\Support\Connections\FakePasswordSignIn;
use Tests\Support\Logging\SpyLogger;

/** A sign-in and the key it grants live in the session, and a key goes only where it was granted. */
final class ConnectionSignInSessionsTest extends TestCase
{
    private const int NOW = 1_800_000_000;

    /** @var array<array-key, mixed> */
    private array $session = [];

    private FakeKeyAtSaveSignIn $jellyfin;

    private FakePasswordSignIn $password;

    private FakeDeviceSignIn $plex;

    protected function setUp(): void
    {
        $this->session = $_SESSION ?? [];
        $_SESSION = [];
        $this->jellyfin = new FakeKeyAtSaveSignIn();
        $this->password = new FakePasswordSignIn();
        $this->plex = new FakeDeviceSignIn();
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->session;
    }

    public function testASignInIsKeptUntilItExpiresOrCloses(): void
    {
        $sessions = $this->sessions();
        $id = $sessions->open('plex', '', '', 'client-1', ['pin' => '42'], self::NOW + 60);

        self::assertSame(
            ['type' => 'plex', 'base_url' => '', 'web_url' => '', 'client_id' => 'client-1', 'state' => ['pin' => '42']],
            $sessions->signIn($id, self::NOW + 59),
        );
        self::assertNull($sessions->signIn($id, self::NOW + 60));

        $other = $sessions->open('plex', '', '', 'client-2', ['pin' => '43'], self::NOW + 60);
        $sessions->close($other);
        self::assertNull($sessions->signIn($other, self::NOW));
    }

    public function testAGrantReleasesItsKeyOnlyForItsTypeAndAddresses(): void
    {
        $sessions = $this->sessions();
        $local = ConnectionTarget::of(['address' => '192.168.1.10', 'port' => 32400, 'ssl' => false, 'base_url' => '']);
        $grant = $sessions->grant('plex', [$local], 'server-token', self::NOW);

        self::assertSame('server-token', $sessions->grantedKey($grant, 'plex', ConnectionTarget::of(['address' => '192.168.1.10', 'port' => '32400', 'ssl' => '0']), self::NOW));
        self::assertNull($sessions->grantedKey($grant, 'plex', ConnectionTarget::of(['address' => 'evil.example', 'port' => 32400]), self::NOW));
        self::assertNull($sessions->grantedKey($grant, 'jellyfin', $local, self::NOW));
        self::assertNull($sessions->grantedKey('no-such-grant', 'plex', $local, self::NOW));
        self::assertNull($sessions->grantedKey($grant, 'plex', $local, self::NOW + ConnectionSignInSessions::GRANT_LIFETIME_SECONDS));
    }

    /** A save stores one server's key, and the keys of the servers the same sign-in reached go with its grant. */
    public function testForgettingAGrantDropsTheOtherGrantsOfItsSignIn(): void
    {
        $sessions = $this->sessions();
        $chosen = $sessions->grant('plex', ['a'], 'token-a', self::NOW, 'sign-in-1');
        $sibling = $sessions->grant('plex', ['b'], 'token-b', self::NOW, 'sign-in-1');
        $other = $sessions->grant('plex', ['c'], 'token-c', self::NOW, 'sign-in-2');
        $alone = $sessions->grant('plex', ['d'], 'token-d', self::NOW);

        $sessions->forgetGrant($chosen);

        self::assertSame(
            [null, null, 'token-c', 'token-d'],
            [
                $sessions->grantedKey($chosen, 'plex', 'a', self::NOW),
                $sessions->grantedKey($sibling, 'plex', 'b', self::NOW),
                $sessions->grantedKey($other, 'plex', 'c', self::NOW),
                $sessions->grantedKey($alone, 'plex', 'd', self::NOW),
            ],
        );

        $sessions->forgetGrant($alone);
        self::assertSame('token-c', $sessions->grantedKey($other, 'plex', 'c', self::NOW));
    }

    /** A cancel that waited for the sign-in's finish drops the grants that finish made. */
    public function testForgettingASignInDropsTheGrantsItsFinishLeft(): void
    {
        $sessions = $this->sessions();
        $signIn = $sessions->open('jellyfin', '', '', 'client-1', ['secret' => 's'], self::NOW + 60);
        $sessions->close($signIn);
        $request = new SignInRequest('jellyfin', 'http://192.168.1.30:8096', '', '', 'client-1', 'Tabularr', '0.1.0');
        $sessions->grant('jellyfin', ['a'], 'session-1', self::NOW, $signIn, $request);
        $other = $sessions->grant('plex', ['b'], 'token-b', self::NOW, 'sign-in-2');

        $sessions->forgetSignIn('');
        self::assertSame([], $this->jellyfin->signedOut);
        $sessions->forgetSignIn($signIn);

        self::assertSame([['session-1'], 'token-b'], [$this->jellyfin->signedOut, $sessions->grantedKey($other, 'plex', 'b', self::NOW)]);
    }

    /** Signing out of the app signs out every held sign-in and leaves no key in the session. */
    public function testReleasingEverythingSignsOutEachHeldSession(): void
    {
        $sessions = $this->sessions();
        $request = new SignInRequest('jellyfin', 'http://192.168.1.30:8096', '', '', 'client-1', 'Tabularr', '0.1.0');
        $sessions->open('plex', '', '', 'client-2', ['pin' => '42'], self::NOW + 60);
        $sessions->grant('jellyfin', ['a'], 'session-1', self::NOW, 'sign-in-1', $request);
        $sessions->grant('jellyfin', ['a'], 'session-2', self::NOW, '', $request, true);
        $sessions->grant('plex', ['b'], 'token-b', self::NOW);

        $sessions->releaseAll();

        self::assertSame([['session-1'], ['session-2'], []], [$this->jellyfin->signedOut, $this->password->signedOut, $_SESSION]);
    }

    public function testASessionKeepsOnlyTheNewestFewOfEach(): void
    {
        $sessions = $this->sessions();
        $first = $sessions->grant('plex', ['t'], 'k0', self::NOW);
        for ($i = 1; $i <= 8; $i++) {
            $sessions->grant('plex', ['t'], 'k' . $i, self::NOW);
        }

        self::assertNull($sessions->grantedKey($first, 'plex', 't', self::NOW));
        $grants = $_SESSION['connection_key_grants'] ?? null;
        self::assertIsArray($grants);
        self::assertCount(8, $grants);
    }

    /** A Plex account with more servers than a session keeps loses none of them, because one sign-in is one entry. */
    public function testTheGrantsOfOneSignInCountAsOneEntry(): void
    {
        $sessions = $this->sessions();
        $grants = [];
        for ($i = 0; $i < 12; $i++) {
            $grants[] = $sessions->grant('plex', ['t' . $i], 'token-' . $i, self::NOW, 'account');
        }

        foreach ($grants as $i => $grant) {
            self::assertSame('token-' . $i, $sessions->grantedKey($grant, 'plex', 't' . $i, self::NOW), 'grant ' . $i);
        }
    }

    /** Eviction takes the oldest sign-in whole, never one server of a sign-in that stays. */
    public function testEvictionDropsTheOldestSignInWithAllItsGrants(): void
    {
        $sessions = $this->sessions();
        $oldest = [
            $sessions->grant('plex', ['a'], 'token-a', self::NOW, 'first'),
            $sessions->grant('plex', ['b'], 'token-b', self::NOW, 'first'),
        ];
        $second = $sessions->grant('plex', ['c'], 'token-c', self::NOW, 'second');
        for ($i = 0; $i < 6; $i++) {
            $sessions->grant('plex', ['n' . $i], 'token-n' . $i, self::NOW, 'later-' . $i);
        }
        $keys = fn(): array => [
            $sessions->grantedKey($oldest[0], 'plex', 'a', self::NOW),
            $sessions->grantedKey($oldest[1], 'plex', 'b', self::NOW),
            $sessions->grantedKey($second, 'plex', 'c', self::NOW),
        ];

        self::assertSame(['token-a', 'token-b', 'token-c'], $keys());

        $sessions->grant('plex', ['n'], 'token-n', self::NOW, 'latest');

        self::assertSame([null, null, 'token-c'], $keys());
    }

    /** The Connections page drops what expired without reading any of it. */
    public function testPruneDropsEveryExpiredSignInAndGrant(): void
    {
        $sessions = $this->sessions();
        $sessions->open('plex', '', '', 'client-1', ['pin' => '42'], self::NOW + 60);
        $sessions->grant('plex', ['t'], 'old-token', self::NOW);
        $kept = $sessions->open('plex', '', '', 'client-2', ['pin' => '43'], self::NOW + 7200);
        $fresh = $sessions->grant('plex', ['t'], 'fresh-token', self::NOW + 3000);

        self::end($sessions->prune(self::NOW + ConnectionSignInSessions::GRANT_LIFETIME_SECONDS));

        self::assertSame([$kept], array_keys(self::stored('connection_sign_ins')));
        self::assertSame([$fresh], array_keys(self::stored('connection_key_grants')));
        self::assertStringNotContainsString('old-token', serialize($_SESSION));
    }

    /** A held sign-in has no key to reveal or save until the save creates one, and a Test sends its session. */
    public function testAHeldSignInIsNoKeyUntilTheSaveCreatesOne(): void
    {
        $sessions = $this->sessions();
        $grant = $sessions->grant('jellyfin', ['t'], 'session-1', self::NOW, 'qc', self::request());

        self::assertNull($sessions->grantedKey($grant, 'jellyfin', 't', self::NOW));
        self::assertSame('session-1', $sessions->testKey($grant, 'jellyfin', 't', self::NOW));
        self::assertTrue($sessions->holdsSignIn($grant, 'jellyfin', 't', self::NOW));
        self::assertFalse($sessions->holdsSignIn($grant, 'jellyfin', 'elsewhere', self::NOW));
        self::assertNull($sessions->testKey($grant, 'jellyfin', 'elsewhere', self::NOW));

        $created = $sessions->createKey($grant, 'jellyfin', 't', self::NOW);
        self::assertTrue($created->isSuccess());
        self::assertSame(['key-1-of-session-1'], $this->jellyfin->keys);
        self::assertEquals(self::request(), $this->jellyfin->createdFor[0]);
        self::assertTrue($sessions->createKey($grant, 'jellyfin', 'elsewhere', self::NOW)->isFailure());

        $sessions->deleteKey($grant, $created->getValue());
        self::assertSame([], $this->jellyfin->keys);
        self::assertSame([], $this->jellyfin->signedOut);
    }

    /** A password sign-in's grant creates, deletes, and signs out through that sign-in, for Emby too. */
    public function testAPasswordGrantGoesThroughItsOwnSignIn(): void
    {
        $sessions = $this->sessions();
        $jellyfin = $sessions->grant('jellyfin', ['t'], 'session-p', self::NOW, '', self::request(), true);
        $emby = $sessions->grant('emby', ['e'], 'session-e', self::NOW, '', self::request(), true);

        self::assertSame([null, 'session-e'], [$sessions->grantedKey($emby, 'emby', 'e', self::NOW), $sessions->testKey($emby, 'emby', 'e', self::NOW)]);
        $created = $sessions->createKey($jellyfin, 'jellyfin', 't', self::NOW);
        self::assertSame([true, ['key-1-of-session-p'], []], [$created->isSuccess(), $this->password->keys, $this->jellyfin->keys]);
        self::assertTrue($sessions->createKey($emby, 'emby', 'e', self::NOW)->isSuccess());

        $sessions->deleteKey($jellyfin, $created->getValue());
        $sessions->forgetGrant($jellyfin);
        $sessions->forgetGrant($emby);

        self::assertSame([['key-2-of-session-e'], ['session-p', 'session-e'], []], [$this->password->keys, $this->password->signedOut, $this->jellyfin->signedOut]);
    }

    /** Every way a held sign-in leaves the session signs it out of the service. */
    public function testAHeldSignInIsSignedOutWhenItsGrantGoes(): void
    {
        $sessions = $this->sessions();
        $saved = $sessions->grant('jellyfin', ['t'], 'session-saved', self::NOW, 'qc-1', self::request());
        $sessions->grant('jellyfin', ['t'], 'session-expired', self::NOW - 3000, 'qc-2', self::request());
        $sessions->grant('jellyfin', ['t'], 'session-evicted', self::NOW, 'qc-3', self::request());
        for ($i = 0; $i < 5; $i++) {
            $sessions->grant('plex', ['p'], 'token-' . $i, self::NOW, 'plex-' . $i);
        }
        self::assertSame([], $this->jellyfin->signedOut);

        $sessions->forgetGrant($saved);
        self::end($sessions->prune(self::NOW + 1000));
        for ($i = 0; $i < 3; $i++) {
            $sessions->grant('plex', ['p'], 'token-later-' . $i, self::NOW + 1000, 'plex-later-' . $i);
        }

        self::assertSame(['session-saved', 'session-expired', 'session-evicted'], $this->jellyfin->signedOut);
        self::assertSame([], $this->jellyfin->keys);
    }

    /**
     * A sign-in dropped before it finished is abandoned on the service, which opened its session
     * when the user approved it: on a cancel, on expiry, and on eviction.
     */
    public function testAWaitingSignInIsAbandonedWhenItGoesUnfinished(): void
    {
        $sessions = $this->sessions();
        $open = fn(string $secret, int $lasts): string => $sessions->open('jellyfin', 'http://192.168.1.30:8096', '', 'client-' . $secret, ['base_path' => '/jf', 'secret' => $secret], self::NOW + $lasts);
        $finished = $open('finished', 600);
        $canceled = $open('canceled', 600);
        $open('expired', 600);
        $open('evicted', 2000);
        $sessions->close($finished);
        self::assertSame([], $this->jellyfin->abandoned);

        $sessions->forgetSignIn($canceled);
        self::end($sessions->prune(self::NOW + 600));
        for ($i = 0; $i < 8; $i++) {
            $sessions->open('plex', '', '', 'client-p' . $i, ['pin' => (string) $i], self::NOW + 2000);
        }

        self::assertSame(['canceled', 'expired', 'evicted'], array_column($this->jellyfin->abandoned, 'secret'));
        self::assertSame('client-canceled', $this->jellyfin->abandonedFor[0]->clientId);
        self::assertSame('http://192.168.1.30:8096', $this->jellyfin->abandonedFor[0]->baseUrl);
    }

    /** A server that does not answer takes seconds to give up on, so nothing waits for it in the request. */
    public function testWhatExpiredLeavesTheSessionBeforeItIsEndedOnTheService(): void
    {
        $sessions = $this->sessions();
        $sessions->open('jellyfin', 'http://192.168.1.30:8096', '', 'client-1', ['secret' => 'waiting'], self::NOW + 60);
        $grant = $sessions->grant('jellyfin', ['t'], 'session-1', self::NOW - 3000, 'qc', self::request());

        self::assertNull($sessions->testKey($grant, 'jellyfin', 't', self::NOW + 600), 'an expired grant releases nothing');
        $sessions->grant('plex', ['p'], 'token', self::NOW + 600);
        self::assertSame([[], []], [$this->jellyfin->signedOut, $this->jellyfin->abandoned]);

        $end = $sessions->prune(self::NOW + 600);

        self::assertNotNull($end);
        self::assertSame([], self::stored('connection_sign_ins'));
        self::assertStringNotContainsString('session-1', serialize($_SESSION));
        self::assertSame([[], []], [$this->jellyfin->signedOut, $this->jellyfin->abandoned]);
        self::assertNull($sessions->prune(self::NOW + 600), 'the next request has nothing to end');

        $end();
        self::assertSame([['session-1'], ['waiting']], [$this->jellyfin->signedOut, array_column($this->jellyfin->abandoned, 'secret')]);
    }

    public function testAnEndedSessionsSignInsLeaveItBeforeTheyAreEnded(): void
    {
        $sessions = $this->sessions();
        $sessions->grant('jellyfin', ['t'], 'session-1', self::NOW, 'qc', self::request());

        $end = $sessions->dropAll();

        self::assertNotNull($end);
        self::assertSame([[], []], [$_SESSION, $this->jellyfin->signedOut]);
        $end();
        self::assertSame(['session-1'], $this->jellyfin->signedOut);
        self::assertNull($this->sessions()->dropAll(), 'a session that holds none leaves nothing to do');
    }

    /** A cancel of a sign-in whose Continue was still on its way drops the grant that Continue left. */
    public function testAbandoningASignInEndsTheGrantsItLeft(): void
    {
        $sessions = $this->sessions();
        $sessions->grant('jellyfin', ['t'], 'session-late', self::NOW, 'qc-1', self::request());
        $kept = $sessions->grant('jellyfin', ['t'], 'session-kept', self::NOW, 'qc-2', self::request());
        $alone = $sessions->grant('jellyfin', ['t'], 'session-alone', self::NOW, '', self::request(), true);

        $sessions->forgetSignIn('qc-1');
        $sessions->forgetSignIn('');

        self::assertSame(['session-late'], $this->jellyfin->signedOut);
        self::assertSame([], $this->password->signedOut);
        self::assertSame([$kept, $alone], array_keys(self::stored('connection_key_grants')));
    }

    /** Signing out of the app ends every sign-in the browser held, waiting or finished. */
    public function testForgettingEverythingEndsEverySignIn(): void
    {
        $sessions = $this->sessions();
        $sessions->open('jellyfin', 'http://192.168.1.30:8096', '', 'client-1', ['secret' => 'waiting'], self::NOW + 600);
        $sessions->grant('jellyfin', ['t'], 'session-1', self::NOW, 'qc', self::request());
        $sessions->grant('emby', ['t'], 'session-2', self::NOW, '', self::request(), true);
        $sessions->grant('plex', ['t'], 'token', self::NOW, 'plex');

        $sessions->releaseAll();

        self::assertSame(['waiting'], array_column($this->jellyfin->abandoned, 'secret'));
        self::assertSame([['session-1'], ['session-2']], [$this->jellyfin->signedOut, $this->password->signedOut]);
        self::assertSame([[], []], [self::stored('connection_sign_ins'), self::stored('connection_key_grants')]);
    }

    /** Runs the work a request leaves for after its response. */
    private static function end(?\Closure $work): void
    {
        self::assertNotNull($work);
        $work();
    }

    /**
     * The device a Plex sign-in registered on plex.tv goes when no save stores the sign-in: on a
     * cancel, on expiry, on eviction, and when the browser's session ends. The grants of one
     * sign-in share its device, which is removed once, and a save keeps it, because the stored
     * connection records it.
     */
    public function testTheDeviceOfASignInNoSaveStoresIsRemoved(): void
    {
        $sessions = $this->sessions();
        $grant = fn(string $device, string $signIn, int $at): string => $sessions->grant('plex', ['p'], 'server-token', $at, $signIn, deviceOf: self::device($device), deviceSession: 'account-' . $device);
        $this->plex->devices = ['phone', 'saved', 'canceled', 'expired', 'evicted', 'ended'];
        $saved = $grant('saved', 'pin-saved', self::NOW);
        $grant('saved', 'pin-saved', self::NOW);
        $canceled = $grant('canceled', 'pin-canceled', self::NOW);
        $grant('canceled', 'pin-canceled', self::NOW);
        $grant('expired', 'pin-expired', self::NOW - 3000);
        $grant('evicted', 'pin-evicted', self::NOW);

        $sessions->forgetGrant($saved, saved: true);
        $sessions->forgetGrant($canceled);
        self::end($sessions->prune(self::NOW + 1000));
        for ($i = 0; $i < 7; $i++) {
            $sessions->grant('jellyfin', ['t'], 'key-' . $i, self::NOW + 1000, 'jf-' . $i);
        }
        $grant('ended', 'pin-ended', self::NOW + 1000);
        self::end($sessions->dropAll());

        self::assertSame([['canceled', 'account-canceled'], ['expired', 'account-expired'], ['evicted', 'account-evicted'], ['ended', 'account-ended']], $this->plex->removed);
        self::assertSame(['phone', 'saved'], $this->plex->devices);
    }

    /** A Plex sign-in canceled after the person approved it, but before Continue, removes the device the approval registered. */
    public function testAnApprovedSignInThatNobodyFinishedRemovesItsDevice(): void
    {
        $sessions = $this->sessions();
        $this->plex->devices = ['phone', 'client-approved'];
        $approved = $sessions->open('plex', '', '', 'client-approved', ['pin' => '7'], self::NOW + 600);

        $sessions->forgetSignIn($approved);

        self::assertSame([['client-approved', 'account-session']], $this->plex->removed);
        self::assertSame(['phone'], $this->plex->devices);
    }

    /** A device plex.tv does not remove is named on the Events page with where to remove it by hand. */
    public function testADeviceThatStaysSaysWhereToRemoveIt(): void
    {
        $log = new SpyLogger();
        $sessions = $this->sessions($log);
        $this->plex->devices = ['canceled'];
        $this->plex->removeFails = true;

        $sessions->forgetGrant($sessions->grant('plex', ['p'], 'server-token', self::NOW, 'pin', deviceOf: self::device('canceled'), deviceSession: 'account'));

        $warnings = array_values(array_filter($log->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning));
        self::assertSame(
            ['A device named Tabularr that a Plex sign-in registered is still listed in the Plex account, because no connection saved that sign-in and the account did not remove the device. To remove it yourself, '
                . (new FakeDeviceSignIn())->removalSteps(saved: false) . '. | cause: plex.tv did not remove the device and answered HTTP 503.'],
            array_map(static fn(array $entry): mixed => $entry['message'], $warnings),
        );
        self::assertSame(['canceled'], $this->plex->devices);
    }

    /** The earlier key goes with the session the new sign-in holds, and a grant that has gone deletes nothing. */
    public function testTheEarlierKeyIsDeletedWithTheSessionOfTheNewSignIn(): void
    {
        $sessions = $this->sessions();
        $target = ConnectionTarget::of(['address' => '192.168.1.30', 'port' => 8096, 'ssl' => false, 'base_url' => '']);
        $grant = $sessions->grant('jellyfin', [$target], 'session-1', self::NOW, 'qc', self::request());
        $this->jellyfin->keys = ['key-old'];

        self::assertTrue($sessions->deleteEarlierKey($grant, 'key-old')->isSuccess());
        self::assertSame([[], ['key-old']], [$this->jellyfin->keys, $this->jellyfin->deleted]);
        self::assertTrue($sessions->deleteEarlierKey('no-such-grant', 'key-other')->isFailure());

        $this->jellyfin->deleteFails = true;
        self::assertTrue($sessions->deleteEarlierKey($grant, 'key-other')->isFailure());
    }

    /** A refused save whose key the server keeps says on the Events page where to delete it. */
    public function testARefusedSaveWhoseKeyTheServerKeepsSaysWhereToDeleteIt(): void
    {
        $log = new SpyLogger();
        $sessions = $this->sessions($log);
        $target = ConnectionTarget::of(['address' => '192.168.1.30', 'port' => 8096, 'ssl' => false, 'base_url' => '']);
        $grant = $sessions->grant('jellyfin', [$target], 'session-1', self::NOW, 'qc', self::request());
        $this->jellyfin->deleteFails = true;

        $sessions->deleteKey($grant, 'key-new');

        $warnings = array_values(array_filter($log->entries, static fn(array $entry): bool => $entry['level'] === LogLevel::Warning));
        self::assertSame(
            ["The key that Tabularr created for a save that was refused is still in Jellyfin's list of API keys. Delete the newest key named Tabularr under " . SettingsPath::of('Dashboard', 'API Keys') . " in Jellyfin."
                . ' | cause: Jellyfin did not delete the API key and answered HTTP 500.'],
            array_map(static fn(array $entry): mixed => $entry['message'], $warnings),
        );
    }

    private function sessions(?SpyLogger $log = null): ConnectionSignInSessions
    {
        return new ConnectionSignInSessions(
            new HeldSignIns(
                new ConnectionSignInRegistry(['jellyfin' => $this->jellyfin, 'plex' => $this->plex]),
                new ConnectionPasswordSignInRegistry(['jellyfin' => $this->password, 'emby' => $this->password]),
                new ResultHandler($log ?? self::createStub(LoggerInterface::class)),
                $log ?? self::createStub(LoggerInterface::class),
            ),
            new ResultHandler($log ?? self::createStub(LoggerInterface::class)),
        );
    }

    private static function device(string $clientId): SignInRequest
    {
        return new SignInRequest('plex', '', '', '', $clientId, 'Tabularr', '0.1.0');
    }

    private static function request(): SignInRequest
    {
        return new SignInRequest('jellyfin', 'http://192.168.1.30:8096', '', '', 'client-1', 'Tabularr', '0.1.0');
    }

    /** @return array<array-key, mixed> */
    private static function stored(string $kind): array
    {
        $entries = $_SESSION[$kind] ?? [];
        self::assertIsArray($entries);

        return $entries;
    }
}
