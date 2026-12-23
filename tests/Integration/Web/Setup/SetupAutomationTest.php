<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Deployment\PortChangeNotice;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\AppAddress;
use App\Core\Events\EventBuffer;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Platform\HostPlatform;
use App\Core\Process\ProcessSwitch;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Library\Libraries\LibraryEditLock;
use App\Library\Watch\WatcherCapability;
use App\MediaManager\MediaManagerWebhookSetup;
use App\MediaManager\MediaManagerWebhookSetups;
use App\MediaManager\Models\MediaManagerWebhook;
use App\MediaManager\Models\MediaManagerWebhookCheck;
use App\MediaManager\Models\MediaManagerWebhookReach;
use App\MediaManager\Models\MediaManagerWebhookSaveFailure;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerRepository;
use App\Web\Controllers\SetupController;
use App\Web\Http\Request;
use App\Web\Http\RequestTimeLimit;
use App\Web\Setup\AddressCheckCode;
use App\Web\Setup\AppReachCheck;
use App\Web\Setup\SetupSchedules;
use App\Web\Setup\SetupTriggers;
use App\Web\Setup\SetupWebhookJob;
use App\Web\Setup\SetupWebhookJobKind;
use App\Web\Setup\SetupWebhookJobLauncher;
use App\Web\Setup\SetupWebhookJobRunner;
use App\Web\Setup\SetupWebhookJobs;
use App\Web\Setup\SetupWebhookPortHealthCheck;
use App\Web\Setup\SetupWebhookPortMove;
use App\Web\Setup\WebhookPortMoveLock;
use Tests\Support\AssertsResults;
use Tests\Support\Web\InlineSetupWebhookJobLauncher;
use Tests\Support\Web\SavesSetupTriggersNow;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * Setup's Automation step on a disposable install: the schedules it writes, and the token,
 * trigger, and webhook it sets up for each checked app. A fake stands in for Sonarr, so nothing
 * leaves the test.
 */
final class SetupAutomationTest extends SettingsControllerFixture
{
    use SavesSetupTriggersNow;
    use AssertsResults;

    /** @var list<array{kind: string, connection: string, webhook: MediaManagerWebhook}> */
    private array $calls = [];

    /** @var list<string> the restarts of the time limit and the installs, in order, as `restart` and `install <connection>` */
    private array $order = [];

    /** Whether the fake Sonarr answers when asked for its webhook. */
    private bool $answers = true;

    /** What the fake Sonarr's test with the check code found at the address. */
    public MediaManagerWebhookReach $checkReach = MediaManagerWebhookReach::Reached;

    /** Whether the fake Sonarr's passing test reached this install's hook, rather than a server that answers every request with a success. */
    public bool $hookReceives = true;

    /** What the fake Sonarr answers to an install, success or a refusal. */
    private bool $installSucceeds = true;

    /** Whether the fake Sonarr's install waits past its test of the new address, as a firewall that drops the port makes it. */
    private bool $installTimesOut = false;

    /** Whether the fake Sonarr saves the webhook anyway after an install that timed out, as a slow app does. */
    private bool $savesLate = false;

    /** The webhook URL the fake Sonarr holds, as its last successful install wrote it. */
    private string $installedUrl = '';

    /**
     * The connections whose webhook the fake app was asked for, in order.
     *
     * @var list<string>
     */
    private array $asked = [];

    /**
     * The webhook URL the fake app holds for the connection radarr, which one test adds beside Sonarr.
     *
     * @var array<string, string>
     */
    private array $otherUrls = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
        $this->replace(MediaManagerWebhookSetups::class, new MediaManagerWebhookSetups(['sonarr' => $this->fakeSonarr()]));
        $this->launcher = new InlineSetupWebhookJobLauncher(fn(): SetupWebhookJobRunner => $this->service(SetupWebhookJobRunner::class));
        $this->replace(SetupWebhookJobLauncher::class, $this->launcher);
    }

    /** Runs each webhook job in the test's own process when a save or a click starts it. */
    private InlineSetupWebhookJobLauncher $launcher;

    /**
     * A move of every app to `$toPort`, each app asked at once, answered in the shape the Status page
     * reads: the line of each app moved, of each app left, the name of each app held, of each app
     * turned off, and the key of each app that holds no webhook on a former port now.
     *
     * @param list<int> $fromPorts
     * @param list<string> $reached
     * @return Result<array{moved: list<string>, left: list<string>, held: list<string>, off: list<string>, reached: list<string>}>
     */
    private function moveNow(array $fromPorts, int $toPort, array $reached = []): Result
    {
        $triggers = $this->service(SetupTriggers::class);
        $plan = $triggers->movePlan($reached);
        if ($plan->isFailure()) {
            return $plan;
        }
        $outcome = ['moved' => [], 'left' => [], 'held' => [], 'off' => $plan->getValue()['off'], 'reached' => []];
        foreach ($plan->getValue()['jobs'] as $job) {
            ['state' => $state, 'line' => $line] = $triggers->moveApp($job->connectionId, $fromPorts, $toPort);
            match ($state) {
                SetupWebhookJob::DONE      => [$outcome['moved'][] = $line, $outcome['reached'][] = $job->connectionId],
                SetupWebhookJob::UNCHANGED => $outcome['reached'][] = $job->connectionId,
                SetupWebhookJob::HELD      => $outcome['held'][] = $job->name,
                default                    => $outcome['left'][] = $line,
            };
        }

        return Result::successWithArray($outcome, 'Moved.', LogLevel::Info);
    }

    /**
     * A click on Update Webhooks, whose jobs run at once, answered as the page shows it once they
     * ended: what the last move did, or the click's own answer when it started no job.
     *
     * @return Result<mixed>
     */
    private function click(SetupWebhookPortMove $move): Result
    {
        $started = $move->move();
        if ($started->isFailure() || !str_starts_with($started->getMessage(), 'Tabularr is asking')) {
            return $started;
        }

        return $move->outcome() ?? $started;
    }

    public function testTheStepShowsTheSeededSchedulesAndTheAppsItCanSetUp(): void
    {
        $response = $this->service(SetupController::class)->show(new Request('GET', '/setup/automation', ['run' => 'first'], ['host' => '192.168.1.10:7676'], [], ['step' => 'automation']));
        self::assertSame(200, $response->getStatusCode());
        $page = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));

        self::assertStringContainsString('data-save-url="/setup/automation/save" data-setup-baseline=""', $page, 'an address taken from the browser is not saved yet');
        self::assertStringContainsString('value="http://192.168.1.10:7676"', $page);
        foreach (['Library Scan', 'Watch Library Folders', 'Get Recent Changes from Managers and Servers', 'Back Up Database', 'Check for Updates'] as $row) {
            self::assertStringContainsString($row, $page);
        }
        self::assertStringContainsString('name="trigger[]" value="sonarr" checked', $page);
        // Leaving the step by any way but Save leaves each proposal out of what it posts.
        self::assertMatchesRegularExpression('~name="app_address" value="http://192\.168\.1\.10:7676"[^>]* data-setup-proposal>~', $page);
        self::assertMatchesRegularExpression('~name="app_address_for\[sonarr\]"[^>]* data-setup-proposal>~', $page);
        self::assertMatchesRegularExpression('~name="trigger\[\]" value="sonarr" checked[^>]* data-setup-proposal>~', $page);
        self::assertStringContainsString('On Episode File Delete, and every other event', $page);
        self::assertStringContainsString('Save and Continue</button>', $page);
        self::assertSame([], $this->calls, 'showing the step asks the app nothing');
    }

    /**
     * The Check button names every checked app, so a long name or several of them are cut with an
     * ellipsis inside the button's room, with the whole text in its tooltip, and a name that reads
     * right to left keeps its own direction there and in the step's sentences.
     */
    public function testTheCheckButtonCutsLongNamesInsideItsRoomAndIsolatesEachName(): void
    {
        $name = 'שלום עולם 4K ' . str_repeat('with a very long name ', 13);
        $this->changeConfig(static function (array $document) use ($name): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => trim($name), 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
        $page = $this->automationPage();
        $isolated = "\u{2068}" . trim($name) . "\u{2069}";

        self::assertMatchesRegularExpression('~<button type="button" class="btn btn--secondary btn--cut"[^>]* title="Check from ' . preg_quote($isolated, '~') . '"[^>]*>~u', $page);
        self::assertStringContainsString('<span class="btn__cut">Check from ' . $isolated . '</span></button>', $page);
        self::assertStringContainsString('The address at which ' . $isolated . ' calls Tabularr.', $page);
    }

    /**
     * With no connection there is nothing a trigger could come from, so the step leaves out its
     * Triggers section and Tabularr Address, and a save without the address keeps the stored one.
     */
    public function testTheStepHidesItsTriggersWhenNoConnectionIsSetUp(): void
    {
        self::assertStringContainsString('<h3 class="setup-section__title">Triggers</h3>', $this->automationPage());
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [];

            return $document;
        });

        $page = $this->automationPage();

        self::assertStringNotContainsString('<h3 class="setup-section__title">Triggers</h3>', $page);
        self::assertStringNotContainsString('name="app_address"', $page);
        self::assertStringContainsString('<h3 class="setup-section__title">Schedules</h3>', $page);
    }

    /**
     * With no media manager or media server, as with only TMDB and TheTVDB, Get Recent Changes
     * from Managers and Servers has nothing to ask, so its row says once what it needs in place of
     * its interval and posts nothing, and a save keeps its interval for the day an app is added.
     * With an app, the row offers its intervals.
     */
    public function testRecentChangesSaysWhatItNeedsWithoutAManagerOrServer(): void
    {
        $row = static function (string $page): string {
            self::assertSame(1, preg_match('~<span class="setup-row__label">Get Recent Changes from Managers and Servers</span>.*?</div>\s*</div>~s', $page, $match));

            return $match[0] ?? '';
        };
        self::assertStringContainsString('id="setup-recent_changes"', $row($this->automationPage()), 'With Sonarr, the row offers its intervals.');
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [];

            return $document;
        });

        $without = $row($this->automationPage());

        self::assertStringContainsString('<span class="setup-row__needs" data-setup-needs>Needs a media manager or media server</span>', $without);
        self::assertStringNotContainsString('id="setup-recent_changes"', $without);
        self::assertStringNotContainsString('your apps', $without);
        self::assertStringNotContainsString('<span class="option-name">Get Recent Changes from Managers and Servers</span> on', $this->automationPage(), 'The folder watching line does not ask to keep on a schedule that runs nothing.');
        $saved = $this->service(SetupSchedules::class)->save(['library_scan' => SetupSchedules::DAILY, 'library_scan_time' => '02:00']);
        self::assertTrue($saved->isSuccess(), $saved->getMessage());
        self::assertSame('15-minutes', $this->service(SetupSchedules::class)->view()['recentChanges']['value'], 'A row that posts nothing keeps its interval.');
    }

    /**
     * Turning Monitoring on for every library folder holds the edit lock of the libraries from
     * their read to their save, as an edit on the Settings, Libraries page does, so it waits for an
     * edit another page holds the lock for, and then reads the libraries that edit saved.
     */
    public function testMonitoringWaitsForAnEditOfTheLibrariesOnAnotherPage(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['libraries'] = [
                (new Library('tv', 'TV Shows', '', [new LibraryPath('/srv/tv', 'series', 1, null, false)]))->toConfigArray(),
            ];

            return $document;
        });
        $capability = self::createStub(WatcherCapability::class);
        $capability->method('isSupported')->willReturn(true);
        $capability->method('unsupportedReason')->willReturn('');
        $this->replace(WatcherCapability::class, $capability);
        $lock = AppDataRoot::runtimeDir() . '/' . LibraryEditLock::FILE_NAME;
        @mkdir(dirname($lock), 0775, true);
        $holder = proc_open(
            [PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "held\n"; usleep(1500000); flock($h, LOCK_UN);', $lock],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($holder);
        self::assertSame("held\n", fgets($pipes[1]));

        // The save starts no background runner from the test's data root.
        $runnerSwitch = getenv(ProcessSwitch::BackgroundRunner->value);
        putenv(ProcessSwitch::BackgroundRunner->value . '=1');
        try {
            $started = microtime(true);
            $saved = $this->service(SetupSchedules::class)->save(['watch_folders' => '1']);
            $waited = microtime(true) - $started;
        } finally {
            putenv($runnerSwitch === false ? ProcessSwitch::BackgroundRunner->value : ProcessSwitch::BackgroundRunner->value . '=' . $runnerSwitch);
            fclose($pipes[1]);
            proc_close($holder);
        }

        self::assertSucceeded($saved);
        self::assertGreaterThan(1.0, $waited, 'The save waited for the edit that held the lock.');
        self::assertTrue($this->service(LibraryRegistry::class)->getLibraries()[0]->paths[0]->inotifyEnabled);
    }

    public function testSaveWritesOnlyTheSchedulesThatChanged(): void
    {
        $saved = $this->service(SetupSchedules::class)->save([
            'library_scan' => SetupSchedules::DAILY,
            'library_scan_time' => '03:30',
            'recent_changes' => '15-minutes',
            'backups' => '7-days',
            'update_check' => '0',
            'watch_folders' => '0',
        ]);

        self::assertSucceeded($saved);
        $scan = $this->schedule(SetupSchedules::LIBRARY_SCAN);
        self::assertTrue($scan['enabled']);
        self::assertSame('03:30', $scan['anchor']);
        $backup = $this->schedule(SetupSchedules::DATABASE_BACKUP);
        self::assertSame([7, 'days', '01:00'], [$backup['interval'], $backup['unit'], $backup['anchor']], 'the backup keeps its time');
        self::assertFalse($this->schedule(SetupSchedules::UPDATE_CHECK)['enabled']);
        self::assertSame(15, $this->schedule(ScheduleSeeder::RECENT_CHANGES)['interval']);
        self::assertCount(3, $saved->isSuccess() ? Cast::toList($saved->getValue()) : []);
    }

    public function testSaveRefusesAnIntervalTheStepDoesNotOfferAndWritesNothing(): void
    {
        $refused = $this->service(SetupSchedules::class)->save(['recent_changes' => '1-minutes', 'library_scan' => SetupSchedules::OFF]);

        self::assertTrue($refused->isFailure());
        self::assertTrue($this->schedule(SetupSchedules::LIBRARY_SCAN)['enabled'], 'a refused save writes no row');
    }

    public function testAScheduleThatCannotBeWrittenPutsBackTheOnesWrittenBeforeIt(): void
    {
        $before = [];
        foreach ([SetupSchedules::LIBRARY_SCAN, ScheduleSeeder::RECENT_CHANGES, SetupSchedules::DATABASE_BACKUP] as $key) {
            $before[$key] = [...$this->schedule($key), 'due' => $this->service(ScheduleRepository::class)->getBySystemKey($key)->getValue()->nextDueAt];
        }
        $this->db->exec("CREATE TEMP TRIGGER no_backup_write BEFORE UPDATE ON schedules WHEN NEW.system_key = 'database-backup' BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $refused = $this->service(SetupSchedules::class)->save(['library_scan' => SetupSchedules::OFF, 'recent_changes' => '6-hours', 'backups' => '7-days', 'update_check' => '1']);

        self::assertTrue($refused->isFailure());
        foreach ($before as $key => $row) {
            self::assertSame($row, [...$this->schedule($key), 'due' => $this->service(ScheduleRepository::class)->getBySystemKey($key)->getValue()->nextDueAt], $key);
        }
    }

    public function testALibraryScanThatRunsByTheHourStillShowsTheTimeDailyWouldTake(): void
    {
        $this->db->exec("UPDATE schedules SET interval_value = 6, interval_unit = 'hours', anchor_time = '00:30' WHERE system_key = 'library-scan'");

        $page = $this->automationPage();

        self::assertStringContainsString('name="library_scan" value="keep" checked data-setup-untimed>', $page);
        self::assertStringContainsString('name="library_scan" value="daily">', $page);
        self::assertMatchesRegularExpression('#<div class="combobox date-field setup-time" data-date-field="time"><input type="text" class="combobox-input date-field__input" value="00:30"[^>]* name="library_scan_time" aria-label="Library Scan time" disabled data-setup-scan-time>#', $page, "The time is Tabularr's own field, not the browser's picker.");
        self::assertStringNotContainsString('type="time"', $page);
        self::assertTrue($this->service(SetupSchedules::class)->save(['library_scan' => SetupSchedules::DAILY, 'library_scan_time' => 'soon', 'update_check' => '1'])->isFailure());
        self::assertSame('hours', $this->schedule(SetupSchedules::LIBRARY_SCAN)['unit']);
    }

    public function testTheStepNamesTheTimezoneSettingTheTimesFollow(): void
    {
        self::assertSucceeded($this->service(AppSettingsRepository::class)->upsertRaw('general.timezone', 'Pacific/Chatham'));
        $this->changeConfig(static fn(array $document): array => $document);

        self::assertStringContainsString('Times follow Pacific/Chatham, the Timezone setting on', strip_tags($this->automationPage()));
    }

    public function testAnAddressTheSaveRefusesWritesNoSchedule(): void
    {
        foreach ([['ftp://host', ''], ['', ''], ['http://192.168.1.10:7676', 'sonarr.example']] as [$shared, $own]) {
            [$status, $body] = $this->jsonResponse($this->service(SetupController::class)->saveAutomation($this->post('/setup/automation/save', [
                'library_scan' => SetupSchedules::OFF, 'app_address' => $shared, 'split_addresses' => $own === '' ? '0' : '1',
                'app_address_for' => ['sonarr' => $own], 'app_ids' => ['sonarr'], 'trigger' => ['sonarr'], 'update_check' => '1',
            ])));

            self::assertSame(422, $status);
            self::assertNotSame('', $this->arrayValue($body)['error']);
            self::assertTrue($this->schedule(SetupSchedules::LIBRARY_SCAN)['enabled'], 'nothing is written before the address is taken');
            self::assertSame('', $this->storedAppAddress());
        }
        self::assertSame([], $this->calls);
    }

    /** The trigger wizard gives a Sonarr trigger of Library Scan the name Setup gives its own. */
    public function testATriggerTheUserMadeUnderSetupsNameIsLeftAloneUntilItIsChecked(): void
    {
        $token = $this->service(ApiTokenService::class)->mint('Mine', [ApiTokenService::SCOPE_TRIGGERS_FIRE])->getValue()['model'];
        self::assertSucceeded($this->service(TriggerRepository::class)->create('Sonarr: Library Scan', 'sonarr', $this->service(TaskRegistry::class)->scanKeyFor('scan'), [], $token->id, true));

        $page = $this->automationPage();

        self::assertStringContainsString('name="trigger[]" value="sonarr" data-setup-trigger>', $page, 'it is not checked');
        self::assertStringContainsString('holds no webhook named Tabularr that calls the trigger <bdi>Sonarr: Library Scan</bdi>. Checked, Save gives that trigger a new token', $page);
        self::assertStringNotContainsString('name="trigger_set[]"', $page);

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], [], []));
        self::assertSame($token->id, $this->triggerTokenId());
        self::assertTrue($this->service(ApiTokenRepository::class)->findById($token->id)->getValue()?->isUsable());
        self::assertSame([], $this->calls);
    }

    /**
     * Setup keeps the task of a trigger that exists, so What Setup Adds names that task, and names
     * Library Scan only for an app whose trigger Setup has yet to make.
     */
    public function testWhatSetupAddsNamesTheTaskOfTheTriggerThatExists(): void
    {
        self::assertStringContainsString('<dt>Task</dt>' . "\n" . '    <dd><span class="option-name">Library Scan</span> on each file it hands over</dd>', $this->automationPage());

        $token = $this->service(ApiTokenService::class)->mint('Mine', [ApiTokenService::SCOPE_TRIGGERS_FIRE])->getValue()['model'];
        self::assertSucceeded($this->service(TriggerRepository::class)->create('Sonarr: Library Scan', 'sonarr', $this->service(TaskRegistry::class)->scanKeyFor('scan-and-update'), [], $token->id, true));

        $page = $this->automationPage();

        self::assertStringContainsString('<span class="option-name">Scan &amp; Update</span> on each file it hands over', $page);
        self::assertStringNotContainsString('<span class="option-name">Library Scan</span> on each file it hands over', $page);
    }

    /** A webhook a user named Tabularr, or another install's, is never rewritten. */
    public function testAWebhookOfSetupsNameThatCallsSomethingElseIsRefused(): void
    {
        $mineId = $this->service(TriggerRepository::class)->create('Sonarr: Clean Subtitle Files', 'sonarr', $this->service(TaskRegistry::class)->scanKeyFor('scan'), [], null, true)->getValue();
        $mine = $this->service(TriggerRepository::class)->getById($mineId)->getValue()->uid;
        foreach (['http://192.168.1.10:7676/hooks/triggers/' . $mine . '/sonarr-clean-subtitle-files', 'http://192.168.1.77:7676/hooks/triggers/900/sonarr-library-scan', 'http://example.invalid/other'] as $url) {
            $this->installedUrl = $url;

            $refused = $this->saveNow('http://192.168.1.10:7676', [], ['sonarr']);

            self::assertTrue($refused->isFailure(), $url);
            self::assertStringContainsString('Sonarr holds a webhook named "Tabularr" that calls ' . $url, $refused->getMessage());
            self::assertSame([], $this->calls);
            self::assertSame(0, $this->service(TriggerRepository::class)->findIdByName('Sonarr: Library Scan')->getValue());
            self::assertSame([], $this->service(ApiTokenRepository::class)->listAll()->getValue(), 'no token is minted');
        }

        // A hook at this install's own address for a trigger it no longer holds is a dead one, and
        // so is one at a trigger's number, which named triggers before their uid.
        $this->installedUrl = 'http://192.168.1.10:7676/hooks/triggers/900/sonarr-library-scan';
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        self::assertCount(1, $this->installs());
    }

    public function testUncheckingASetUpAppTurnsItsTriggerOffAndCheckingItTurnsItOn(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $token = $this->triggerTokenId();
        self::assertStringContainsString('name="trigger[]" value="sonarr" checked data-setup-trigger>', $this->automationPage());
        self::assertStringContainsString('name="trigger_set[]" value="sonarr"', $this->automationPage());

        self::assertSucceeded($this->saveNow('', [], [], ['sonarr']));
        self::assertTrue($this->trigger()->isEnabled, 'a card disabled by a blank address is not an uncheck');

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], [], ['sonarr']));
        self::assertFalse($this->trigger()->isEnabled);
        self::assertSame($token, $this->triggerTokenId());
        $page = $this->automationPage();
        self::assertStringContainsString('name="trigger[]" value="sonarr" data-setup-trigger>', $page, 'the step shows what the save wrote');
        self::assertStringContainsString('Its trigger is off, and Save turns it on.', $page);

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        self::assertTrue($this->trigger()->isEnabled);
        self::assertSame($token, $this->triggerTokenId(), 'the app still holds the same token');
        self::assertCount(1, $this->installs(), 'the webhook was written once');
    }

    /**
     * A person may have given Setup's trigger a task that a trigger can no longer start. Such a
     * trigger stays off whatever its stored switch says, so the step's save says why it cannot
     * turn it on, and never answers that the app already calls its trigger.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('storedSwitches')]
    public function testATriggerWhoseTaskATriggerCannotStartIsRefusedWithTheReason(int $storedSwitch): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $watchHistory = $this->service(TaskRegistry::class)->keyFor(\App\Tasks\System\WatchHistorySaveSystemTask::class);
        $this->db->exec("UPDATE triggers SET task_key = '" . $watchHistory . "', is_enabled = " . $storedSwitch);

        $saved = $this->saveNow('http://192.168.1.10:7676', [], ['sonarr']);

        self::assertTrue($saved->isFailure());
        self::assertStringStartsWith(
            'The trigger "Sonarr: Library Scan" cannot be turned on. A trigger cannot start Save Watch History, because it works on the media servers and not on the files that just changed, so every call from another app would do all of its work again. The trigger stays off, and you can change its task or delete it.',
            \App\Core\Models\ReaderMessage::of($saved),
        );
        self::assertCount(1, $this->installs(), 'the webhook was not written again');
    }

    /** @return iterable<string, array{int}> */
    public static function storedSwitches(): iterable
    {
        yield 'still on in the database, as before the update' => [1];
        yield 'turned off by its first request' => [0];
    }

    public function testAnAppThatDoesNotAnswerIsDrawnAsItIsAndNotWritten(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', ['sonarr' => 'http://172.17.0.1:7676'], ['sonarr']));
        $token = $this->triggerTokenId();
        $this->answers = false;

        $page = $this->automationPage();

        self::assertStringContainsString('name="trigger[]" value="sonarr" disabled>', $page);
        self::assertStringContainsString('<bdi>Sonarr</bdi> did not answer, so Save leaves its trigger and webhook alone.', $page);
        self::assertTrue($this->saveNow('http://192.168.1.10:7676', [], ['sonarr'])->isFailure());
        self::assertSame($token, $this->triggerTokenId());
        self::assertCount(1, $this->service(ApiTokenRepository::class)->listAll()->getValue(), 'no token is minted for an app that does not answer');
    }

    public function testTheTokenShowsNowhere(): void
    {
        [$status, $body] = $this->jsonResponse($this->service(SetupController::class)->saveAutomation($this->post('/setup/automation/save', [
            'app_address' => 'http://192.168.1.10:7676', 'split_addresses' => '0', 'app_ids' => ['sonarr'], 'trigger' => ['sonarr'], 'update_check' => '1',
        ])));

        self::assertSame(200, $status);
        $token = $this->installs()[0]['webhook']->token;
        $events = var_export($this->service(EventBuffer::class)->drain(), true);
        self::assertStringContainsString('Setup added the webhook', $events);
        foreach (['answer' => json_encode($body), 'page' => $this->automationPage(), 'log' => $this->logs(), 'events' => $events] as $place => $text) {
            self::assertStringNotContainsString($token, (string) $text, $place);
        }
    }

    /**
     * Save answers before any app is asked, because each app's webhook is written by a background job
     * of its own. The step shows that Tabularr asks the app while the job runs and what the app did
     * once it ended, and a save while a job of the last one runs changes nothing.
     */
    public function testASaveAnswersAtOnceAndEachAppsResultShowsOnTheStepWhenItsJobEnds(): void
    {
        $this->launcher->hold = true;

        $response = $this->service(SetupController::class)->saveAutomation($this->post('/setup/automation/save', [
            'app_address' => 'http://192.168.1.10:7676', 'split_addresses' => '0', 'app_ids' => ['sonarr'], 'trigger' => ['sonarr'], 'update_check' => '1',
        ]));
        [$status, $body] = $this->jsonResponse($response);

        self::assertSame(200, $status);
        self::assertSame([], $this->installs(), 'the request asked no app');
        self::assertSame('1', $response->getHeaders()[SetupController::WEBHOOK_JOBS_HEADER] ?? null);
        self::assertStringContainsString('Tabularr is setting up the webhook in Sonarr now, and each result shows on this step when it ends.', (string) json_encode($body));
        self::assertSame('http://192.168.1.10:7676', $this->storedAppAddress(), 'what needs no app is saved at once');
        self::assertStringContainsString('Tabularr is asking Sonarr to save its webhook.', $this->automationPage());

        [$again] = $this->jsonResponse($this->service(SetupController::class)->saveAutomation($this->post('/setup/automation/save', [
            'app_address' => 'http://192.168.1.10:7676', 'split_addresses' => '0', 'app_ids' => ['sonarr'], 'trigger' => ['sonarr'], 'update_check' => '1',
        ])));
        self::assertSame(409, $again, 'a save while the last one asks an app changes nothing');
        self::assertSame(['save:0'], $this->launcher->started);

        $run = $this->jobs()->last(SetupWebhookJobKind::Save);
        self::assertNotNull($run);
        $ended = $this->service(SetupWebhookJobRunner::class)->runStep(SetupWebhookJobKind::Save, $run->id, 0);

        self::assertSucceeded($ended);
        self::assertCount(1, $this->installs());
        $this->service(SetupController::class)->automationWebhooks(new Request('GET', '/setup/automation/webhooks'));
        $results = $this->realRenderer->render('partials/setup/automation-webhooks.php', Cast::toStringKeyedArray($this->rendered['partials/setup/automation-webhooks.php']));
        self::assertStringContainsString('Sonarr calls trigger &quot;Sonarr: Library Scan&quot; at http://192.168.1.10:7676.', $results);
        self::assertStringNotContainsString('Tabularr is asking', $results);
        self::assertStringContainsString('Sonarr calls trigger', $this->automationPage(), 'a person who comes back sees the result');
    }

    /**
     * Before a save the list of what Setup adds names the new trigger's ID with a placeholder, so it
     * asks to be drawn again when a job ends, and then shows the saved trigger's own URL.
     */
    public function testWhatSetupAddsShowsTheSavedTriggersUrlOnceItsJobEnded(): void
    {
        $this->launcher->hold = true;
        $before = $this->automationPage();
        self::assertStringContainsString('<var>ID</var>', $before);
        self::assertStringContainsString('hx-get="/setup/automation/adds?app=sonarr" hx-target="this" hx-disinherit="hx-target" hx-trigger="setup-webhooks-updated from:body, live-updates-opened from:body"', $before, 'the list is drawn again when a job ends');

        $this->service(SetupController::class)->saveAutomation($this->post('/setup/automation/save', [
            'app_address' => 'http://192.168.1.10:7676', 'split_addresses' => '0', 'app_ids' => ['sonarr'], 'trigger' => ['sonarr'], 'update_check' => '1',
        ]));
        $run = $this->jobs()->last(SetupWebhookJobKind::Save);
        self::assertNotNull($run);
        self::assertSame(200, $this->service(SetupController::class)->automationAdds(new Request('GET', '/setup/automation/adds', ['app' => 'sonarr']))->getStatusCode());
        $still = $this->realRenderer->render('partials/setup/automation-adds.php', Cast::toStringKeyedArray($this->rendered['partials/setup/automation-adds.php']));
        self::assertStringContainsString('<var>ID</var>', $still, 'no trigger is saved while the job waits');

        self::assertSucceeded($this->service(SetupWebhookJobRunner::class)->runStep(SetupWebhookJobKind::Save, $run->id, 0));
        $this->service(SetupController::class)->automationAdds(new Request('GET', '/setup/automation/adds', ['app' => 'sonarr']));
        $after = $this->realRenderer->render('partials/setup/automation-adds.php', Cast::toStringKeyedArray($this->rendered['partials/setup/automation-adds.php']));

        self::assertStringContainsString('<code>/hooks/triggers/' . $this->trigger()->uid . '/sonarr-library-scan</code>', $after);
        self::assertStringContainsString('http://192.168.1.10:7676', $after);
        self::assertStringNotContainsString('<var>ID</var>', $after);
        self::assertStringNotContainsString('hx-trigger', $after, 'a list that names its trigger is drawn again only with the page');
    }

    /** An app whose job stopped without a word, as after a restart, reads as failed once it would have ended. */
    public function testAJobThatStoppedWithoutAWordReadsAsFailed(): void
    {
        $jobs = $this->jobs();
        $begun = $jobs->begin(SetupWebhookJobKind::Save, [new SetupWebhookJob('sonarr', 'Sonarr', SetupWebhookJob::RUNNING, '', 1000, 0, 'http://192.168.1.10:7676')], now: 1000);
        self::assertNotNull(self::assertSucceeded($begun));

        self::assertTrue($jobs->isRunning(SetupWebhookJobKind::Save, 1000 + SetupWebhookJobs::STALE_SECONDS));
        $late = $jobs->last(SetupWebhookJobKind::Save, 1001 + SetupWebhookJobs::STALE_SECONDS);

        self::assertNotNull($late);
        self::assertFalse($late->isRunning());
        self::assertSame(SetupWebhookJob::FAILED, $late->jobs[0]->state);
        self::assertStringStartsWith('Tabularr stopped waiting for Sonarr, because the job that asked Sonarr ended without a result', $late->jobs[0]->line);
        self::assertNotNull(self::assertSucceeded($jobs->begin(SetupWebhookJobKind::Save, [], now: 1001 + SetupWebhookJobs::STALE_SECONDS)), 'a stopped job holds no new save back');
    }

    /**
     * A job that starts more than a minute after its save could still ask the app once the page read
     * it as stopped and a new save asked the same app, so it ends without asking.
     */
    public function testAJobThatStartsTooLateEndsWithoutAskingTheApp(): void
    {
        $startedAt = time() - SetupWebhookJobs::START_SECONDS - 5;
        $begun = $this->jobs()->begin(SetupWebhookJobKind::Save, [new SetupWebhookJob('sonarr', 'Sonarr', SetupWebhookJob::RUNNING, '', $startedAt, 0, 'http://192.168.1.10:7676')], now: $startedAt);
        $run = self::assertSucceeded($begun);
        self::assertNotNull($run);

        $ended = self::assertSucceeded($this->service(SetupWebhookJobRunner::class)->runStep(SetupWebhookJobKind::Save, $run->id, 0));

        self::assertSame([], $this->asked, 'the app was not asked');
        self::assertSame([], $this->installs());
        self::assertSame(SetupWebhookJob::FAILED, $ended->state);
        self::assertStringStartsWith('Tabularr did not ask Sonarr, because the job that asks it started more than a minute late', $ended->line);
        self::assertSame(SetupWebhookJob::FAILED, $this->jobs()->last(SetupWebhookJobKind::Save)?->jobs[0]->state, 'the record says so');
    }

    public function testSaveCreatesTheTokenTheTriggerAndTheWebhookOnce(): void
    {
        $saved = $this->saveNow('http://192.168.1.10:7676', [], ['sonarr']);

        self::assertSucceeded($saved);
        self::assertSame('http://192.168.1.10:7676', $this->storedAppAddress());
        $triggerId = $this->service(TriggerRepository::class)->findIdByName('Sonarr: Library Scan')->getValue();
        self::assertGreaterThan(0, $triggerId);
        $trigger = $this->service(TriggerRepository::class)->getById($triggerId)->getValue();
        self::assertSame('sonarr', $trigger->source);
        $installs = array_values(array_filter($this->calls, static fn(array $call): bool => $call['kind'] === 'install'));
        self::assertCount(1, $installs);
        $webhook = $installs[0]['webhook'];
        self::assertSame('Tabularr', $webhook->name);
        self::assertSame('http://192.168.1.10:7676/hooks/triggers/' . $trigger->uid . '/sonarr-library-scan', $webhook->url);
        self::assertStringNotContainsString($webhook->token, $webhook->url);
        $token = $this->service(ApiTokenService::class)->verify($webhook->token);
        $model = $token->isSuccess() ? $token->getValue() : self::fail('The token the app was given does not verify: ' . $token->getMessage());
        self::assertSame($trigger->tokenId, $model->id);
        self::assertSame([ApiTokenService::SCOPE_TRIGGERS_FIRE], $model->scopes);

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        self::assertCount(1, array_filter($this->calls, static fn(array $call): bool => $call['kind'] === 'install'), 'an app already calling its trigger is left alone');
    }

    public function testANewAddressRewritesTheWebhookAndRevokesTheOldToken(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $first = $this->triggerTokenId();

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', ['sonarr' => 'http://172.17.0.1:7676'], ['sonarr']));

        $second = $this->triggerTokenId();
        self::assertNotSame($first, $second);
        self::assertStringStartsWith('http://172.17.0.1:7676/hooks/triggers/', $this->installedUrl);
        self::assertTrue($this->service(ApiTokenRepository::class)->findById($first)->getValue()?->isRevoked());
        self::assertSame('http://192.168.1.10:7676', $this->storedAppAddress(), 'Tabularr Address stays the one default');
    }

    /**
     * An app Setup wrote the URL into, which still calls the trigger's number from before trigger
     * URLs named a uid, gets the new URL and a new token, and the trigger stops asking for it to
     * be copied. An app that answers nothing keeps the note for the next pass, and a trigger whose
     * app calls anything else is left for a person.
     */
    public function testTheBackgroundPassWritesTheNewUrlIntoAnAppThatCallsTheOldOne(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $before = $this->trigger();
        $old = '/hooks/triggers/' . $before->id;
        self::assertSucceeded($this->service(TriggerRepository::class)->retireHookPath($before->id, $old));
        $this->calls = [];
        $this->installedUrl = 'http://192.168.1.10:7676' . $old . '/sonarr-library-scan';
        self::assertTrue(self::assertSucceeded($this->service(TriggerRepository::class)->hasRetiredConnectionUrl()));

        $written = self::assertSucceeded($this->service(SetupTriggers::class)->rewriteRetiredUrls());

        self::assertSame(['Sonarr calls trigger "Sonarr: Library Scan" at http://192.168.1.10:7676.'], $written);
        self::assertSame('http://192.168.1.10:7676/hooks/triggers/' . $before->uid . '/sonarr-library-scan', $this->installedUrl);
        self::assertNull($this->trigger()->retiredHookPath);
        self::assertNotSame($before->tokenId, $this->trigger()->tokenId);
        self::assertTrue($this->service(ApiTokenRepository::class)->findById((int) $before->tokenId)->getValue()?->isRevoked());
        self::assertFalse(self::assertSucceeded($this->service(TriggerRepository::class)->hasRetiredConnectionUrl()));

        self::assertSucceeded($this->service(TriggerRepository::class)->retireHookPath($before->id, $old));
        $this->installedUrl = 'http://192.168.1.10:7676/hooks/triggers/' . str_repeat('d', 32) . '/sonarr-library-scan';
        $this->calls = [];
        self::assertSame([], self::assertSucceeded($this->service(SetupTriggers::class)->rewriteRetiredUrls()));
        self::assertSame([], array_values(array_filter($this->calls, static fn(array $call): bool => $call['kind'] === 'install')));
        self::assertSame($old, $this->trigger()->retiredHookPath, 'a person copies it');
    }

    /**
     * After a port change, the webhook Setup added moves to the new port on the same host, with a new
     * token, and the old token is revoked. A second move finds nothing on a former port.
     */
    public function testAPortChangeMovesTheWebhookSetupAddedToTheNewPort(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $before = $this->trigger();
        $this->calls = [];

        $outcome = self::assertSucceeded($this->moveNow([7676], 7677));

        self::assertSame(['moved' => ['Sonarr calls trigger "Sonarr: Library Scan" at http://192.168.1.10:7677.'], 'left' => [], 'held' => [], 'off' => [], 'reached' => ['sonarr']], $outcome);
        self::assertSame('http://192.168.1.10:7677/hooks/triggers/' . $before->uid . '/sonarr-library-scan', $this->installedUrl);
        self::assertNotSame($before->tokenId, $this->trigger()->tokenId);
        self::assertTrue($this->service(ApiTokenRepository::class)->findById((int) $before->tokenId)->getValue()?->isRevoked());

        $this->calls = [];
        self::assertSame(['moved' => [], 'left' => [], 'held' => [], 'off' => [], 'reached' => ['sonarr']], self::assertSucceeded($this->moveNow([7676], 7677)));
        self::assertSame([], $this->calls, 'A webhook already on the new port is not written again.');
        $this->asked = [];
        self::assertSame(['moved' => [], 'left' => [], 'held' => [], 'off' => [], 'reached' => []], self::assertSucceeded($this->moveNow([7676], 7677, ['sonarr'])));
        self::assertSame([], $this->asked, 'An app an earlier move reached is not asked again.');
    }

    /**
     * A webhook that does not call the trigger Setup made, and one on a port Tabularr never served,
     * stay as they are, and an app that does not answer is named so the offer stays.
     */
    public function testAPortChangeMovesNoWebhookSetupDidNotAddAndNamesAnAppThatDidNotAnswer(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $this->calls = [];
        foreach (['http://192.168.1.10:7676/hooks/triggers/' . str_repeat('d', 32) . '/sonarr-library-scan', 'http://192.168.1.10:8080/hooks/triggers/' . $this->trigger()->uid . '/sonarr-library-scan'] as $url) {
            $this->installedUrl = $url;

            self::assertSame(['moved' => [], 'left' => [], 'held' => [], 'off' => [], 'reached' => ['sonarr']], self::assertSucceeded($this->moveNow([7676], 7677)));
            self::assertSame($url, $this->installedUrl);
        }
        self::assertSame([], $this->calls);

        $this->answers = false;
        $outcome = self::assertSucceeded($this->moveNow([7676], 7677));
        self::assertSame([], $outcome['moved']);
        self::assertCount(1, $outcome['left']);
        self::assertStringStartsWith('The webhook in Sonarr was not moved. ', $outcome['left'][0]);
        self::assertSame([], $outcome['reached']);
    }

    /**
     * Settings, Status offers the move while a port change waits and an app has a webhook Setup added,
     * and the move clears the offer once every app answered.
     */
    public function testTheStatusPageOffersTheMoveAndTheMoveEndsTheOffer(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $notice = new PortChangeNotice($this->root . '/runtime/' . PortChangeNotice::FILE_NAME);
        self::assertSucceeded($notice->record(7676, 7677, new \DateTimeImmutable('2026-12-01T12:00:00Z')));
        $move = $this->portMove($notice, HostPlatform::Linux);
        $check = $this->portCheck($notice);

        $issues = $check->issues();

        self::assertCount(1, $issues);
        self::assertSame(SetupWebhookPortHealthCheck::KEY, $issues[0]->key);
        self::assertStringContainsString('Sonarr', $issues[0]->message);
        self::assertStringContainsString('port 7676', $issues[0]->message);
        self::assertSame(SetupWebhookPortMove::URL, $issues[0]->button?->url);
        self::assertSame('Update Webhooks', $issues[0]->button->label);

        $this->answers = false;
        self::assertTrue($this->click($move)->isFailure(), 'An app that does not answer keeps the offer.');
        self::assertCount(1, $check->issues());

        $this->answers = true;
        $moved = $this->click($move);
        self::assertTrue($moved->isSuccess(), $moved->getMessage());
        self::assertStringStartsWith('http://192.168.1.10:7677/', $this->installedUrl);
        self::assertSame([], $check->issues());
        self::assertNull($notice->read());
    }

    /**
     * A move that reaches one app and not another keeps the reached app in the record, so the offer
     * names only the app that is left, and the next click asks only that app and then ends the offer.
     */
    public function testAfterAMoveReachedSomeAppsTheOfferNamesOnlyTheAppsThatAreLeft(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                ['id' => 'radarr', 'name' => 'Radarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'radarr.invalid', 'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr', 'radarr']));
        $notice = new PortChangeNotice($this->root . '/runtime/' . PortChangeNotice::FILE_NAME);
        self::assertSucceeded($notice->record(7676, 7677, new \DateTimeImmutable('2026-12-01T12:00:00Z')));
        $move = $this->portMove($notice, HostPlatform::Linux);
        $check = $this->portCheck($notice);
        self::assertStringContainsString('added to Radarr and Sonarr may still call port 7676', $check->issues()[0]->message);

        $this->answers = false;
        $first = $this->click($move);

        self::assertTrue($first->isFailure(), 'Sonarr did not answer, so the offer stays.');
        self::assertStringStartsWith('http://192.168.1.10:7677/', $this->otherUrls['radarr']);
        self::assertSame(['radarr'], $notice->read()['reached'] ?? null);
        $this->asked = [];
        $issues = $check->issues();
        self::assertCount(1, $issues);
        self::assertStringContainsString(NameMark::fromStars('the webhook that *Setup*\'s Automation step added to Sonarr may still call port 7676'), $issues[0]->message);
        self::assertStringNotContainsString('Radarr', $issues[0]->message . $issues[0]->button?->detail . $issues[0]->button?->workingNote);
        self::assertSame([], $this->asked, 'the item reads the record and asks no app');

        $this->answers = true;
        $second = $this->click($move);

        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame(['sonarr'], array_values(array_unique($this->asked)), 'the app the first click reached is not asked again');
        self::assertStringStartsWith('http://192.168.1.10:7677/', $this->installedUrl);
        self::assertSame([], $check->issues());
        self::assertNull($notice->read());
    }

    /**
     * Each app can take up to 40 seconds to test an address before it saves, so a save or a move that asks
     * many apps runs each app as a step of its own, which starts with the whole time limit, or with as long
     * as one app's waits can take when the limit is shorter. Without it, apps that answered slowly used up
     * the limit, or one app outlasted a limit under 40 seconds, and the request ended with an empty error
     * page partway through an app, and that app's trigger was left on a token no app held.
     */
    public function testEachAppOfASaveAndOfAMoveStartsWithTheWholeTimeLimit(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                ['id' => 'radarr', 'name' => 'Radarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'radarr.invalid', 'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
        $test = $this;
        $this->replace(RequestTimeLimit::class, new class ($test) extends RequestTimeLimit {
            public function __construct(private readonly SetupAutomationTest $test) {}

            public function step(int $stepSeconds, \Closure $step): mixed
            {
                $this->test->recordRestart($stepSeconds);

                return $step();
            }
        });

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr', 'radarr']));

        self::assertSame(['restart', 'install sonarr', 'restart', 'install radarr'], $this->order);

        $this->order = [];
        self::assertSucceeded($this->moveNow([7676], 7677));

        // The move walks the triggers in their own order, so only the pairs are compared.
        $pairs = array_chunk($this->order, 2);
        sort($pairs);
        self::assertSame([['restart', 'install radarr'], ['restart', 'install sonarr']], $pairs);
    }

    /**
     * An app whose own test of the new port gets no answer saves nothing, and the move names it apart
     * from an app that could not be asked, because a firewall holds it rather than the app.
     */
    public function testAnAppWhoseTestOfTheNewPortGoesUnansweredIsHeld(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $before = $this->trigger();
        $this->installTimesOut = true;

        $outcome = self::assertSucceeded($this->moveNow([7676], 7677));

        self::assertSame(['moved' => [], 'left' => [], 'held' => ['Sonarr'], 'off' => [], 'reached' => []], $outcome);
        self::assertSame($before->tokenId, $this->trigger()->tokenId, 'the trigger keeps the token the app still sends');
        self::assertStringStartsWith('http://192.168.1.10:7676/', $this->installedUrl);
    }

    /**
     * An app that saved the moved webhook after Tabularr stopped waiting holds the new token, which
     * Tabularr took back, so its imports are refused. Its webhook already names the new port, and the
     * next click writes it again with a token the trigger accepts, and the click after that writes nothing.
     */
    public function testAWebhookAnAppSavedAfterTheWaitIsWrittenAgainByTheNextMove(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $this->installTimesOut = true;
        $this->savesLate = true;

        self::assertSame(['Sonarr'], self::assertSucceeded($this->moveNow([7676], 7677))['held']);
        self::assertStringStartsWith('http://192.168.1.10:7677/', $this->installedUrl, 'the app saved the webhook after the wait');

        $this->installTimesOut = false;
        $this->savesLate = false;
        $this->calls = [];
        $outcome = self::assertSucceeded($this->moveNow([7676], 7677));

        self::assertSame(['Sonarr calls trigger "Sonarr: Library Scan" at http://192.168.1.10:7677.'], $outcome['moved']);
        self::assertSame(['sonarr'], $outcome['reached']);
        self::assertCount(1, $this->installs());
        self::assertTrue($this->service(ApiTokenRepository::class)->findById($this->triggerTokenId())->getValue()?->isUsable());

        $this->calls = [];
        self::assertSame([], self::assertSucceeded($this->moveNow([7676], 7677))['moved']);
        self::assertSame([], $this->calls, 'a webhook written again is left alone afterwards');
    }

    /** The same holds for a save of the Automation step that ran out the wait: the next save writes the webhook again. */
    public function testAWebhookAnAppSavedAfterTheWaitIsWrittenAgainByTheNextSave(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $this->installTimesOut = true;
        $this->savesLate = true;

        self::assertTrue($this->saveNow('http://192.168.1.10:7677', [], ['sonarr'])->isFailure());
        self::assertStringStartsWith('http://192.168.1.10:7677/', $this->installedUrl);

        $this->installTimesOut = false;
        $this->savesLate = false;
        $this->calls = [];
        $lines = self::assertSucceeded($this->saveNow('http://192.168.1.10:7677', [], ['sonarr']));

        self::assertContains('Sonarr calls trigger "Sonarr: Library Scan" at http://192.168.1.10:7677.', $lines);
        self::assertCount(1, $this->installs());

        $this->calls = [];
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7677', [], ['sonarr']));
        self::assertSame([], $this->calls, 'a webhook written again is left alone afterwards');
    }

    /**
     * A connection that is turned off keeps the offer: the move does not ask it and says why, and the
     * offer stays, without a button while it is the only app left, until the connection is on again
     * and its webhook moved.
     */
    /**
     * The note says to try again right after the app that did not answer, so "that app" names it
     * rather than the app whose connection is turned off.
     */
    public function testTheNoteAsksToTryAgainBeforeItNamesATurnedOffApp(): void
    {
        $this->setRadarrEnabled(true);
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr', 'radarr']));
        $this->setRadarrEnabled(false);
        $notice = new PortChangeNotice($this->root . '/runtime/' . PortChangeNotice::FILE_NAME);
        self::assertSucceeded($notice->record(7676, 7677, new \DateTimeImmutable('2026-12-01T12:00:00Z')));
        $this->answers = false;

        $said = $this->click($this->portMove($notice, HostPlatform::Linux))->getMessage();

        $tryAgain = strpos($said, 'Try again once that app answers.');
        $off = strpos($said, 'The webhook in Radarr was not moved, because the connection to Radarr is turned off');
        self::assertNotFalse($tryAgain, $said);
        self::assertNotFalse($off, $said);
        self::assertLessThan($off, $tryAgain, $said);
    }

    public function testATurnedOffAppKeepsTheOfferUntilItIsOnAndMoved(): void
    {
        $this->setRadarrEnabled(true);
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr', 'radarr']));
        $this->setRadarrEnabled(false);
        $notice = new PortChangeNotice($this->root . '/runtime/' . PortChangeNotice::FILE_NAME);
        self::assertSucceeded($notice->record(7676, 7677, new \DateTimeImmutable('2026-12-01T12:00:00Z')));
        $move = $this->portMove($notice, HostPlatform::Linux);
        $check = $this->portCheck($notice);
        $connections = \App\Core\Utils\SettingsPath::Connections->value;

        $before = $check->issues();
        self::assertCount(1, $before);
        self::assertStringContainsString(NameMark::fromStars('the webhooks that *Setup*\'s Automation step added to Radarr and Sonarr may still call port 7676'), $before[0]->message);
        self::assertStringContainsString(NameMark::fromStars('*Update Webhooks* asks Sonarr and moves only the webhook *Setup* added to port 7677.'), $before[0]->message);
        self::assertStringContainsString('The connection to Radarr is turned off on ' . NameMark::of($connections) . NameMark::fromStars(', so *Update Webhooks* does not ask Radarr until the connection is turned on again.'), $before[0]->message);
        self::assertNotNull($before[0]->button);

        $first = $this->click($move);

        self::assertTrue($first->isFailure(), 'the offer stays for Radarr');
        self::assertStringContainsString("The webhook in Radarr was not moved, because the connection to Radarr is turned off on {$connections}. Turn it on there, and Update Webhooks moves it.", $first->getMessage());
        self::assertStringStartsWith('http://192.168.1.10:7677/', $this->installedUrl);
        self::assertStringStartsWith('http://192.168.1.10:7676/', $this->otherUrls['radarr'] ?? '');
        self::assertSame(['sonarr'], $notice->read()['reached'] ?? null);
        $left = $check->issues();
        self::assertCount(1, $left);
        self::assertStringContainsString(NameMark::fromStars('the webhook that *Setup*\'s Automation step added to Radarr may still call port 7676'), $left[0]->message);
        self::assertStringContainsString(NameMark::fromStars('Once the connection is turned on again, this item offers *Update Webhooks*, which moves the webhook to port 7677.'), $left[0]->message);
        self::assertNull($left[0]->button, 'nothing to ask while the only app left is off');

        $this->setRadarrEnabled(true);
        self::assertNotNull($check->issues()[0]->button);
        $second = $this->click($move);

        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertStringStartsWith('http://192.168.1.10:7677/', $this->otherUrls['radarr']);
        self::assertSame([], $check->issues());
        self::assertNull($notice->read());
    }

    private function setRadarrEnabled(bool $enabled): void
    {
        $this->changeConfig(static function (array $document) use ($enabled): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                ['id' => 'radarr', 'name' => 'Radarr', 'type' => 'sonarr', 'enabled' => $enabled,
                    'address' => 'radarr.invalid', 'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
    }

    /**
     * The note of a held move names the app and the port and says that the app tests the port before
     * it saves, and on Windows it says that the installer moves the firewall rule and gives the command.
     */
    public function testTheNoteOfAHeldMoveNamesTheAppThePortAndOnWindowsTheInstaller(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $notice = new PortChangeNotice($this->root . '/runtime/' . PortChangeNotice::FILE_NAME);
        self::assertSucceeded($notice->record(7676, 7677, new \DateTimeImmutable('2026-12-01T12:00:00Z')));
        $this->installTimesOut = true;
        $held = 'The webhook in Sonarr was not moved, because Sonarr did not save it within 40 seconds. '
            . "Sonarr sends a test message to Tabularr's new port 7677 before it saves a webhook, and that message got no answer, "
            . 'which is what happens when a firewall on the computer that runs Tabularr does not allow port 7677.';

        $linux = $this->click($this->portMove($notice, HostPlatform::Linux));

        self::assertTrue($linux->isFailure());
        self::assertSame($held . ' Click Update Webhooks again once port 7677 is allowed.', $linux->getMessage());

        $windows = $this->click($this->portMove($notice, HostPlatform::Windows));

        self::assertTrue($windows->isFailure());
        self::assertSame(
            $held . ' The Windows Firewall rule named Tabularr may still allow only the old port. Running the Tabularr installer again '
            . 'moves the rule to port 7677, or an administrator runs this command in PowerShell: Set-NetFirewallRule -DisplayName Tabularr -LocalPort 7677. '
            . 'Click Update Webhooks again once port 7677 is allowed.',
            $windows->getMessage(),
        );
        self::assertNotNull($notice->read(), 'the offer stays');
    }

    /**
     * A second click, or a click after a reload, while a job of a move still runs asks no app and moves
     * nothing, and the offer drawn meanwhile shows the move at work with its button disabled.
     */
    public function testAMoveWhileAnotherRunsMovesNothingAndTheOfferShowsItAtWork(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $notice = new PortChangeNotice($this->root . '/runtime/' . PortChangeNotice::FILE_NAME);
        self::assertSucceeded($notice->record(7676, 7677, new \DateTimeImmutable('2026-12-01T12:00:00Z')));
        $check = $this->portCheck($notice);
        self::assertFalse($check->issues()[0]->button?->running);
        $move = $this->portMove($notice, HostPlatform::Linux);
        $this->launcher->hold = true;
        $first = $move->move();
        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertSame("Tabularr is asking Sonarr to move its webhook to port 7677. Each app's result shows here when it ends.", $first->getMessage());
        $this->calls = [];

        $second = $move->move();
        $drawn = $check->issues();

        self::assertFalse($second->isSuccess());
        self::assertSame(SetupWebhookPortMove::ALREADY_MOVING, $second->getMessage());
        self::assertSame(['move:0'], $this->launcher->started, 'the second click started no job');
        self::assertSame([], $this->calls, 'no app was asked');
        self::assertNotNull($notice->read());
        self::assertTrue($drawn[0]->button?->running);
        self::assertSame('Updating Webhooks…', $drawn[0]->button->workingLabel);
        self::assertStringContainsString('Tabularr is asking Sonarr to move its webhook now.', $drawn[0]->button->workingNote);
        self::assertStringContainsString("Each app's result shows here when it ends", $drawn[0]->button->workingNote);
    }

    /** The move of the test's own record, as a host of `$platform` makes it. */
    private function portMove(PortChangeNotice $notice, HostPlatform $platform): SetupWebhookPortMove
    {
        $runner = null;
        $this->launcher = new InlineSetupWebhookJobLauncher(static function () use (&$runner): SetupWebhookJobRunner {
            self::assertInstanceOf(SetupWebhookJobRunner::class, $runner);

            return $runner;
        });
        $runner = new SetupWebhookJobRunner(
            $this->jobs(),
            $this->launcher,
            $this->service(SetupTriggers::class),
            $notice,
            $this->service(\App\Realtime\Mercure\MercurePublisher::class),
            $this->service(\App\Core\Utils\ResultHandler::class),
            $this->service(\App\Core\Logging\LoggerInterface::class),
        );

        return new SetupWebhookPortMove($notice, $this->service(SetupTriggers::class), $this->service(\App\Core\Utils\ResultHandler::class), $this->portLock(), $runner, $this->jobs(), $platform);
    }

    /** The record of the webhook jobs, in the test's own runtime folder. */
    private function jobs(): SetupWebhookJobs
    {
        return new SetupWebhookJobs($this->root . '/runtime');
    }

    /** The lock a move holds, in the test's own runtime folder. */
    private function portLock(): WebhookPortMoveLock
    {
        return WebhookPortMoveLock::in($this->root . '/runtime');
    }

    /** With no webhook Setup added, a port change offers nothing, because there is nothing to move. */
    public function testAPortChangeOffersNothingWithoutAWebhookSetupAdded(): void
    {
        $notice = new PortChangeNotice($this->root . '/runtime/' . PortChangeNotice::FILE_NAME);
        self::assertSucceeded($notice->record(7676, 7677, new \DateTimeImmutable('2026-12-01T12:00:00Z')));

        self::assertSame([], $this->portCheck($notice)->issues());
    }

    /** The offer on Settings, Status, built on the test's own record of the port change. */
    private function portCheck(PortChangeNotice $notice): SetupWebhookPortHealthCheck
    {
        return new SetupWebhookPortHealthCheck(
            $notice,
            $this->service(TriggerRepository::class),
            $this->service(\App\Connections\Registry\ConnectionRegistry::class),
            $this->service(\App\Core\Utils\ResultHandler::class),
            $this->jobs(),
        );
    }

    /** Nothing Setup made is named by the connection's name, so a rename loses none of it. */
    public function testARenamedConnectionKeepsItsTriggerAndWebhook(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $token = $this->triggerTokenId();
        $this->renameConnection('sonarr', 'Shows');

        $page = $this->automationPage();

        self::assertStringContainsString('name="trigger[]" value="sonarr" checked data-setup-trigger>', $page);
        self::assertStringContainsString('name="trigger_set[]" value="sonarr"', $page);
        self::assertStringContainsString('/hooks/triggers/' . $this->trigger()->uid . '/sonarr-library-scan</code>', $page, 'the card shows the URL the app holds');

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        self::assertCount(1, $this->installs(), 'the app already calls its trigger');
        self::assertSame($token, $this->triggerTokenId());

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', ['sonarr' => 'http://172.17.0.1:7676'], ['sonarr']));
        self::assertSame('http://172.17.0.1:7676/hooks/triggers/' . $this->trigger()->uid . '/sonarr-library-scan', $this->installedUrl, 'a new address rewrites the same webhook');
        self::assertCount(1, $this->service(TriggerRepository::class)->listAll()->getValue());

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], [], ['sonarr']));
        self::assertFalse($this->trigger()->isEnabled, 'an uncheck turns the same trigger off');
    }

    public function testARenamedTriggerStaysSetups(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $trigger = $this->trigger();
        self::assertSucceeded($this->service(TriggerRepository::class)->update($trigger->id, 'Shows as they land', $trigger->source, $trigger->taskKey, [], $trigger->tokenId));

        self::assertStringContainsString('name="trigger[]" value="sonarr" checked data-setup-trigger>', $this->automationPage());
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        self::assertCount(1, $this->installs());
        self::assertSame('Shows as they land', $this->service(TriggerRepository::class)->getById($trigger->id)->getValue()->name);
    }

    /** A second Sonarr that takes the first one's old name gets a trigger of its own. */
    public function testAConnectionThatTakesARenamedOnesNameGetsItsOwnTrigger(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $first = $this->trigger();
        $this->renameConnection('sonarr', 'Shows');
        $this->changeConfig(static function (array $document): array {
            $connections = is_array($document['connections'] ?? null) ? $document['connections'] : [];
            $connections[] = ['id' => 'sonarr_two', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                'address' => 'sonarr-two.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'];

            return [...$document, 'connections' => $connections];
        });
        $this->installedUrl = '';

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr_two']));

        $all = [];
        foreach ($this->service(TriggerRepository::class)->listAll()->getValue() as $trigger) {
            $all[$trigger->name] = $trigger->connectionKey;
        }
        self::assertSame(['Sonarr: Library Scan' => 'sonarr', 'Sonarr: Library Scan 2' => 'sonarr_two'], $all);
        self::assertSame($first->tokenId, $this->triggerTokenId(), "the first one's token is untouched");
        self::assertStringEndsWith('/sonarr-library-scan-2', $this->installedUrl);
    }

    /** A connection removed and added again holds nothing, so the trigger goes with its name. */
    public function testATriggerOfARemovedConnectionGoesToTheOneAddedUnderItsName(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $trigger = $this->trigger();
        $this->changeConfig(static fn(array $document): array => [...$document, 'connections' => [
            ['id' => 'sonarr_again', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true, 'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
        ]]);

        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr_again']));

        self::assertCount(1, $this->installs());
        $kept = $this->service(TriggerRepository::class)->getById($trigger->id)->getValue();
        self::assertSame(['sonarr_again', $trigger->tokenId], [$kept->connectionKey, $kept->tokenId]);
    }

    /** A trigger that cannot be read is not a missing one, so the save makes no second. */
    public function testATriggerThatCannotBeReadIsNotMadeAgain(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        $this->installedUrl = '';
        $this->db->exec('ALTER TABLE triggers RENAME COLUMN connection_config_key TO hidden_key');

        foreach ([[['sonarr'], []], [[], ['sonarr']]] as [$checked, $set]) {
            $refused = $this->saveNow('http://192.168.1.10:7676', [], $checked, $set);

            self::assertTrue($refused->isFailure());
            self::assertStringContainsString('The trigger for Sonarr could not be read', $refused->getMessage());
        }
        $this->db->exec('ALTER TABLE triggers RENAME COLUMN hidden_key TO connection_config_key');
        self::assertCount(1, $this->service(TriggerRepository::class)->listAll()->getValue());
        self::assertTrue($this->trigger()->isEnabled);
        self::assertCount(1, $this->installs());
    }

    /**
     * The app's test of the webhook carries the token, so Setup proves the address with the check
     * code first: an address where another server answers, or nothing does, gets no token, and
     * Setup makes no trigger and writes nothing to the app.
     */
    public function testSaveSendsATokenOnlyToAnAddressTheCheckCodeProved(): void
    {
        foreach ([MediaManagerWebhookReach::Refused, MediaManagerWebhookReach::NoAnswer] as $reach) {
            $this->calls = [];
            $this->checkReach = $reach;

            $refused = $this->saveNow('http://192.168.1.10:7676', [], ['sonarr']);

            self::assertTrue($refused->isFailure(), $reach->value);
            self::assertSame(['check'], array_column($this->calls, 'kind'), 'only the check, with its code, reached the app');
            self::assertStringContainsString('Sonarr tried http://192.168.1.10:7676 and ' . AppReachCheck::reachLabel($reach->value) . NameMark::fromStars(', so *Setup* sent Sonarr no token'), $refused->getMessage());
            self::assertSame([], $this->service(TriggerRepository::class)->listAll()->getValue());
        }
        foreach ($this->service(ApiTokenRepository::class)->listAll()->getValue() as $token) {
            self::assertTrue($token->isInternal(), 'no token was made for the app');
        }

        $this->checkReach = MediaManagerWebhookReach::Reached;
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], ['sonarr']));
        self::assertSame(['check', 'check', 'install'], array_column($this->calls, 'kind'));
    }

    /**
     * A server that answers every request with a success passes the app's own test, so Setup hands
     * over a token only when this install's hook received the check code.
     */
    public function testSaveSendsNoTokenToAnAddressWhereEveryRequestSucceeds(): void
    {
        $this->hookReceives = false;

        $refused = $this->saveNow('http://192.168.1.10:7676', [], ['sonarr']);

        self::assertTrue($refused->isFailure());
        self::assertSame(['check'], array_column($this->calls, 'kind'), 'only the check, with its code, reached the app');
        self::assertStringContainsString('Sonarr tried http://192.168.1.10:7676 and ' . AppReachCheck::reachLabel(MediaManagerWebhookReach::Refused->value) . NameMark::fromStars(', so *Setup* sent Sonarr no token'), $refused->getMessage());
        self::assertSame([], $this->service(TriggerRepository::class)->listAll()->getValue());
    }

    /** Hands the check's code to this install's hook, as the app's test does when it reaches Tabularr. */
    public function hookAccepts(MediaManagerWebhook $webhook): void
    {
        $this->service(AddressCheckCode::class)->accept($webhook->token);
    }

    public function testAWebhookTheAppRefusesLeavesNoTriggerAndNoUsableToken(): void
    {
        $this->installSucceeds = false;

        $refused = $this->saveNow('http://192.168.1.10:7676', [], ['sonarr']);

        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('Sonarr saved no webhook', $refused->getMessage());
        self::assertSame(0, $this->service(TriggerRepository::class)->findIdByName('Sonarr: Library Scan')->getValue());
        foreach ($this->service(ApiTokenRepository::class)->listAll()->getValue() as $token) {
            self::assertFalse($token->isUsable() && !$token->isInternal(), 'the token minted for the refused webhook is revoked');
        }
    }

    public function testASaveThatPostsNoTabularrAddressKeepsTheOneStoredSinceTheStepOpened(): void
    {
        // The step opened while no address was stored, so it only proposed the browser's. The
        // address was then saved somewhere else, and the step is left with a schedule changed.
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], []));
        // The next request reads the settings again, as every request does.
        self::assertSame('http://192.168.1.10:7676', $this->storedAppAddress());

        [$status] = $this->jsonResponse($this->service(SetupController::class)->saveAutomation($this->post('/setup/automation/save', [
            'library_scan' => SetupSchedules::OFF, 'split_addresses' => '0', 'app_ids' => ['sonarr'], 'update_check' => '1',
        ])));

        self::assertSame(200, $status);
        self::assertSame('http://192.168.1.10:7676', $this->storedAppAddress(), 'an address the step did not post is not cleared');
        self::assertFalse($this->schedule(SetupSchedules::LIBRARY_SCAN)['enabled'], 'what the person changed is saved');
    }

    public function testASaveThatPostsAnEmptyTabularrAddressClearsIt(): void
    {
        self::assertSucceeded($this->saveNow('http://192.168.1.10:7676', [], []));
        self::assertSame('http://192.168.1.10:7676', $this->storedAppAddress());

        [$status] = $this->jsonResponse($this->service(SetupController::class)->saveAutomation($this->post('/setup/automation/save', [
            'app_address' => '', 'split_addresses' => '0', 'app_ids' => ['sonarr'], 'update_check' => '1',
        ])));

        self::assertSame(200, $status);
        self::assertSame('', $this->storedAppAddress(), 'a person who emptied the field cleared the address');
    }

    public function testATriggerNeedsAppAddress(): void
    {
        $refused = $this->saveNow('', [], ['sonarr']);

        self::assertTrue($refused->isFailure());
        self::assertSame([], $this->calls);
    }

    public function testTheCheckSendsTheAppsTestToTheCheckHookWithACodeNotAToken(): void
    {
        $results = $this->service(SetupTriggers::class)->check(['sonarr' => 'http://192.168.1.10:7676/']);

        self::assertSame([['name' => 'Sonarr', 'logo' => 'sonarr', 'address' => 'http://192.168.1.10:7676', 'reach' => 'reached', 'detail' => '']], $results);
        self::assertSame('check', $this->calls[0]['kind']);
        self::assertSame('http://192.168.1.10:7676/hooks/check', $this->calls[0]['webhook']->url);
        self::assertSame(0, count($this->service(ApiTokenRepository::class)->listAll()->getValue()), 'the check mints no token');
    }

    /** Tabularr Address as config.json holds it, read again the way the next request reads it. */
    private function storedAppAddress(): string
    {
        $this->changeConfig(static fn(array $document): array => $document);

        return $this->service(Config::class)->fileSettingString(AppAddress::KEY);
    }

    private function triggerTokenId(): int
    {
        return (int) $this->trigger()->tokenId;
    }

    private function trigger(): Trigger
    {
        $id = $this->service(TriggerRepository::class)->findIdByName('Sonarr: Library Scan')->getValue();

        return $this->service(TriggerRepository::class)->getById($id)->getValue();
    }

    private function renameConnection(string $id, string $name): void
    {
        $this->changeConfig(static function (array $document) use ($id, $name): array {
            $connections = [];
            foreach (is_array($document['connections'] ?? null) ? $document['connections'] : [] as $key => $connection) {
                $connection = Cast::toStringKeyedArray($connection);
                $connections[$key] = ($connection['id'] ?? $key) === $id ? [...$connection, 'name' => $name] : $connection;
            }

            return [...$document, 'connections' => $connections];
        });
    }

    /** The Automation step opened again, as the visitor reads it. */
    private function automationPage(): string
    {
        $response = $this->service(SetupController::class)->show(new Request('GET', '/setup/automation', [], ['host' => '192.168.1.10:7676'], [], ['step' => 'automation']));
        self::assertSame(200, $response->getStatusCode());

        return $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
    }

    /** @return array{enabled: bool, interval: int, unit: string, anchor: ?string} */
    private function schedule(string $systemKey): array
    {
        $schedule = $this->service(ScheduleRepository::class)->getBySystemKey($systemKey)->getValue();

        return ['enabled' => $schedule->enabled, 'interval' => $schedule->intervalValue, 'unit' => $schedule->intervalUnit, 'anchor' => $schedule->anchorTime];
    }

    private function fakeSonarr(): MediaManagerWebhookSetup
    {
        return new class ($this) implements MediaManagerWebhookSetup {
            public function __construct(private readonly SetupAutomationTest $test) {}

            public function types(): array
            {
                return ['sonarr'];
            }

            public function checkedEvents(string $type): array
            {
                return ['On File Import', 'On File Upgrade', 'On Rename'];
            }

            public function check(Connection $connection, MediaManagerWebhook $webhook): Result
            {
                $this->test->record('check', $connection, $webhook);
                if ($this->test->checkReach === MediaManagerWebhookReach::Reached && $this->test->hookReceives) {
                    $this->test->hookAccepts($webhook);
                }

                return Result::successWithObject(new MediaManagerWebhookCheck($this->test->checkReach));
            }

            public function install(Connection $connection, MediaManagerWebhook $webhook): Result
            {
                $this->test->record('install', $connection, $webhook);

                return $this->test->installAnswer($webhook, $connection);
            }

            public function installedUrl(Connection $connection, string $name): Result
            {
                return $this->test->answersInstalled($connection);
            }

            public function webhooks(Connection $connection): Result
            {
                return Result::successWithArray([], 'Setup lists no webhooks.', LogLevel::Debug);
            }

            public function remove(Connection $connection, int $id, string $name): Result
            {
                return Result::success('Setup removes no webhook.');
            }
        };
    }

    /**
     * The installs among the calls to the fake apps, which carry the token, without the checks
     * before them, which carry the check code.
     *
     * @return list<array{kind: string, connection: string, webhook: MediaManagerWebhook}>
     */
    private function installs(): array
    {
        return array_values(array_filter($this->calls, static fn(array $call): bool => $call['kind'] === 'install'));
    }

    /** Records a call to the fake Sonarr. */
    public function record(string $kind, Connection $connection, MediaManagerWebhook $webhook): void
    {
        $this->calls[] = ['kind' => $kind, 'connection' => $connection->id, 'webhook' => $webhook];
        if ($kind === 'install') {
            $this->order[] = 'install ' . $connection->id;
        }
    }

    /** Records a restart of the request's time limit among the calls to the fake apps. */
    public function recordRestart(int $stepSeconds): void
    {
        self::assertGreaterThanOrEqual(
            3 * SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS + SettingsRegistry::SERVARR_WEBHOOK_TEST_TIMEOUT_SECONDS,
            $stepSeconds,
            'a step lasts at least as long as the reads and the write of one app can wait',
        );
        self::assertGreaterThanOrEqual(
            2 * SettingsRegistry::BAZARR_API_TIMEOUT_SECONDS + SettingsRegistry::INTERACTIVE_PROBE_TIMEOUT_SECONDS,
            $stepSeconds,
            'and as long as the read and the write of Bazarr with Tabularr\'s own check of the address',
        );
        $this->order[] = 'restart';
    }

    /**
     * The fake Sonarr's answer to an install, as the test set it up.
     *
     * @return Result<null>
     */
    public function installAnswer(MediaManagerWebhook $webhook, ?Connection $connection = null): Result
    {
        if ($this->installTimesOut) {
            if ($this->savesLate) {
                $this->installedUrl = $webhook->url;
            }

            return Result::dependencyFailure('Sonarr did not save the webhook within 40 seconds.')->withFailureReason(MediaManagerWebhookSaveFailure::TestUnanswered);
        }
        if (!$this->installSucceeds) {
            return Result::invalidArgumentFailure('Sonarr saved no webhook, because its test got no answer from ' . UrlRedactor::redact($webhook->url) . '.');
        }
        if ($connection?->id !== 'radarr') {
            $this->installedUrl = $webhook->url;
        } else {
            $this->otherUrls[$connection->id] = $webhook->url;
        }

        return Result::success();
    }

    /**
     * The webhook URL the fake Sonarr holds, or no answer.
     *
     * @return Result<string>
     */
    public function answersInstalled(?Connection $connection = null): Result
    {
        $id = $connection === null ? 'sonarr' : $connection->id;
        $this->asked[] = $id;
        if ($id === 'radarr') {
            return Result::successWithString($this->otherUrls[$id] ?? '');
        }

        return $this->answers ? Result::successWithString($this->installedUrl) : Result::dependencyFailure('Tabularr could not ask Sonarr to list its connections, because it did not answer.');
    }
}
