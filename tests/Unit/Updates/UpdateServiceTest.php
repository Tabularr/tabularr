<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\AppVersion;
use App\Core\Http\HttpClient;
use App\Core\Lifecycle\InstallShape;
use App\Core\Models\FailureCause;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\ReleaseFile;
use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationEvent;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationTargetRepository;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\UpdateAvailability;
use App\Updates\UpdateCheckState;
use App\Updates\UpdateFeed;
use App\Updates\UpdateFeedHealthCheck;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateInstaller;
use App\Updates\UpdateManifestParser;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Updates\UpdateSigningKeys;
use App\Updates\UpdateStateRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Updates\ThrowawaySigningKey;

/**
 * The whole check chain, exercised end to end apart from the socket.
 *
 * The feed client, the parser and the service are all REAL here. Only {@see HttpClient}
 * (the socket) and the settings/state stores are stood in for. That is deliberate: nearly
 * every way this feature can be wrong lives in the seams between those pieces (a document
 * that parses but names an unknown channel, a check that fails and erases what the last
 * good one found, a version that is equal rather than newer), and a test that mocked
 * `UpdateFeed` would assert only that `UpdateService` calls a method.
 *
 * The one thing it cannot cover is the transport, and the transport is where the security
 * of this feature lives. TLS on the manifest fetch, the hash on the artifact. Those are
 * `HttpClient`'s and {@see UpdateInstaller}'s to keep; here the feed's own HTTPS refusal is
 * asserted directly, since it is the check that stops a plaintext feed choosing both the
 * installer URL and the hash it is verified against.
 */
#[AllowMockObjectsWithoutExpectations]
final class UpdateServiceTest extends TestCase
{
    /** @var MockObject&HttpClient */
    private HttpClient $httpClient;
    /** @var Stub&Config */
    private Config $config;
    /** @var Stub&AppSettingsRepository */
    private AppSettingsRepository $appSettings;
    /** @var Stub&UpdateInstaller */
    private UpdateInstaller $installer;

    /** In-memory stand-in for the `app_settings` rows the state repository reads and writes. */
    /** @var array<string, string> */
    private array $rows = [];

    /** @var array<array-key, mixed> */
    private array $requestedHeaders = [];

    /** @var list<string> Rows whose write fails. */
    private array $unwritable = [];

    /** @var list<string> Rows whose read fails. */
    private array $unreadable = [];

    /** @var list<string> What another check writes to the record before this one's next write. */
    private array $overlapping = [];

    /** The second key this build trusts. */
    private ThrowawaySigningKey $spare;

    private string $feedUrl = 'https://example.test/updates.json';
    private string $pinnedChannel = '';
    private HostDistribution $host = HostDistribution::Windows;

    /**
 * The launcher's install-mode variable, restored between tests.
 *
 * Driven with `putenv()` rather than a seam, for the reason {@see InstallShape} records:
 * a PHP enum cannot carry a static override property, and `putenv()` sets exactly what
 * the production code reads. So these tests exercise the real path.
 */
    private string|false $originalInstallShape = false;

    /** The logger the service under test writes through, so a test can assert the level. */
    private SpyLogger $logger;

    private ThrowawaySigningKey $key;

    /** When the feed the host serves says it was signed. */
    private string $issued = '2026-12-01T10:00:00Z';

    protected function setUp(): void
    {
        parent::setUp();
        $this->key = new ThrowawaySigningKey();
        $this->spare = new ThrowawaySigningKey();

        $this->originalInstallShape = getenv(InstallShape::ENV);

        $this->httpClient = $this->createMock(HttpClient::class);
        $this->config = self::createStub(Config::class);
        $this->appSettings = self::createStub(AppSettingsRepository::class);
        $this->installer = self::createStub(UpdateInstaller::class);
        $this->rows = [];

        $this->config->method('fileSettingString')->willReturnCallback(
            fn(string $key): string => $key === 'updates.feed_url' ? $this->feedUrl : '',
        );
        $this->config->method('settingString')->willReturnCallback(
            fn(string $key): string => $key === 'updates.channel' ? $this->pinnedChannel : '',
        );

        // A tiny key-value store standing in for app_settings, so the round trip through
        // UpdateStateRepository is real: what check() writes is what status() reads back.
        $this->appSettings->method('upsertRaw')->willReturnCallback(
            function (string $key, string $value): Result {
                if (in_array($key, $this->unwritable, true)) {
                    return Result::databaseFailure('The database is read only.');
                }
                $this->rows[$key] = $value;

                return Result::success('stored');
            },
        );
        $this->appSettings->method('compareAndSetString')->willReturnCallback(
            function (string $key, string $expected, string $value): Result {
                if (in_array($key, $this->unwritable, true)) {
                    return Result::databaseFailure('The database is read only.');
                }
                if ($this->overlapping !== []) {
                    $this->rows[$key] = (string) array_shift($this->overlapping);
                }
                if (($this->rows[$key] ?? '') !== $expected) {
                    return Result::successWithBool(false);
                }
                $this->rows[$key] = $value;

                return Result::successWithBool(true);
            },
        );
        $this->appSettings->method('getByKey')->willReturnCallback(
            function (string $key): Result {
                if (in_array($key, $this->unreadable, true)) {
                    return Result::databaseFailure('The database cannot be read.');
                }
                /** @var array<string, string> $row */
                $row = array_key_exists($key, $this->rows) ? ['value' => $this->rows[$key]] : [];

                return Result::successWithArray($row);
            },
        );

        $this->installer->method('isSupportedOnThisPlatform')->willReturn(true);
        $this->logger = new SpyLogger();
    }

    protected function tearDown(): void
    {
        if (is_string($this->originalInstallShape)) {
            putenv(InstallShape::ENV . '=' . $this->originalInstallShape);
        } else {
            putenv(InstallShape::ENV);
        }

        parent::tearDown();
    }

    /**
 * The options the feed asked its transport for, captured by {@see respondWith()}.
 *
 * @var array<mixed, mixed>
 */
    private array $requestedOptions = [];

    /**
 * The feed body this run will "receive".
 *
 * Written into the sink rather than returned, because the feed reads through
 * `getToStream()`. The size cap has to be able to stop a bad URL mid-transfer instead
 * of after a megabyte is already in the heap. The double behaves the way cURL does, so
 * the stream handling in `UpdateFeed` is genuinely exercised rather than bypassed.
 */
    private function respondWith(string $body, bool $ok = true, int $status = 200, ?int $errno = null): void
    {
        // A failure with no status defaults to a refused connection, which is what the
        // `connection refused` text below says. A failure with a status had a transfer.
        $errno ??= !$ok && $status === 0 ? CURLE_COULDNT_CONNECT : CURLE_OK;
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            function (string $url, mixed $sink, mixed $headers, mixed $options) use ($body, $ok, $status, $errno): array {
                $this->requestedOptions = is_array($options) ? $options : [];
                $this->requestedHeaders = is_array($headers) ? $headers : [];
                self::assertIsResource($sink);
                fwrite($sink, $this->signed($body));

                return [
                    'ok'           => $ok,
                    'status'       => $status,
                    'body'         => '',
                    'error'        => $ok ? null : 'connection refused',
                    'errno'        => $errno,
                    'content_type' => 'application/json',
                ];
            },
        );
    }

    /** A release list as the host serves it, signed. Text that is no release list stays as it is. */
    private function signed(string $body): string
    {
        $list = json_decode($body, true);

        return is_array($list) && isset($list['schema']) ? ThrowawaySigningKey::feed($list, $this->issued, [$this->key]) : $body;
    }

    private function manifest(string $version, string $channel = 'beta'): string
    {
        return (string) json_encode([
            'schema'   => 1,
            'channels' => [
                $channel => [
                    'version'   => $version,
                    'released'  => '2026-09-01',
                    'notes_url' => 'https://example.test/notes',
                    'files'     => ['windows' => [
                        'url'    => 'https://example.test/setup.exe',
                        'sha256' => str_repeat('ab', 32),
                        'size'   => 47_185_920,
                    ]],
                ],
            ],
        ]);
    }

    private function service(?NotificationOutbox $outbox = null): UpdateService
    {
        $logger = $this->logger;
        $resultHandler = new ResultHandler($logger);
        $settings = new UpdateSettings($this->config);

        $state = new UpdateStateRepository($this->appSettings, $resultHandler);

        return new UpdateService(
            new UpdateFeed(
                $this->httpClient,
                new UpdateManifestParser(),
                new UpdateFeedVerifier(new UpdateSigningKeys([$this->key->public, $this->spare->public])),
                $state,
                $settings,
                $logger,
                $resultHandler,
            ),
            $state,
            $settings,
            $this->installer,
            $logger,
            $resultHandler,
            $outbox ?? new NotificationOutbox(self::createStub(NotificationTargetRepository::class)),
            new HostPackageManager($this->host, 'the host'),
        );
    }

    /**
     * A release is announced on the check that first records it, and not again while the
     * feed offers the same one or one older than the running build.
     */
    public function testANewerReleaseIsAnnouncedOnce(): void
    {
        $targets = self::createStub(NotificationTargetRepository::class);
        $targets->method('isWanted')->willReturn(true);
        $outbox = new NotificationOutbox($targets);
        $body = $this->manifest('999.0.0-beta');
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            function (string $url, mixed $sink) use (&$body): array {
                self::assertIsResource($sink);
                fwrite($sink, $this->signed($body));

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
            },
        );

        self::assertTrue($this->service($outbox)->check()->isSuccess());
        self::assertTrue($this->service($outbox)->check()->isSuccess());
        $body = $this->manifest('999.1.0-beta');
        self::assertTrue($this->service($outbox)->check()->isSuccess());
        $body = $this->manifest('0.0.1-beta');
        self::assertTrue($this->service($outbox)->check()->isSuccess());
        // Pressing Update can be the first to see a release.
        $body = $this->manifest('999.2.0-beta');
        self::assertTrue($this->service($outbox)->releaseToApply()->isSuccess());
        self::assertTrue($this->service($outbox)->check()->isSuccess());

        [$events] = $outbox->drain();
        self::assertSame(
            [['999.0.0-beta', 'beta', 'https://example.test/notes'], ['999.1.0-beta', 'beta', 'https://example.test/notes'], ['999.2.0-beta', 'beta', 'https://example.test/notes']],
            array_map(static fn(NotificationEvent $event): array => [$event->subject['latestVersion'], $event->subject['channel'], $event->subject['notesUrl']], $events),
        );
        self::assertSame(NotificationEventType::UpdateAvailable, $events[0]->type);
        self::assertSame(AppVersion::full(), $events[0]->subject['currentVersion']);
    }

    public function testAnUnconfiguredFeedIsNotAFailure(): void
    {
        // A source tree's state. It must not look like a fault, and it must not stamp a
        // "checked at" that would make the card claim an answer it does not have.
        $this->feedUrl = '';

        $service = $this->service();
        self::assertSame(UpdateAvailability::NotConfigured, $service->status()->state);

        $result = $service->check();
        self::assertTrue($result->isSuccess());
        self::assertSame([], $this->rows, 'Nothing should have been recorded.');
    }

    public function testAConfiguredFeedThatHasNeverBeenCheckedSaysSo(): void
    {
        self::assertSame(UpdateAvailability::NeverChecked, $this->service()->status()->state);
    }

    public function testANewerReleaseIsReportedAsAvailable(): void
    {
        $this->respondWith($this->manifest('999.0.0-beta'));

        $result = $this->service()->check();
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $status = $this->service()->status();
        self::assertSame(UpdateAvailability::Available, $status->state);
        self::assertSame('999.0.0-beta', $status->latestVersion);
        self::assertSame(AppVersion::full(), $status->currentVersion);
        self::assertSame('https://example.test/notes', $status->notesUrl);
        self::assertTrue($status->canApply, 'Windows, and something newer exists.');
        self::assertSame('', $status->refusal);
    }

    /** What Install Update does here is said before anyone chooses it, and only where it can be chosen. */
    public function testTheStatusSaysWhatInstallUpdateDoesWhereItCanBeChosen(): void
    {
        $this->installer->method('installSentence')->willReturn('Install Update downloads the installer.');
        $this->respondWith($this->manifest('999.0.0-beta'));
        self::assertFalse($this->service()->check()->isFailure());

        self::assertSame('Install Update downloads the installer.', $this->service()->status()->installSentence);
    }

    /** With nothing newer to install, nothing describes installing it. */
    public function testNoSentenceWhereThereIsNothingToInstall(): void
    {
        $this->installer->method('installSentence')->willReturn('Install Update downloads the installer.');
        $this->respondWith($this->manifest(AppVersion::full()));
        self::assertFalse($this->service()->check()->isFailure());

        self::assertSame('', $this->service()->status()->installSentence);
    }

    /** Why Setup did not install the last update is part of the answer the card renders. */
    public function testTheLastSetupRefusalIsPartOfTheStatus(): void
    {
        $this->installer->method('lastRefusal')->willReturn('Setup did not install the update. The data folder is a link.');
        $this->respondWith($this->manifest('999.0.0-beta'));
        self::assertFalse($this->service()->check()->isFailure());

        self::assertSame('Setup did not install the update. The data folder is a link.', $this->service()->status()->refusal);
    }

    /**
 * A user-session install can still act. It just finishes one step earlier.
 *
 * `canApply` stays true because pressing the button does something worth doing: it
 * downloads 45 MB and proves its SHA-256. What changes is the promise attached to it, and
 * the card needs to know *before* it renders. The alternative, which shipped, was a
 * button reading "Update to X" over an hx-confirm saying the app would restart, followed
 * by a red task for behaving exactly as designed.
 */
    public function testAUserSessionInstallReportsThatApplyingHandsTheFileOver(): void
    {
        putenv(InstallShape::ENV . '=desktop');
        $this->installer->method('handOffReason')->willReturn('This installation runs under your Windows account');
        $this->respondWith($this->manifest('999.0.0-beta'));

        self::assertFalse($this->service()->check()->isFailure(), 'The check should not fail here.');

        $status = $this->service()->status();
        self::assertTrue($status->canApply, 'Downloading and verifying is still worth offering.');
        self::assertTrue($status->appliesThroughTray, 'But it cannot start the installer itself.');
    }

    /**
 * The regression guard, and the direction that matters.
 *
 * Only a POSITIVE `logon` answer changes anything. Every service install predating the
 * mode choice, every Debian and Docker install and every development run advertises
 * nothing. And each must keep the behavior it has always had, or the card starts telling
 * people to go and run an installer by hand on machines that would have installed it
 * themselves.
 */
    public function testAnInstallAdvertisingNoModeIsNotTreatedAsAHandOff(): void
    {
        putenv(InstallShape::ENV);
        $this->respondWith($this->manifest('999.0.0-beta'));

        self::assertFalse($this->service()->check()->isFailure(), 'The check should not fail here.');

        $status = $this->service()->status();
        self::assertTrue($status->canApply);
        self::assertFalse($status->appliesThroughTray);
    }

    public function testTheRunningVersionItselfIsNotAnUpdate(): void
    {
        $this->respondWith($this->manifest(AppVersion::full()));

        self::assertFalse($this->service()->check()->isFailure(), 'The check should not fail here.');

        $status = $this->service()->status();
        self::assertSame(UpdateAvailability::UpToDate, $status->state);
        self::assertFalse($status->canApply, 'There is nothing to apply.');
    }

    /**
     * A release built again with the running version, such as one rebuilt to add a signature, is
     * offered when its build number is higher, because the build number orders two builds of one
     * release.
     */
    public function testAHigherBuildOfTheRunningReleaseIsAnUpdate(): void
    {
        $rebuilt = AppVersion::composeFull(AppVersion::VERSION, (string) ((int) AppVersion::build() + 1), AppVersion::CHANNEL);
        $this->respondWith($this->manifest($rebuilt));

        self::assertFalse($this->service()->check()->isFailure(), 'The check should not fail here.');

        $status = $this->service()->status();
        self::assertSame(UpdateAvailability::Available, $status->state);
        self::assertSame($rebuilt, $status->latestVersion);
    }

    public function testAnOlderReleaseIsNotAnUpdate(): void
    {
        // A publisher who pulled a bad release and re-pointed the channel at the previous
        // one must not cause every install to offer itself a downgrade.
        $this->respondWith($this->manifest('0.0.1-beta'));

        self::assertFalse($this->service()->check()->isFailure(), 'The check should not fail here.');
        self::assertSame(UpdateAvailability::UpToDate, $this->service()->status()->state);
    }

    /**
     * A build newer than every release, such as one made from a checkout after the last release,
     * is said to be newer than the newest release, because calling it the newest release names a
     * release that does not exist.
     */
    public function testABuildNewerThanEveryReleaseIsNotCalledARelease(): void
    {
        $this->respondWith($this->manifest('0.0.1-beta'));

        $checked = $this->service()->check();

        self::assertTrue($checked->isSuccess(), $checked->getMessage());
        self::assertSame(
            AppVersion::full() . ' is newer than 0.0.1-beta, the newest release on the beta channel.',
            $checked->getMessage(),
        );
    }

    /**
     * The card shows what each version between this one and the release asks before an update,
     * oldest first, and nothing of a version this installation already runs.
     */
    public function testTheStatusNamesWhatTheSkippedVersionsAskBeforeYouUpdate(): void
    {
        $list = json_decode($this->manifest('9.9.9-beta'), true);
        self::assertIsArray($list);
        $channels = $list['channels'] ?? null;
        self::assertIsArray($channels);
        $beta = $channels['beta'] ?? null;
        self::assertIsArray($beta);
        $beta['before_you_update'] = [
            ['version' => '9.9.9-beta', 'items' => ['Change your scripts first.']],
            ['version' => '0.1.0-beta', 'items' => ['Already installed.']],
            ['version' => '9.0.0-beta', 'items' => ['Sign in again after the update.']],
            ['version' => '10.0.0-beta', 'items' => ['Not in this release.']],
        ];
        $channels['beta'] = $beta;
        $list['channels'] = $channels;
        $this->respondWith((string) json_encode($list));

        self::assertTrue($this->service()->check()->isSuccess());

        self::assertSame(
            ['Sign in again after the update.', 'Change your scripts first.'],
            $this->service()->status()->beforeYouUpdate,
        );
    }

    /** The running version that is the newest release is called that. */
    public function testTheNewestReleaseIsCalledTheNewestRelease(): void
    {
        $this->respondWith($this->manifest(AppVersion::full()));

        self::assertSame(
            AppVersion::full() . ' is the newest release on the beta channel.',
            $this->service()->check()->getMessage(),
        );
    }

    /**
 * A failed check must not erase what the last good one found.
 *
 * A machine that lost its network connection has not stopped having an update
 * available, and blanking the card on a transient failure is exactly how a real
 * finding disappears the day before someone goes looking for it.
 */
    public function testAFailedCheckKeepsTheLastKnownVersion(): void
    {
        // First, a good check. Written straight into the store rather than run, so this
        // case is about the failure path and not about the success path twice.
        $this->rows = [
            UpdateStateRepository::KEY_PREFIX . 'last_checked_at' => '2026-09-01 06:00:00',
            UpdateStateRepository::KEY_PREFIX . 'latest_version'  => '999.0.0-beta',
            UpdateStateRepository::KEY_PREFIX . 'notes_url'       => 'https://example.test/notes',
            UpdateStateRepository::KEY_PREFIX . 'last_error'      => '',
        ];

        $this->respondWith('', false, 0);

        $result = $this->service()->check();
        self::assertTrue($result->isFailure());

        $status = $this->service()->status();
        self::assertSame(UpdateAvailability::Failed, $status->state);
        self::assertSame('999.0.0-beta', $status->latestVersion, 'The finding must survive.');
        self::assertNotSame('', $status->error, 'And the reason must be readable.');
        self::assertFalse($status->canApply, 'A failed check is not a green light.');
    }

    public function testASucceedingCheckClearsAPreviousError(): void
    {
        $this->rows = [
            UpdateStateRepository::KEY_PREFIX . 'last_checked_at' => '2026-09-01 06:00:00',
            UpdateStateRepository::KEY_PREFIX . 'last_error'      => 'connection refused',
        ];

        $this->respondWith($this->manifest('999.0.0-beta'));
        self::assertFalse($this->service()->check()->isFailure(), 'The check should not fail here.');

        $status = $this->service()->status();
        // A stale "could not reach the feed" beside a fresh version reads as a broken
        // installation, and this is the moment that knows the failure is over.
        self::assertSame('', $status->error);
        self::assertSame(UpdateAvailability::Available, $status->state);
    }

    /** The feed answered, so a channel it lists nothing on is not a failure. */
    public function testAChannelTheFeedDoesNotPublishHasNoRelease(): void
    {
        $this->pinnedChannel = 'stable';
        $this->respondWith($this->manifest('999.0.0-beta'));

        $result = $this->service()->check();

        self::assertTrue($result->isSuccess());
        self::assertSame('The update feed lists no release on the stable channel (it has: beta).', $result->getMessage());
        self::assertSame(UpdateAvailability::NoRelease, $this->service()->status()->state);
        self::assertSame('', $this->service()->status()->error);
    }

    /** A withdrawn release is not offered past the next check, whatever the feed lists instead. */
    public function testAWithdrawnReleaseIsNoLongerOffered(): void
    {
        $body = $this->manifest('999.0.0-beta');
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            function (string $url, mixed $sink) use (&$body): array {
                self::assertIsResource($sink);
                fwrite($sink, $this->signed($body));

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
            },
        );

        self::assertTrue($this->service()->check()->isSuccess());
        self::assertTrue($this->service()->status()->canApply);

        $body = '{"schema":1,"channels":{}}';
        self::assertTrue($this->service()->check()->isSuccess());
        $status = $this->service()->status();
        self::assertSame([UpdateAvailability::NoRelease, '', false, ''], [$status->state, $status->latestVersion, $status->canApply, $status->fileUrl]);

        $body = $this->manifest('999.0.0-beta');
        self::assertTrue($this->service()->check()->isSuccess());
        $body = $this->manifest(AppVersion::full());
        self::assertTrue($this->service()->check()->isSuccess());
        self::assertSame(UpdateAvailability::UpToDate, $this->service()->status()->state);
    }

    /** Pressing the button after a withdrawal installs nothing, and the card stops offering it. */
    public function testApplyingAWithdrawnReleaseInstallsNothingAndForgetsIt(): void
    {
        $body = $this->manifest('999.0.0-beta');
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            function (string $url, mixed $sink) use (&$body): array {
                self::assertIsResource($sink);
                fwrite($sink, $this->signed($body));

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
            },
        );
        self::assertTrue($this->service()->check()->isSuccess());

        $body = '{"schema":1,"channels":{}}';
        $result = $this->service()->releaseToApply();

        self::assertTrue($result->isFailure());
        self::assertSame('The update feed lists no release on the beta channel.', $result->getMessage());
        self::assertSame(UpdateAvailability::NoRelease, $this->service()->status()->state);
    }

    /**
     * The card's command needs this host's own file and the SHA-256 the feed names for it, which
     * the command compares the download with, and only Windows has a button.
     */
    public function testEachHostKeepsItsOwnFileOfTheRelease(): void
    {
        $file = static fn(string $name): array => ['url' => 'https://example.test/' . $name, 'sha256' => hash('sha256', $name), 'size' => 5];
        $this->respondWith((string) json_encode(['schema' => 1, 'channels' => ['beta' => [
            'version' => '999.0.0-beta',
            'files'   => ['windows' => $file('setup.exe'), 'deb' => $file('a.deb'), 'rpm' => $file('a.rpm')],
        ]]]));

        $seen = [];
        foreach ([HostDistribution::Windows, HostDistribution::Debian, HostDistribution::Fedora, HostDistribution::Arch, HostDistribution::Container] as $host) {
            $this->host = $host;
            self::assertTrue($this->service()->check()->isSuccess());
            $status = $this->service()->status();
            $seen[$host->value] = [$status->fileUrl, $status->fileSha256];
        }

        self::assertSame([
            'windows'   => ['https://example.test/setup.exe', hash('sha256', 'setup.exe')],
            'debian'    => ['https://example.test/a.deb', hash('sha256', 'a.deb')],
            'fedora'    => ['https://example.test/a.rpm', hash('sha256', 'a.rpm')],
            'arch'      => ['', ''],
            'container' => ['', ''],
        ], $seen);
    }

    /** @return iterable<string, array{\Closure(self): string, string}> */
    public static function refusedFeeds(): iterable
    {
        yield 'unsigned' => [static fn(self $test): string => $test->manifest('999.9.0-beta'), 'is not signed'];
        yield 'altered' => [static function (self $test): string {
            /** @var array{payload: string, signatures: list<string>} $feed */
            $feed = json_decode(ThrowawaySigningKey::feed($test->manifest('999.9.0-beta'), '2027-01-01T00:00:00Z', [$test->key]), true);
            $payload = str_replace('setup.exe', 'other.exe', (string) base64_decode($feed['payload'], true));

            return (string) json_encode(['payload' => base64_encode($payload)] + $feed);
        }, 'does not match its signature'];
        yield 'older' => [static fn(self $test): string => ThrowawaySigningKey::feed($test->manifest('999.9.0-beta'), '2026-11-30T10:00:00Z', [$test->key]), 'is older than one this installation already accepted'];
        yield 'another key' => [static fn(self $test): string => ThrowawaySigningKey::feed($test->manifest('999.9.0-beta'), '2027-01-01T00:00:00Z', [new ThrowawaySigningKey()]), 'a key this version does not know'];
    }

    /**
     * A refused feed offers nothing, not even what an earlier feed offered, and says so on the
     * card and in the health list until a feed passes.
     *
     * @param \Closure(self): string $refused
     */
    #[DataProvider('refusedFeeds')]
    public function testARefusedFeedOffersNothingAndSaysSo(\Closure $refused, string $reason): void
    {
        $body = $this->signed($this->manifest('999.0.0-beta'));
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            static function (string $url, mixed $sink) use (&$body): array {
                self::assertIsResource($sink);
                fwrite($sink, $body);

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
            },
        );
        self::assertTrue($this->service()->check()->isSuccess());
        self::assertTrue($this->service()->status()->canApply);

        $body = $refused($this);
        self::assertTrue($this->service()->check()->isFailure());
        $status = $this->service()->status();
        self::assertSame(
            [UpdateAvailability::Refused, '', '', false, false],
            [$status->state, $status->latestVersion, $status->fileUrl, $status->canApply, $status->isAvailable()],
        );
        self::assertStringContainsString($reason, $status->error);
        self::assertStringContainsString($reason, $this->healthIssue());
        self::assertTrue($this->service()->releaseToApply()->isFailure());

        $body = $this->signed($this->manifest('999.0.0-beta'));
        self::assertTrue($this->service()->check()->isSuccess());
        self::assertTrue($this->service()->status()->canApply);
        self::assertSame('', $this->healthIssue());
    }

    /** Pressing the button meets the same refusal, and the card then says so. */
    public function testPressingTheButtonOnARefusedFeedInstallsNothing(): void
    {
        $this->rows = [
            UpdateStateRepository::KEY_PREFIX . 'last_checked_at' => '2026-12-01 06:00:00',
            UpdateStateRepository::KEY_PREFIX . 'latest_version'  => '999.0.0-beta',
        ];
        $this->respondWith('{"channels":{}}');

        $result = $this->service()->releaseToApply();

        self::assertTrue($result->isFailure());
        self::assertSame(UpdateAvailability::Refused, $this->service()->status()->state);
    }

    /** A host that cannot be reached after a refusal has not shown a feed that passes. */
    public function testAnUnreachableFeedKeepsTheRefusal(): void
    {
        $this->rows = [
            UpdateStateRepository::KEY_PREFIX . 'last_checked_at' => '2026-12-01 06:00:00',
            UpdateStateRepository::KEY_PREFIX . 'feed_refusal'    => 'The update feed is not signed.',
        ];
        $this->respondWith('', false, 0);

        self::assertTrue($this->service()->check()->isFailure());
        self::assertSame(UpdateAvailability::Refused, $this->service()->status()->state);
        self::assertStringContainsString('is not signed', $this->healthIssue());

        $this->feedUrl = UpdateSettings::OFF;
        self::assertSame('', $this->healthIssue(), 'An install that asks no feed has nothing to refuse.');
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableRecords(): iterable
    {
        yield 'damaged' => ['{'];
        yield 'another kind of value' => ['7'];
    }

    /** With no record of what was accepted, an older feed could pass, so none is used. */
    #[DataProvider('unreadableRecords')]
    public function testAFeedIsNotUsedWhenItsRecordCannotBeRead(string $record): void
    {
        $this->rows = [UpdateStateRepository::KEY_PREFIX . 'accepted_feeds' => $record];
        $this->respondWith($this->manifest('999.0.0-beta'));

        self::assertTrue($this->service()->check()->isFailure());
        self::assertFalse($this->service()->status()->canApply);
        self::assertSame($record, $this->rows[UpdateStateRepository::KEY_PREFIX . 'accepted_feeds']);
        self::assertStringContainsString('could not read which update feeds it accepted before', $this->healthIssue());
    }

    /** @return iterable<string, array{list<string>, list<string>, string}> */
    public static function brokenRows(): iterable
    {
        $accepted = UpdateStateRepository::KEY_PREFIX . 'accepted_feeds';
        $refusal = UpdateStateRepository::KEY_PREFIX . 'feed_refusal';
        yield 'the record cannot be read' => [[$accepted], [], 'could not read which update feeds it accepted before'];
        yield 'the record cannot be written' => [[], [$accepted], 'could not record the update feed it read'];
        yield 'the refusal cannot be read' => [[$refusal], [], 'could not read whether the update feed passed its check'];
    }

    /**
     * A row that cannot be read or written offers nothing, even from a signed feed.
     *
     * @param list<string> $unreadable
     * @param list<string> $unwritable
     */
    #[DataProvider('brokenRows')]
    public function testARowThatFailsOffersNothing(array $unreadable, array $unwritable, string $reason): void
    {
        [$this->unreadable, $this->unwritable] = [$unreadable, $unwritable];
        $this->respondWith($this->manifest('999.0.0-beta'));

        $result = $this->service()->check();

        self::assertTrue($result->isFailure() || $unreadable !== [], $result->getMessage());
        self::assertSame([UpdateAvailability::Refused, false], [$this->service()->status()->state, $this->service()->status()->canApply]);
        self::assertStringContainsString($reason, $this->healthIssue());
    }

    /** A refusal that cannot be recorded is louder than a notice, because the card cannot say it. */
    public function testARefusalThatCannotBeRecordedIsAWarning(): void
    {
        $this->unwritable = [UpdateStateRepository::KEY_PREFIX . 'feed_refusal'];
        $this->respondWith('{"channels":{}}');

        self::assertSame(LogLevel::Warning, $this->service()->check()->getLogLevel());
    }

    /** A check that overlaps a newer one judges its feed again, and the older feed is refused. */
    public function testACheckThatOverlapsANewerOneIsJudgedAgain(): void
    {
        $record = UpdateStateRepository::KEY_PREFIX . 'accepted_feeds';
        $this->overlapping = [(string) json_encode([$this->key->public->fingerprint() => '2027-01-01T00:00:00Z'])];
        $this->respondWith($this->manifest('999.0.0-beta'));

        self::assertTrue($this->service()->check()->isFailure());
        self::assertStringContainsString('is older than one', $this->healthIssue());
        self::assertSame([$this->key->public->fingerprint() => '2027-01-01T00:00:00Z'], json_decode($this->rows[$record], true));
    }

    /** A check that overlaps another key's keeps both records. */
    public function testOverlappingChecksKeepEachOthersRecords(): void
    {
        $record = UpdateStateRepository::KEY_PREFIX . 'accepted_feeds';
        $this->rows[$record] = (string) json_encode([$this->key->public->fingerprint() => '2026-11-01T00:00:00Z']);
        $this->overlapping = [(string) json_encode(['SHA256:other' => '2026-11-02T00:00:00Z', $this->key->public->fingerprint() => '2026-11-01T00:00:00Z'])];
        $this->respondWith($this->manifest('999.0.0-beta'));

        self::assertTrue($this->service()->check()->isSuccess());
        self::assertEquals(['SHA256:other' => '2026-11-02T00:00:00Z', $this->key->public->fingerprint() => $this->issued], json_decode($this->rows[$record], true));
    }

    /** A record that keeps changing is not written over. */
    public function testARecordThatKeepsChangingIsNotWrittenOver(): void
    {
        $this->overlapping = array_map(static fn(int $n): string => '{"SHA256:other":"' . $n . '"}', range(1, 5));
        $this->respondWith($this->manifest('999.0.0-beta'));

        self::assertTrue($this->service()->check()->isFailure());
        self::assertStringContainsString('could not record the update feed it read', $this->healthIssue());
    }

    /** A far date binds only its own key, and a newer key then shuts the older one out. */
    public function testAFarDateDoesNotBlockTheNextKey(): void
    {
        $body = '';
        $this->httpClient->method('getToStream')->willReturnCallback(
            /** @return array<string, mixed> */
            static function (string $url, mixed $sink) use (&$body): array {
                self::assertIsResource($sink);
                fwrite($sink, $body);

                return ['ok' => true, 'status' => 200, 'body' => '', 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json'];
            },
        );
        $list = $this->manifest('999.0.0-beta');
        $offered = [];
        foreach ([['2099-01-01T00:00:00Z', $this->key], ['2027-01-01T00:00:00Z', $this->key], ['2026-12-01T00:00:00Z', $this->spare], ['2099-06-01T00:00:00Z', $this->key]] as [$issued, $key]) {
            $body = ThrowawaySigningKey::feed($list, $issued, [$key]);
            $offered[] = $this->service()->check()->isSuccess();
        }

        self::assertSame([true, false, true, false], $offered);
        self::assertSame(
            [$this->key->public->fingerprint() => '2099-01-01T00:00:00Z', $this->spare->public->fingerprint() => '2026-12-01T00:00:00Z'],
            json_decode($this->rows[UpdateStateRepository::KEY_PREFIX . 'accepted_feeds'], true),
        );
    }

    /** The newest time is kept, and the same feed passes again. */
    public function testTheNewestAcceptedTimeIsKeptPerKey(): void
    {
        $this->respondWith($this->manifest('999.0.0-beta'));
        self::assertTrue($this->service()->check()->isSuccess());
        self::assertTrue($this->service()->check()->isSuccess());

        self::assertSame(
            [$this->key->public->fingerprint() => $this->issued],
            json_decode($this->rows[UpdateStateRepository::KEY_PREFIX . 'accepted_feeds'], true),
        );
    }

    private function healthIssue(): string
    {
        $issues = new UpdateFeedHealthCheck(
            new UpdateSettings($this->config),
            new UpdateStateRepository($this->appSettings, new ResultHandler($this->logger)),
        )->issues();

        return $issues === [] ? '' : $issues[0]->message;
    }

    /** Without an installer there is nothing a button could run, so the card says how instead. */
    public function testAReleaseWithNoWindowsFileOffersNoButton(): void
    {
        $this->respondWith('{"schema":1,"channels":{"beta":{"version":"999.0.0-beta"}}}');

        self::assertTrue($this->service()->check()->isSuccess());
        self::assertSame(UpdateAvailability::Available, $this->service()->status()->state);
        self::assertFalse($this->service()->status()->canApply);
    }

    /** A server that states its size is cut off early, and the card still says the feed is too large. */
    public function testAFeedCutOffByItsStatedSizeIsReportedAsTooLarge(): void
    {
        $this->respondWith('{', false, 200, CURLE_ABORTED_BY_CALLBACK);

        self::assertTrue($this->service()->check()->isFailure());
        self::assertStringContainsString('is larger than 1048576 bytes', $this->service()->status()->error);
    }

    /** @return iterable<string, array{string, bool, int, UpdateAvailability}> */
    public static function brokenFeeds(): iterable
    {
        yield 'missing' => ['Not Found', false, 404, UpdateAvailability::Failed];
        yield 'a web page' => ['<!doctype html><title>Parked</title>', true, 200, UpdateAvailability::Refused];
        yield 'empty' => ['', true, 200, UpdateAvailability::Refused];
        yield 'another schema' => ['{"schema":9,"channels":{}}', true, 200, UpdateAvailability::Failed];
        yield 'unreachable' => ['', false, 0, UpdateAvailability::Failed];
        yield 'huge' => [str_repeat(' ', 1_048_576), false, 200, UpdateAvailability::Failed];
    }

    /** A feed that stays broken is met every day, so nothing about it may reach the Events page. */
    #[DataProvider('brokenFeeds')]
    public function testABrokenFeedLogsNothingLouderThanANotice(string $body, bool $ok, int $status, UpdateAvailability $shown): void
    {
        $this->respondWith($body, $ok, $status);

        $result = $this->service()->check();

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Notice, $result->getLogLevel());
        self::assertSame($shown, $this->service()->status()->state);
        foreach ($this->logger->entries as $entry) {
            self::assertNotContains($entry['level'], [LogLevel::Warning, LogLevel::Error]);
        }
    }

    public function testAPinnedChannelOverridesTheBuildChannel(): void
    {
        $this->pinnedChannel = 'nightly';
        $this->respondWith($this->manifest('999.0.0-beta', 'nightly'));

        self::assertFalse($this->service()->check()->isFailure(), 'The check should not fail here.');
        self::assertSame(UpdateAvailability::Available, $this->service()->status()->state);
        self::assertSame('nightly', $this->service()->status()->channel);
    }

    public function testAnUnpinnedChannelFollowsThisBuild(): void
    {
        self::assertSame(AppVersion::channelKey(), $this->service()->status()->channel);
    }

    /**
 * A plaintext feed is refused at the transport, not merely distrusted afterwards.
 *
 * This response carries the SHA-256 that every later step trusts, so over plain HTTP
 * anything on the path chooses both the installer URL *and* the hash it is checked
 * against. The verification is worth nothing if the attacker writes it.
 */
    public function testAPlainHttpFeedIsRefusedWithoutBeingFetched(): void
    {
        $this->feedUrl = 'http://example.test/updates.json';
        $this->httpClient->expects(self::never())->method('getToStream');

        $result = $this->service()->check();
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('https', $result->getMessage());
    }

    /**
 * …and the check above is only the FIRST hop.
 *
 * `follow_location` hands the destination to the server, and cURL's default redirect set
 * includes plain HTTP. So one 301 would take this verified https:// request to a
 * plaintext one, with the URL check having seen nothing but the original address. The
 * feed therefore asks for `secure_transport`, which pins the whole redirect chain to
 * HTTPS *and* verifies the certificate regardless of the Settings to Security relaxation
 * (that setting exists for self-signed LAN boxes and must never reach the response
 * carrying an installer's hash).
 *
 * Asserted on the options the feed actually passed, because this is the kind of flag that
 * is silently dropped by a later refactor and reported by nothing.
 */
    public function testTheFeedDemandsAVerifiedHttpsOnlyTransport(): void
    {
        $this->respondWith($this->manifest('0.2.0-beta'));

        $checked = $this->service()->check();
        self::assertFalse($checked->isFailure(), $checked->getMessage());

        self::assertTrue(
            $this->requestedOptions['secure_transport'] ?? false,
            'The update feed must ask HttpClient for the strict transport.',
        );

        // The other two options in the same array, each of which was deletable with every
        // test green. `follow_location` is what makes a publisher's CDN redirect work at
        // all, and `max_bytes` is the cap the branch below reports on. Without it there
        // is no cap to hit and a hostile URL streams into memory unbounded.
        // Kills `UpdateFeed.php:90:TrueValue` and one `:89:ArrayItemRemoval`.
        self::assertTrue($this->requestedOptions['follow_location'] ?? false);
        self::assertSame(1_048_576, $this->requestedOptions['max_bytes'] ?? 0);
    }

    /**
 * URI schemes are case-insensitive (RFC 3986 §3.1), so `HTTPS://` is an https URL and
 * must be fetched. Comparing the raw string against the lower-case literal turns a
 * perfectly good feed into "the update feed must be an https:// URL", which reads as
 * the operator having configured plaintext.
 *
 * Kills `UpdateFeed.php:68:UnwrapStrToLower`.
 */
    public function testAnUppercaseHttpsFeedUrlIsFetchedRatherThanRefused(): void
    {
        $this->feedUrl = 'HTTPS://example.test/updates.json';
        $this->respondWith($this->manifest('999.0.0-beta'));

        $checked = $this->service()->check();

        self::assertFalse($checked->isFailure(), $checked->getMessage());
        self::assertSame(UpdateAvailability::Available, $this->service()->status()->state);
    }

    /**
 * A configured URL with whitespace around it is the same URL. Without the trim in
 * {@see UpdateSettings::feedUrl()} the leading space fails the https pin and the feed
 * is refused for the one reason that is not true of it.
 *
 * Kills `UpdateSettings.php:42:UnwrapTrim`.
 */
    public function testAPaddedFeedUrlIsStillFetched(): void
    {
        $this->feedUrl = "  https://example.test/updates.json\n";
        $this->respondWith($this->manifest('999.0.0-beta'));

        self::assertFalse($this->service()->check()->isFailure());
    }

    /**
 * A TRANSFER STOPPED BY THE SIZE CAP IS REPORTED AS THE SIZE CAP.
 *
 * cURL aborts a callback-capped transfer with "aborted by callback", which tells an
 * operator nothing about a feed URL that is actually pointing at a DVD image. The
 * branch that translates it is one conjunction, and every mutant of it. Including
 * the `>=` boundary, where the transfer stops at exactly the cap. Falls back to the
 * generic transport error and loses the only sentence that says what to fix.
 *
 * The double writes into the sink the way cURL does, so `ftell()` sees the real byte
 * count and the boundary is exact rather than approximate.
 *
 * Kills all six `UpdateFeed.php:108` mutants.
 */
    public function testAFeedLargerThanTheCapIsReportedAsTooLargeRatherThanAsATransportError(): void
    {
        // Exactly the cap: the transfer is aborted the moment it is reached, so this is
        // the byte count the failing path actually sees.
        $this->respondWith(str_repeat('x', 1_048_576), ok: false, status: 200);

        $checked = $this->service()->check();

        self::assertTrue($checked->isFailure());
        self::assertStringContainsString('larger than 1048576 bytes', $checked->getMessage());
        self::assertStringNotContainsString('connection refused', $checked->getMessage());
    }

    /**
 * ...and a transfer that failed for any OTHER reason still says so. Without the early
 * return the refusal falls through into the parser, which reports "the update feed
 * returned an empty document". A content problem, for a connection that never
 * happened.
 *
 * Kills `UpdateFeed.php:118:ReturnRemoval`.
 */
    public function testATransportFailureIsReportedAsOneAndNotAsAnEmptyDocument(): void
    {
        $this->respondWith('', ok: false, status: 503);

        $checked = $this->service()->check();

        self::assertTrue($checked->isFailure());
        self::assertStringContainsString('Could not read the update feed', $checked->getMessage());
        self::assertStringNotContainsString('empty document', $checked->getMessage());
    }

    /**
     * A feed host that never answered is a sentence and no Health row.
     *
     * `EventBuffer` is a Logger sink gated at warning, so a failure logged at warning or
     * error becomes a row on the Events page under Health, beside the problems a user can
     * act on. An install with no internet runs this check daily and would carry one for
     * ever, holding the feed URL and cURL's text. What the user lost is already said by the
     * `task.failed` event and by the reason on the update card, so the level here is
     * `Notice` and the message names no host.
     */
    public function testAFeedHostThatNeverAnsweredIsANoticeWithNoHostInIt(): void
    {
        $this->respondWith('', ok: false, status: 0);

        $checked = $this->service()->check();

        self::assertTrue($checked->isFailure());
        self::assertSame(LogLevel::Notice, $checked->getLogLevel());
        self::assertStringContainsString('could not be reached', $checked->getMessage());
        self::assertStringNotContainsString('connection refused', $checked->getMessage());
        self::assertStringNotContainsString('example.test', $checked->getMessage());
        self::assertSame(
            [],
            array_values(array_filter(
                $this->logger->entries,
                static fn(array $e): bool => $e['level'] === LogLevel::Warning
                    || $e['level'] === LogLevel::Error,
            )),
            'A line at warning or above reaches EventBuffer and becomes a Health row.',
        );
    }

    /**
     * A feed host that never answered is the internet's failure, and says so.
     *
     * The task returns this Result as it is and the job row keeps its cause, so Settings,
     * Status shows "A task could not reach the internet" rather than counting an offline
     * install's daily check among the tasks that failed on this machine.
     */
    public function testAFeedHostThatNeverAnsweredIsAnInternetFailure(): void
    {
        $this->respondWith('', ok: false, status: 0, errno: CURLE_OPERATION_TIMEDOUT);

        $checked = $this->service()->check();

        self::assertTrue($checked->isFailure());
        self::assertSame(FailureCause::Internet, $checked->getFailureReason());
    }

    /**
     * A certificate that fails verification leaves no status either, and is not the internet.
     *
     * The host answered, and a connection would not change its certificate, so the failure
     * stays one that a person on this machine has to look at, and its sentence names the
     * certificate rather than saying that the feed could not be reached.
     */
    public function testAFeedCertificateThatFailsVerificationIsNotAnInternetFailure(): void
    {
        $this->respondWith('', ok: false, status: 0, errno: CURLE_SSL_PEER_CERTIFICATE);

        $checked = $this->service()->check();

        self::assertTrue($checked->isFailure());
        self::assertSame(
            'Update check failed: The certificate of the update feed did not pass its check, so the feed was not read '
            . 'and the newest release is unknown. A wrong date on this computer causes this, and so does a program '
            . 'that inspects encrypted connections.',
            $checked->getMessage(),
        );
        self::assertNull($checked->getFailureReason());
    }

    /** A feed host that answered with an error was reached, so the internet is not its cause. */
    public function testAFeedHostThatAnsweredWithAnErrorIsNotAnInternetFailure(): void
    {
        $this->respondWith('', ok: false, status: 404);

        $checked = $this->service()->check();

        self::assertTrue($checked->isFailure());
        self::assertStringContainsString('Could not read the update feed', $checked->getMessage());
        self::assertNull($checked->getFailureReason());
    }

    /**
 * A non-Windows install is told, but offered no button.
 *
 * Hiding the news would be worse: an apt or Docker owner still needs to know there is
 * something to upgrade to, they just do it the way their deployment was installed.
 */
    public function testANonWindowsInstallIsToldButCannotApply(): void
    {
        $installer = self::createStub(UpdateInstaller::class);
        $installer->method('isSupportedOnThisPlatform')->willReturn(false);
        $this->installer = $installer;

        $this->respondWith($this->manifest('999.0.0-beta'));
        self::assertFalse($this->service()->check()->isFailure(), 'The check should not fail here.');

        $status = $this->service()->status();
        self::assertSame(UpdateAvailability::Available, $status->state);
        self::assertSame('999.0.0-beta', $status->latestVersion);
        self::assertFalse($status->canApply);
    }

    public function testReleaseToApplyRefusesWhenAlreadyCurrent(): void
    {
        $this->respondWith($this->manifest(AppVersion::full()));

        // A NoOp, not a failure. Nothing is wrong on a machine that is already newest, and
        // the apply task turns this into a green run with a sentence rather than a red one.
        // Asserted as "not a failure" plus the exact status: isSuccess() is Success ONLY,
        // so the two together are what pin the distinction.
        $result = $this->service()->releaseToApply();
        self::assertFalse($result->isFailure());
        self::assertSame(ResultStatus::NoOp, $result->getStatus());
    }

    public function testReleaseToApplyReturnsTheArtifact(): void
    {
        $this->respondWith($this->manifest('999.0.0-beta'));

        $result = $this->service()->releaseToApply();
        self::assertTrue($result->isSuccess());

        /** @var \App\Updates\Release $release */
        $release = $result->getValue();
        self::assertSame('999.0.0-beta', $release->version);
        self::assertNotNull($release->file(ReleaseFile::Windows));
        self::assertSame(str_repeat('ab', 32), $release->file(ReleaseFile::Windows)->sha256);
    }

    public function testTheStateRecordDefaultsAreEmptyRatherThanNull(): void
    {
        // The card branches on '' throughout; a null here would turn every one of those
        // into a "" vs null decision at the template, which is where such decisions rot.
        $state = new UpdateCheckState();
        self::assertFalse($state->hasEverRun());
        self::assertSame('', $state->latestVersion);
    }
    /**
 * `canApply` IS THE BUTTON, AND BOTH "NOTHING TO APPLY" STATES MUST SAY NO.
 *
 * It gates the control that downloads a signed installer and hands it to an elevated
 * process. Before a feed is configured, and before any check has run, there is no
 * release, no artifact and no hash. So a `true` here offers to install a file that
 * was never fetched. The two states are asserted together because they are two
 * separate literals in two separate constructor calls, and each was unheld on its own.
 *
 * Kills `UpdateService.php:74:FalseValue` and `:90:FalseValue`.
 */
    public function testNeitherAnUnconfiguredNorAnUncheckedFeedOffersToApplyAnything(): void
    {
        $this->feedUrl = '';
        $unconfigured = $this->service()->status();
        self::assertSame(UpdateAvailability::NotConfigured, $unconfigured->state);
        self::assertFalse($unconfigured->canApply, 'There is no feed to have found anything.');

        $this->feedUrl = 'https://updates.example.test/feed.json';
        $neverChecked = $this->service()->status();
        self::assertSame(UpdateAvailability::NeverChecked, $neverChecked->state);
        self::assertFalse($neverChecked->canApply, 'Nothing has been fetched or verified yet.');
    }


    /** @return iterable<string, array{bool}> */
    public static function summaryStates(): iterable
    {
        yield 'available' => [true];
        yield 'current' => [false];
    }

    /** Verifies check summaries for available and current releases. */
    #[DataProvider('summaryStates')]
    public function testSuccessfulChecksDescribeTheAvailableOrCurrentRelease(bool $available): void
    {
        $version = $available ? '999.0.0-beta' : AppVersion::full();
        $this->respondWith($this->manifest($version));
        $result = $this->service()->check();
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString($available ? 'Update available' : 'newest release', $result->getMessage());
    }


    /** Verifies the feed's content negotiation and transport failure detail. */
    public function testFeedRequestsJsonAndRetainsTransportFailureDetails(): void
    {
        $this->respondWith('', ok: false, status: 503);
        $result = $this->service()->check();
        self::assertTrue($result->isCommandFailure());
        self::assertSame(['Accept: application/json'], $this->requestedHeaders);
        self::assertStringContainsString('connection refused', $result->getMessage());
    }

}
