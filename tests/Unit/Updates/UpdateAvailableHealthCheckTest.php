<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Core\AppVersion;
use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Http\HttpClient;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Notifications\NotificationOutbox;
use App\Notifications\NotificationTargetRepository;
use App\Tools\Provisioning\HostDistribution;
use App\Tools\Provisioning\HostPackageManager;
use App\Updates\UpdateAvailableHealthCheck;
use App\Updates\UpdateFeed;
use App\Updates\UpdateFeedVerifier;
use App\Updates\UpdateInstaller;
use App\Updates\UpdateManifestParser;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Updates\UpdateSigningKeys;
use App\Updates\UpdateStateRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * The reminder that a newer release is out, which the top bar's health badge shows on every page.
 *
 * The service is the real one, reading what a check recorded in a stand-in for `app_settings`, so
 * the reminder and the update card of Settings, Status decide from the same status.
 */
final class UpdateAvailableHealthCheckTest extends TestCase
{
    private const string NOTES = 'https://example.test/releases/999.0.0-beta';

    /** @var array<string, string> The recorded state, by its `app_settings` key without the prefix. */
    private array $rows = [];

    private string $feedUrl = 'https://example.test/updates.json';
    private bool $windows = true;
    private ?string $handOff = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rows = [
            'last_checked_at' => '2026-12-04 09:00:00',
            'latest_version'  => '999.0.0-beta',
            'notes_url'       => self::NOTES,
            'file_url'        => 'https://example.test/files/Tabularr-999.0.0-beta-setup.exe',
            'file_sha256'     => str_repeat('a', 64),
        ];
    }

    /**
     * A newer release is a reminder whose title names the new version and whose message names the
     * running one in two sentences, and a dismissal hides it until a newer one is found.
     */
    public function testANewerReleaseIsADismissableReminderKeyedOnItsVersion(): void
    {
        $issue = $this->issue();

        self::assertSame(
            [UpdateAvailableHealthCheck::KEY, HealthSeverity::Reminder, true, '999.0.0-beta', 'Tabularr 999.0.0-beta is available'],
            [$issue->key, $issue->severity, $issue->dismissable, $issue->fingerprint, $issue->title],
        );
        self::assertSame(
            'This installation runs ' . AppVersion::full() . '. ' . NameMark::fromStars('Choose the *Install Update* button in ') . NameMark::fromStars('the *Updates* section of the *Status* page in *Settings* to install it.'),
            $issue->message,
        );
    }

    /** The link reads the release's notes, and the row's tooltip names their site, so the label leaves it out. */
    public function testItsLinkIsTheReleaseNotesWithTheirSiteLeftToTheTooltip(): void
    {
        $issue = $this->issue();

        self::assertSame([self::NOTES, 'Read the Release Notes', 'example.test'], [$issue->actionUrl, $issue->actionLabel, $issue->externalHost()]);
    }

    /** A feed that names no notes leaves the website's changelog, as the update card does. */
    public function testWithoutNotesItsLinkIsTheWebsitesChangelog(): void
    {
        $this->rows['notes_url'] = '';

        $issue = $this->issue();

        self::assertSame([AppVersion::CHANGELOG_URL, 'Read the Changelog', 'tabularr.com'], [$issue->actionUrl, $issue->actionLabel, $issue->externalHost()]);
    }

    /** @return iterable<string, array{bool, ?string, string, string}> */
    public static function howItInstalls(): iterable
    {
        yield 'a Windows install that runs Setup itself' => [true, null, 'https://example.test/files/setup.exe', NameMark::fromStars('Choose the *Install Update* button in ') . NameMark::fromStars('the *Updates* section of the *Status* page in *Settings* to install it.')];
        yield 'a Windows service that asks the tray icon' => [true, 'not elevated', 'https://example.test/files/setup.exe', NameMark::fromStars('Choose the *Install Update* button in ') . NameMark::fromStars('the *Updates* section of the *Status* page in *Settings* to install it.')];
        yield 'a release with no file for this computer' => [true, null, '', NameMark::fromStars('The *Updates* section of the *Status* page in *Settings* says how to install it.')];
        yield 'a Linux package' => [false, null, 'https://example.test/files/tabularr_999.0.0-beta_amd64.deb', NameMark::fromStars('The *Updates* section of the *Status* page in *Settings* says how to install it.')];
    }

    /** The message says what Settings, Status offers for this platform, as its update card does. */
    #[DataProvider('howItInstalls')]
    public function testTheMessageSaysWhatSettingsStatusOffers(bool $windows, ?string $handOff, string $file, string $sentence): void
    {
        $this->windows = $windows;
        $this->handOff = $handOff;
        $this->rows['file_url'] = $file;

        self::assertStringContainsString($sentence, $this->issue()->message);
    }

    /** A check that fails later keeps the finding, as the card keeps it, and says why on that page. */
    public function testAFailedCheckKeepsTheNewerReleaseItFoundBefore(): void
    {
        $this->rows['last_error'] = 'The update feed could not be reached.';

        $issue = $this->issue();

        self::assertSame('999.0.0-beta', $issue->fingerprint);
        self::assertStringContainsString(NameMark::fromStars('The last check for updates failed, and the *Updates* section of the *Status* page in *Settings* says why.'), $issue->message);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function quiet(): iterable
    {
        yield 'the running version' => [['latest_version' => AppVersion::full()], 'https://example.test/updates.json'];
        yield 'an older release' => [['latest_version' => '0.0.1'], 'https://example.test/updates.json'];
        yield 'no release on the channel' => [['latest_version' => ''], 'https://example.test/updates.json'];
        yield 'a refused feed' => [['feed_refusal' => 'The update feed is not signed.'], 'https://example.test/updates.json'];
        yield 'never checked' => [['last_checked_at' => ''], 'https://example.test/updates.json'];
        yield 'checks turned off' => [[], UpdateSettings::OFF];
        yield 'a source tree' => [[], ''];
        yield 'a failed check that found nothing newer' => [['latest_version' => '0.0.1', 'last_error' => 'The update feed could not be reached.'], 'https://example.test/updates.json'];
    }

    /** @param array<string, string> $rows */
    #[DataProvider('quiet')]
    public function testNothingIsReportedWithoutANewerRelease(array $rows, string $feed): void
    {
        $this->rows = [...$this->rows, ...$rows];
        $this->feedUrl = $feed;

        self::assertSame([], $this->check()->issues());
    }

    private function issue(): HealthIssue
    {
        $issues = $this->check()->issues();
        self::assertCount(1, $issues);

        return $issues[0];
    }

    private function check(): UpdateAvailableHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('fileSettingString')->willReturnCallback(fn(string $key): string => $key === 'updates.feed_url' ? $this->feedUrl : '');
        $config->method('settingString')->willReturn('');
        $appSettings = self::createStub(AppSettingsRepository::class);
        $appSettings->method('getByKey')->willReturnCallback(function (string $key): Result {
            $name = substr($key, strlen(UpdateStateRepository::KEY_PREFIX));

            return Result::successWithArray(array_key_exists($name, $this->rows) ? ['value' => $this->rows[$name]] : []);
        });
        $installer = self::createStub(UpdateInstaller::class);
        $installer->method('isSupportedOnThisPlatform')->willReturn($this->windows);
        $installer->method('handOffReason')->willReturn($this->handOff);
        $installer->method('lastRefusal')->willReturn('');

        $logger = new SpyLogger();
        $resultHandler = new ResultHandler($logger);
        $settings = new UpdateSettings($config);
        $state = new UpdateStateRepository($appSettings, $resultHandler);

        return new UpdateAvailableHealthCheck(new UpdateService(
            new UpdateFeed(self::createStub(HttpClient::class), new UpdateManifestParser(), new UpdateFeedVerifier(new UpdateSigningKeys([])), $state, $settings, $logger, $resultHandler),
            $state,
            $settings,
            $installer,
            $logger,
            $resultHandler,
            new NotificationOutbox(self::createStub(NotificationTargetRepository::class)),
            new HostPackageManager($this->windows ? HostDistribution::Windows : HostDistribution::Debian, 'the host'),
        ));
    }
}
