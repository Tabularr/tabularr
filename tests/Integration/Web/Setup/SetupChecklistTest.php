<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Auth\UserRepository;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Deployment\ListenScope;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Lifecycle\InstallShape;
use App\Core\Process\ExternalTool;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Watch\WatcherCapability;
use App\Scheduling\ScheduleSeeder;
use App\Web\Config\AppDestination;
use App\Web\Config\Feature;
use App\Web\Config\SettingsDestination;
use App\Web\Controllers\SetupController;
use App\Web\Http\Request;
use App\Web\Presenters\AppLink;
use App\Web\Setup\SetupChecklist;
use App\Web\Setup\SetupLine;
use App\Web\Setup\SetupMark;
use App\Web\Setup\SetupSavedSteps;
use App\Web\Setup\SetupStep;
use Tests\Support\AssertsResults;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The setup checklist reads each line from the real settings of a disposable install, and the
 * setup page renders it.
 */
final class SetupChecklistTest extends SettingsControllerFixture
{
    use AssertsResults;

    public function testAFreshInstallListsEveryPartWithNothingSetUp(): void
    {
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());

        $lines = $this->lines();

        self::assertSame(
            ['Theme', 'Connections', 'Libraries', 'Sign-In', 'Changes to Files', 'Trash Folder', 'Media Tools', 'Library Scan', 'Triggers', 'Backups and Updates', 'New Subtitles', 'Title Matching', 'Media Server Matching', 'Online Presets', 'First Scan'],
            array_keys($lines),
        );
        self::assertLine($lines['Theme'], SetupMark::Done, 'Light', 'Light backgrounds everywhere');
        self::assertLine($lines['Connections'], SetupMark::Todo, 'None added', 'Provider Language English (United States)');
        self::assertLine($lines['Libraries'], SetupMark::Todo, 'None added', 'Each library is a set of folders Tabularr scans');
        self::assertLine($lines['Sign-In'], SetupMark::Todo, 'Off, Local Network Only', 'No password set, so anyone who can reach Tabularr opens it');
        self::assertLine($lines['Changes to Files'], SetupMark::Done, 'Read Only', 'Tasks Outside Libraries Refused');
        // With no media manager or media server, Get Recent Changes from Managers and Servers has nothing to ask, so the line leaves it out.
        self::assertLine($lines['Library Scan'], SetupMark::Done, 'Daily at 02:00', 'Folder watching off');
        self::assertLine($lines['Triggers'], SetupMark::Done, 'None needed', 'Sonarr, Radarr, and Lidarr call a trigger, and none is connected and on');
        self::assertLine($lines['Backups and Updates'], SetupMark::Done, 'Backups every 3 days, update check daily', 'Newest 4 backups kept');
        self::assertLine($lines['New Subtitles'], SetupMark::Done, 'On', 'The New Subtitles page lists each subtitle that arrives, so that you can check that it is in sync with its video before you watch');
        self::assertLine($lines['Title Matching'], SetupMark::Done, 'On', 'Tabularr finds the TVDB and TMDB record of each movie and series that no app names an ID for, and asks you on the Metadata Matches page about each one it is not sure of');
        self::assertSame(SetupStep::Features, $lines['Title Matching']->step);
        // A fresh install has no media server, so the line says what the feature needs, as the Features step does.
        self::assertLine($lines['Media Server Matching'], SetupMark::Done, 'Needs a media server', '');
        self::assertSame('/settings/metadata#title-matching', $lines['Media Server Matching']->destinationUrl());
        self::assertLine($lines['Online Presets'], SetupMark::Done, 'On', rtrim(Feature::OnlinePresets->lead(), '.'));
        self::assertSame('/settings/media-table#presets', $lines['Online Presets']->destinationUrl());
        self::assertLine($lines['First Scan'], SetupMark::Todo, 'Not run', 'No library exists yet');
        self::assertSame(SetupStep::FirstScan, $lines['First Scan']->step);
        self::assertSame(AppDestination::Tasks, $lines['First Scan']->destination);
        self::assertSame('Tasks', $lines['First Scan']->destinationLabel());
        self::assertSame('/settings/general#safety', $lines['Changes to Files']->destinationUrl());
    }

    /**
     * While no media server is usable, the Media Server Matching line and its short state on the
     * rail say what the feature needs, in the sentence the Features step shows, which names a
     * server that has no API key. The line then opens the Connections page, where the key is
     * entered, and every other time the settings of the feature. The switches stay on, and once a
     * server is usable the line says what it says with one.
     */
    public function testMediaServerMatchingSaysWhatItNeedsUntilAServerIsUsable(): void
    {
        $plex = ['id' => 'plex', 'name' => 'Lab Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'plex.invalid', 'port' => 32400, 'ssl' => false, 'base_url' => ''];
        $brief = fn(): string => SetupChecklist::stepStates(array_values($this->lines()), [SetupStep::Features])[SetupStep::Features->value]['state'];

        $this->changeConfig(static fn(array $document): array => [...$document, 'connections' => []]);
        self::assertLine($this->lines()['Media Server Matching'], SetupMark::Done, 'Needs a media server', '');
        self::assertSame('New Subtitles on, Title Matching on, Media Server Matching needs a media server, Online Presets on', $brief());

        $this->changeConfig(static fn(array $document): array => [...$document, 'connections' => [$plex + ['api_key' => '']]]);
        self::assertLine($this->lines()['Media Server Matching'], SetupMark::Done, 'The connection "Lab Plex" has no API key', '');
        self::assertStringContainsString('Media Server Matching: the connection "Lab Plex" has no API key,', $brief());
        self::assertSame('/settings/connections', $this->lines()['Media Server Matching']->destinationUrl(), 'The connection the sentence names gets its key on the Connections page.');
        self::assertSame('Connections', $this->lines()['Media Server Matching']->destinationLabel());

        $this->changeConfig(static fn(array $document): array => [...$document, 'connections' => [$plex + ['api_key' => 'key']]]);
        self::assertLine($this->lines()['Media Server Matching'], SetupMark::Done, 'On', rtrim(Feature::WrongEpisodes->lead(), '.'));
        self::assertSame('/settings/metadata#title-matching', $this->lines()['Media Server Matching']->destinationUrl());
        self::assertSame('New Subtitles on, Title Matching on, Media Server Matching on, Online Presets on', $brief());
        foreach (Feature::WrongEpisodes->switches() as $switch) {
            self::assertTrue($this->service(Config::class)->settingBool($switch->key), $switch->label . ' stays as saved.');
        }
    }

    /** A trigger is an app's to call, so only an app that calls one makes none worth a look, and none leaves the step to do. */
    public function testNoTriggerIsWorthALookOnlyWhileAnAppThatCallsOneIsConnected(): void
    {
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());
        $server = ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'plex.invalid', 'port' => 32400, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'];
        $app = ['id' => 'lidarr', 'name' => 'Lidarr', 'type' => 'lidarr', 'address' => 'lidarr.invalid', 'port' => 8686] + $server;
        foreach ([[[$server], SetupMark::Done], [[$server, ['enabled' => false] + $app], SetupMark::Done], [[$server, $app], SetupMark::Warn]] as [$connections, $mark]) {
            $this->changeConfig(static fn(array $document): array => [...$document, 'connections' => $connections]);

            $lines = $this->lines();

            self::assertSame($mark, $lines['Triggers']->mark);
            self::assertTrue(SetupChecklist::stepStates(array_values($lines), [SetupStep::Automation])[SetupStep::Automation->value]['done']);
        }
    }

    /** A system that cannot watch folders says so, whatever the library paths ask for. */
    public function testFolderWatchingThatCannotWorkHereIsNotCalledOn(): void
    {
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());
        $watcher = self::createStub(WatcherCapability::class);
        $watcher->method('isSupported')->willReturn(false);
        $this->replace(WatcherCapability::class, $watcher);

        self::assertStringStartsWith('Folder watching not available here', $this->lines()['Library Scan']->detail);
    }

    public function testEachLineFollowsTheSettingsItReads(): void
    {
        self::assertSucceeded($this->service(AppSettingsRepository::class)->upsertRaw('general.theme', 'auto'));
        self::assertSucceeded($this->service(AppSettingsRepository::class)->upsertRaw('backups.retention_count', '0'));
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                ['id' => 'radarr', 'name' => 'Radarr', 'type' => 'radarr', 'enabled' => true,
                    'address' => 'radarr.invalid', 'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true,
                    'address' => 'plex.invalid', 'port' => 32400, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];
            $document['libraries'] = [
                (new Library('tv', 'TV Shows', '', [new LibraryPath('/srv/tv', 'series', 1, null, true)]))->toConfigArray(),
                (new Library('movies', 'Movies', '', [new LibraryPath('/srv/movies', 'movie', 1, null, false)]))->toConfigArray(),
            ];
            $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
            $global['trash_dir'] = '';
            $global['library_read_only'] = false;
            $global['tasks_outside_libraries'] = true;
            $document['global_config'] = $global;

            return $document;
        });
        $this->service(VersionedCache::class)->bump(CacheNamespace::CONFIG_LIBRARIES)->log($this->service(ResultHandler::class), __METHOD__);

        $lines = $this->lines();

        self::assertLine($lines['Theme'], SetupMark::Done, 'Auto', "Follows this device's light or dark setting");
        self::assertLine($lines['Connections'], SetupMark::Done, '3 added', 'Sonarr, Radarr, and Plex. Provider Language English (United States)');
        self::assertLine($lines['Libraries'], SetupMark::Done, '2', 'TV Shows and Movies');
        self::assertLine($lines['Changes to Files'], SetupMark::Done, 'Read and Write', 'Tasks Outside Libraries Allowed');
        self::assertLine($lines['Trash Folder'], SetupMark::Warn, 'Not set', 'Trashed files go to a hidden .trash folder in each library folder');
        self::assertSame(SettingsDestination::Trash, $lines['Trash Folder']->destination);
        self::assertSame('Off', $lines['Library Scan']->value, 'No schedule was seeded, so the scan reads as off.');
        self::assertSame(NameMark::fromStars('Folder watching on 1 of 2 folders, *Get Recent Changes from Managers and Servers* off'), $lines['Library Scan']->detail);
        self::assertSame('Every backup kept', $lines['Backups and Updates']->detail);
    }

    /** A tool more never reads as a step less finished. */
    public function testEachInstalledToolBringsTheMediaToolsLineNoFurtherFromSet(): void
    {
        $tools = ['MediaInfo' => [ExternalTool::MediaInfo], 'FFmpeg' => [ExternalTool::Ffmpeg, ExternalTool::Ffprobe], 'MKVToolNix' => [ExternalTool::MkvMerge, ExternalTool::MkvExtract, ExternalTool::MkvPropEdit]];
        $rank = static fn(SetupMark $mark): int => match ($mark) {
            SetupMark::Todo => 0,
            SetupMark::Warn => 1,
            SetupMark::Done => 2,
        };
        $names = array_keys($tools);
        $marks = [];
        $path = getenv('PATH');
        putenv('PATH=' . $this->root . '/tools');
        for ($set = 0; $set < 8; $set++) {
            $installed = array_values(array_filter($names, static fn(string $name, int $at): bool => ($set & (1 << $at)) !== 0, ARRAY_FILTER_USE_BOTH));
            $this->toolsInstalled(array_merge([], ...array_map(static fn(string $name): array => $tools[$name], $installed)));
            $marks[$set] = $this->lines()['Media Tools']->mark;
        }
        putenv($path === false ? 'PATH' : 'PATH=' . $path);

        self::assertSame(SetupMark::Todo, $marks[0]);
        self::assertSame(SetupMark::Warn, $marks[1], 'MediaInfo alone is enough to scan');
        self::assertSame(SetupMark::Done, $marks[7]);
        for ($set = 0; $set < 8; $set++) {
            foreach ([1, 2, 4] as $more) {
                self::assertGreaterThanOrEqual($rank($marks[$set]), $rank($marks[$set | $more]), 'set ' . $set . ' with ' . $more . ' added');
            }
        }
    }

    /** A connection that is off reads nothing, so the line names it apart and counts only the ones that are on. */
    public function testAConnectionThatIsOffIsNotCountedAsAdded(): void
    {
        $connection = static fn(string $id, string $name, bool $enabled): array => ['id' => $id, 'name' => $name, 'type' => $id, 'enabled' => $enabled,
            'address' => $id . '.invalid', 'port' => 1, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'];
        $store = fn(array ...$connections) => $this->changeConfig(static function (array $document) use ($connections): array {
            $document['connections'] = $connections;

            return $document;
        });

        $store($connection('sonarr', 'Sonarr', true), $connection('radarr', 'Radarr', true), $connection('plex', 'Plex', false));
        $line = $this->lines()['Connections'];
        self::assertLine($line, SetupMark::Done, '2 on', 'Sonarr and Radarr. Plex is off. Provider Language English (United States)');
        self::assertSame('Sonarr and Radarr', $line->brief);

        $store($connection('radarr', 'Radarr', false), $connection('plex', 'Plex', false));
        $line = $this->lines()['Connections'];
        self::assertLine($line, SetupMark::Todo, 'None on', 'Radarr and Plex are off. Provider Language English (United States)');
        self::assertSame('', $line->brief);
    }

    /** A server that answers this computer alone reads as that, as the Security step's card does. */
    public function testReachableFromThisComputerOutranksNetworkAccess(): void
    {
        $previous = getenv(InstallShape::ENV);
        putenv(InstallShape::ENV . '=' . InstallShape::Desktop->value);
        try {
            $this->changeConfig(static function (array $document): array {
                $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
                $global[ListenScope::SETTING] = ListenScope::ThisComputer->value;
                $global['security_network_access'] = 'anywhere';
                $document['global_config'] = $global;

                return $document;
            });

            self::assertSame('Off, This Computer Only', $this->lines()['Sign-In']->value);
        } finally {
            putenv($previous === false ? InstallShape::ENV : InstallShape::ENV . '=' . $previous);
        }
    }

    public function testAFirstRunSaysTabularrIsSetUpOnlyWhenNoStepIsLeft(): void
    {
        $skipped = $this->page(new Request('GET', '/setup', ['run' => 'first']));

        self::assertStringNotContainsString('Tabularr Is Set Up', $skipped);
        self::assertStringContainsString('<h2>Setup Is Done for Now</h2>', $skipped);
        self::assertStringContainsString('Still to set up: Connections, Libraries, Security,', $skipped);

        $line = static fn(SetupStep $step, SetupMark $mark, string $value = 'value'): SetupLine
            => new SetupLine('Line', $step, $mark, $value, 'detail', SettingsDestination::General);
        $lines = [
            $line(SetupStep::Welcome, SetupMark::Todo),
            $line(SetupStep::Safety, SetupMark::Warn),
            $line(SetupStep::FirstScan, SetupMark::Todo, SetupChecklist::FIRST_SCAN_RUNNING),
        ];
        self::assertSame([], SetupChecklist::stepsLeft($lines), 'a warning and a running first scan leave nothing to do');
        self::assertSame([SetupStep::FirstScan], SetupChecklist::stepsLeft([$line(SetupStep::FirstScan, SetupMark::Todo, 'Not finished')]));

        $done = $this->realRenderer->render('partials/setup/summary.php', ['firstRun' => true, 'lines' => $lines, 'showIllustrations' => false]);
        self::assertStringContainsString('<h2>Tabularr Is Set Up</h2>', $done);
        self::assertStringNotContainsString('Still to set up', $done);
    }

    public function testEveryPlaceDrawsItsOwnPartial(): void
    {
        foreach (SetupStep::cases() as $place) {
            $html = $this->page(new Request('GET', '/setup/' . $place->value, [], ['host' => '192.168.1.10:7676'], [], ['step' => $place->value]));
            self::assertMatchesRegularExpression('~<div class="setup-page__body[^>]*>\s*<\w~', $html, $place->value . ' draws a body');
        }
    }

    public function testSignInReadsAsOffForLocalAddressesWhenTheyMaySkipIt(): void
    {
        self::assertSucceeded($this->service(UserRepository::class)->upsertCredential('owner', password_hash('a long passphrase', PASSWORD_DEFAULT)));
        $this->signInSettings('forms', 'enabled', 'local_only');

        self::assertLine($this->lines()['Sign-In'], SetupMark::Done, 'On, Local Network Only', 'Username owner');

        $this->signInSettings('forms', 'disabled_for_local_addresses', 'local_only');
        $line = $this->lines()['Sign-In'];

        self::assertLine($line, SetupMark::Warn, 'Off for local addresses, Local Network Only', 'Username owner. A visitor on the local network opens Tabularr without signing in');
        self::assertSame($line->value, $line->brief);

        // An account kept while sign-in is off protects nothing, and the line says so.
        $this->signInSettings('none', 'enabled', 'local_only');
        self::assertLine($this->lines()['Sign-In'], SetupMark::Todo, 'Off, Local Network Only', 'Anyone who can reach Tabularr opens it without the password of owner');

        // Disabled for Local Addresses means nothing under Anywhere, where every visitor signs in.
        $this->signInSettings('forms', 'disabled_for_local_addresses', 'anywhere');

        self::assertLine($this->lines()['Sign-In'], SetupMark::Done, 'On, Anywhere', 'Username owner');
    }

    public function testSummaryOpenedAgainShowsTheRailTheChecklistAndNoSave(): void
    {
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());
        self::assertSucceeded($this->service(SetupSavedSteps::class)->mark(SetupStep::Welcome));
        self::assertSucceeded($this->service(SetupSavedSteps::class)->mark(SetupStep::Safety));

        $html = $this->page(new Request('GET', '/setup'));

        self::assertSame('setup', $this->rendered['layout.php']['activeNav']);
        self::assertSame('Setup', $this->rendered['layout.php']['pageTitle']);
        self::assertStringContainsString('<h2>Your Setup</h2>', $html);
        self::assertSame(15, substr_count($html, '<li class="setup-check'));
        self::assertSame(9, substr_count($html, 'class="setup-rail__step'));
        self::assertStringContainsString('href="/setup/welcome" data-setup-leave data-icon-name="Welcome">', $html);
        self::assertStringContainsString('<span class="setup-rail__state" data-icon-state>Theme: Light</span>', $html);
        self::assertStringContainsString('<span class="setup-rail__state" data-icon-state>Not set up</span>', $html);
        self::assertStringContainsString('<span class="setup-rail__state" data-icon-state>Read Only</span>', $html);
        self::assertStringContainsString('class="setup-rail__step is-active setup-rail__step--icon" href="/setup" data-setup-leave data-icon-name="Summary" aria-current="step">', $html);
        self::assertStringContainsString('Exit Setup</span></a>', $html);
        self::assertStringContainsString('Open Media Table</a>', $html);
        self::assertStringNotContainsString('data-action="setup.save"', $html);
    }

    public function testAFirstRunCommitsWelcomeAndCarriesTheRunOnEveryLink(): void
    {
        self::assertSucceeded($this->service(AppSettingsRepository::class)->upsertRaw('general.theme', 'dark'));
        $this->changeConfig(static fn(array $document): array => $document);

        $html = $this->page(new Request('GET', '/setup/welcome', ['run' => 'first'], [], [], ['step' => 'welcome']));

        self::assertStringContainsString('<h2>Let&#039;s set up Tabularr</h2>', $html);
        self::assertStringContainsString('data-save-url="/settings/general/save"', $html);
        self::assertStringContainsString('name="general.theme" value="dark" checked', $html);
        self::assertStringNotContainsString('value="light" checked', $html);
        self::assertStringContainsString('data-action="setup.commit" data-next-url="/setup/connections?run=first"', $html);
        self::assertStringContainsString('Start Setup</button>', $html);
        self::assertStringContainsString('href="/setup/libraries?run=first"', $html);
        self::assertStringNotContainsString('> Back</a>', $html);
        self::assertStringNotContainsString('data-setup-unsaved', $html);
    }

    public function testWelcomeOpenedAgainSavesOnlyThroughItsSave(): void
    {
        $html = $this->page(new Request('GET', '/setup/welcome', [], [], [], ['step' => 'welcome']));

        self::assertStringContainsString('<span class="setup-unsaved" role="status" data-setup-unsaved hidden>Unsaved changes</span>', $html);
        self::assertStringContainsString('<a class="btn btn--ghost" href="/setup/connections" data-setup-leave>Next</a>', $html);
        self::assertMatchesRegularExpression('~data-action="setup.save" data-next-url="/setup/connections" data-setup-unset disabled>.*Save</button>~', $html);
        self::assertStringNotContainsString('Start Setup', $html);
    }

    /**
     * On a setup opened again, Save moves on to the next step that is not set up, past a step a
     * settings page set, and it is on while its own step is not set up, so a step whose
     * settings were made elsewhere can always be saved. A first run's commit moves on the same
     * way.
     */
    public function testSaveMovesOnToTheNextStepThatIsNotSetAndIsOnWhileItsStepIsNot(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['libraries'] = [
                (new Library('tv', 'TV Shows', '', [new LibraryPath('/srv/tv', 'series', 1, null, false)]))->toConfigArray(),
            ];

            return $document;
        });
        $this->service(VersionedCache::class)->bump(CacheNamespace::CONFIG_LIBRARIES)->log($this->service(ResultHandler::class), __METHOD__);

        $connections = $this->page(new Request('GET', '/setup/connections', [], [], [], ['step' => 'connections']));
        self::assertMatchesRegularExpression('~data-action="setup.save" data-next-url="/setup/security" data-setup-unset disabled>~', $connections);

        $libraries = $this->page(new Request('GET', '/setup/libraries', [], [], [], ['step' => 'libraries']));
        self::assertMatchesRegularExpression('~data-action="setup.save" data-next-url="/setup/security" disabled>~', $libraries);

        $first = $this->page(new Request('GET', '/setup/connections', ['run' => 'first'], [], [], ['step' => 'connections']));
        self::assertStringContainsString('data-action="setup.commit" data-next-url="/setup/security?run=first">Save and Continue</button>', $first);
        self::assertStringContainsString('<a class="btn btn--ghost" href="/setup/libraries?run=first" data-setup-skip>Skip</a>', $first);

        self::assertSucceeded($this->service(SetupSavedSteps::class)->mark(SetupStep::Features));
        $features = $this->page(new Request('GET', '/setup/automation', ['run' => 'first'], [], [], ['step' => 'automation']));
        self::assertStringContainsString('data-action="setup.commit" data-next-url="/setup/first-scan?run=first">', $features, 'A saved Features step is passed by.');
    }

    public function testAFirstRunStepOffersBackSkipAndItsCommit(): void
    {
        $first = $this->page(new Request('GET', '/setup/automation', ['run' => 'first'], ['host' => '192.168.1.10:7676'], [], ['step' => 'automation']));

        self::assertStringContainsString('Step 5 of 7', $first);
        self::assertStringContainsString('<a class="btn btn--ghost" href="/setup/safety?run=first" data-setup-leave>', $first);
        self::assertStringContainsString('<a class="btn btn--ghost" href="/setup/features?run=first" data-setup-skip>Skip</a>', $first);
        self::assertStringContainsString('data-action="setup.commit" data-next-url="/setup/features?run=first">Save and Continue</button>', $first);
        self::assertStringNotContainsString('data-action="setup.save"', $first);

        $scan = $this->page(new Request('GET', '/setup/first-scan', ['run' => 'first'], [], [], ['step' => 'first-scan']));
        self::assertStringContainsString('>Later</a>', $scan);
        self::assertStringNotContainsString('Change this later', $scan);
    }

    /**
     * Setup opened from a settings page returns there on Exit Setup, from any step, because
     * every link inside Setup carries the page on. An address that is not a page of Tabularr
     * returns to the media page, and Open Media Table on Summary always opens the media page.
     */
    public function testExitSetupGoesBackToThePageThatOpenedSetup(): void
    {
        $html = $this->page(new Request('GET', '/setup/security', ['from' => '/settings/security'], [], [], ['step' => 'security']));

        self::assertStringContainsString('<a class="btn btn--ghost btn--sm" href="/settings/security" data-setup-leave aria-label="Exit Setup"', $html);
        self::assertStringContainsString('href="/setup/libraries?from=%2Fsettings%2Fsecurity" data-setup-leave', $html);
        self::assertStringContainsString('href="/setup/safety?from=%2Fsettings%2Fsecurity" data-setup-leave>Next</a>', $html);
        self::assertStringContainsString('data-action="setup.save" data-next-url="/setup/safety?from=%2Fsettings%2Fsecurity"', $html);

        $summary = $this->page(new Request('GET', '/setup', ['from' => '/settings/security']));
        self::assertStringContainsString('<a class="btn btn--primary" href="/" data-setup-leave>Open Media Table</a>', $summary);

        $foreign = $this->page(new Request('GET', '/setup/security', ['from' => '//example.invalid/settings'], [], [], ['step' => 'security']));
        self::assertStringContainsString('<a class="btn btn--ghost btn--sm" href="/" data-setup-leave aria-label="Exit Setup"', $foreign);
        self::assertStringNotContainsString('from=', $foreign);

        $unknown = $this->service(SetupController::class)->show(new Request('GET', '/setup/nowhere', ['from' => '/settings'], [], [], ['step' => 'nowhere']));
        self::assertSame('/setup?from=%2Fsettings', $unknown->getHeaders()['Location']);
    }

    public function testAnUnknownStepGoesToSummaryAndKeepsTheRun(): void
    {
        $controller = $this->service(SetupController::class);

        $unknown = $controller->show(new Request('GET', '/setup/nowhere', ['run' => 'first'], [], [], ['step' => 'nowhere']));

        self::assertSame(302, $unknown->getStatusCode());
        self::assertSame('/setup?run=first', $unknown->getHeaders()['Location']);
    }

    public function testTheRailMarksAStepSetOnlyOnceItIsSavedAndNoneOfItsLinesIsLeft(): void
    {
        $line = static fn(SetupStep $step, SetupMark $mark, string $brief): SetupLine
            => new SetupLine('Line', $step, $mark, 'value', 'detail', SettingsDestination::General, brief: $brief);
        $lines = [
            $line(SetupStep::Welcome, SetupMark::Done, 'Theme: Auto'),
            $line(SetupStep::Safety, SetupMark::Done, 'Read and Write'),
            $line(SetupStep::Safety, SetupMark::Warn, ''),
            $line(SetupStep::Automation, SetupMark::Done, 'Daily at 02:00'),
            $line(SetupStep::Automation, SetupMark::Todo, '0 triggers'),
        ];

        $unsaved = SetupChecklist::stepStates($lines, []);
        $saved = SetupChecklist::stepStates($lines, [SetupStep::Welcome, SetupStep::Safety, SetupStep::Automation, SetupStep::Connections]);

        foreach ($unsaved as $place => $state) {
            self::assertFalse($state['done'], $place . ' is set before the person saved it');
        }
        self::assertSame(['done' => true, 'state' => 'Theme: Auto'], $saved['welcome']);
        self::assertSame(['done' => true, 'state' => 'Read and Write'], $saved['safety']);
        self::assertSame(['done' => false, 'state' => 'value'], $saved['automation'], 'A saved step names what its line left to do holds.');
        self::assertSame(['done' => false, 'state' => ''], $saved['connections']);
        self::assertSame(['done' => false, 'state' => ''], $saved['summary']);
    }

    /** A fresh install shows no step set, whatever its defaults, until each step is saved. */
    public function testAFreshInstallMarksNoStepUntilItIsSaved(): void
    {
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());
        $saved = $this->service(SetupSavedSteps::class);

        $fresh = SetupChecklist::stepStates(array_values($this->lines()), $saved->all());
        self::assertSame([], array_keys(array_filter($fresh, static fn(array $state): bool => $state['done'])));

        self::assertTrue($saved->mark(SetupStep::Safety)->getValue());
        self::assertFalse($saved->mark(SetupStep::Safety)->getValue());
        self::assertTrue($saved->mark(SetupStep::Connections)->getValue());
        self::assertTrue($saved->mark(SetupStep::Summary)->isFailure());

        $after = SetupChecklist::stepStates(array_values($this->lines()), $saved->all());
        self::assertTrue($after['safety']['done']);
        self::assertFalse($after['connections']['done'], 'Connections saved with no app still has its line to do');
        self::assertSame([SetupStep::Connections, SetupStep::Safety], $saved->all());
    }

    /**
     * A new install, as its first visitor finds it, shows every step not set up on the rail and
     * no part done in Summary, because no step has been saved in Setup.
     */
    public function testANewInstallShowsNoStepSetOnTheRailOrInSummary(): void
    {
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());

        $html = $this->page(new Request('GET', '/setup', ['run' => 'first']));

        self::assertSame(0, substr_count($html, 'class="setup-rail__step is-done'), 'No step on the rail is set.');
        self::assertSame(0, substr_count($html, '<li class="setup-check is-done') + substr_count($html, '<li class="setup-check is-warn'), 'No part in Summary is marked.');
        self::assertSame(8, substr_count($html, '<span class="setup-rail__state" data-icon-state>Not set up</span>'));
        self::assertStringContainsString('Still to set up: Connections, Libraries, Security, Safety, Automation, Features, and First Scan.', $html);
        self::assertStringNotContainsString(SetupChecklist::NOT_SAVED, $html);
    }

    /**
     * An install whose connections and library were made on the settings pages marks those two
     * steps set, on the rail and in Summary, before any of them is saved in Setup,
     * because each step's state comes from what is true. A step that only some of its lines
     * made, such as Automation with its triggers, still waits for its Save.
     */
    public function testAStepWhoseEveryPartWasMadeOnTheSettingsPagesIsSetWithoutItsSave(): void
    {
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());
        self::assertSucceeded($this->service(UserRepository::class)->upsertCredential('owner', password_hash('a long passphrase', PASSWORD_DEFAULT)));
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true,
                    'address' => 'plex.invalid', 'port' => 32400, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];
            $document['libraries'] = [
                (new Library('tv', 'TV Shows', '', [new LibraryPath('/srv/tv', 'series', 1, null, false)]))->toConfigArray(),
            ];

            return $document;
        });
        $this->service(VersionedCache::class)->bump(CacheNamespace::CONFIG_LIBRARIES)->log($this->service(ResultHandler::class), __METHOD__);

        $html = $this->page(new Request('GET', '/setup'));

        self::assertSame(2, substr_count($html, 'class="setup-rail__step is-done'), 'Connections and Libraries are set.');
        self::assertStringContainsString('<span class="setup-rail__state" data-icon-state>Not saved in Setup. The sign-in account owner is set on ' . AppLink::text(SettingsDestination::Security) . '.</span>', $html, 'Sign-in is off, so Security still has a part to do.');
        self::assertStringContainsString('<span class="setup-rail__state" data-icon-state>Sonarr and Plex</span>', $html);
        self::assertStringContainsString('<span class="setup-rail__state" data-icon-state>1 library</span>', $html);
        self::assertStringContainsString('<small>Sonarr and Plex. Provider Language English (United States)</small>', $html);
        self::assertStringContainsString('<small>TV Shows</small>', $html);
        self::assertStringNotContainsString('Not saved in Setup. One library', $html);
        self::assertSame(2, substr_count($html, '<li class="setup-check is-done') + substr_count($html, '<li class="setup-check is-warn'), 'Summary marks the same two parts.');
    }

    /**
     * A step is set once none of its lines is left to do and the person either saved it in
     * Setup or made every part of it on a settings page. A step with one part made and another
     * left at the default the app ships still waits for its Save.
     */
    public function testAStepIsSetByItsSaveOrByEveryPartMadeOnTheSettingsPages(): void
    {
        $line = static fn(SetupStep $step, SetupMark $mark, string $brief, string $made = ''): SetupLine
            => new SetupLine('Line', $step, $mark, 'value', 'detail', SettingsDestination::General, brief: $brief, made: $made);
        $lines = [
            $line(SetupStep::Libraries, SetupMark::Done, '1 library', 'One library is listed.'),
            $line(SetupStep::Automation, SetupMark::Done, 'Daily at 02:00'),
            $line(SetupStep::Automation, SetupMark::Done, '2 triggers', 'Two triggers are listed.'),
            $line(SetupStep::Connections, SetupMark::Todo, '', 'One connection is listed.'),
        ];

        $states = SetupChecklist::stepStates($lines, []);

        self::assertSame(['done' => true, 'state' => '1 library'], $states['libraries']);
        self::assertFalse($states['automation']['done'], 'A default the app ships never marks a step.');
        self::assertSame(SetupChecklist::NOT_SAVED . ' Two triggers are listed.', $states['automation']['state']);
        self::assertFalse($states['connections']['done'], 'A part left to do keeps the step to do.');
        self::assertSame(SetupMark::Done, SetupChecklist::asSaved($lines, [])[0]->mark);
        self::assertSame(SetupMark::Todo, SetupChecklist::asSaved($lines, [])[2]->mark);
    }

    /** Renders the setup page for `$request` and returns its body as the visitor reads it. */
    private function page(Request $request): string
    {
        $response = $this->service(SetupController::class)->show($request);
        self::assertSame(200, $response->getStatusCode());

        return $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
    }

    /**
     * Configures a path that exists for exactly these tools, which no test runs. The folder is
     * on PATH, because a configured program is trusted only there or in a listed folder.
     *
     * @param list<ExternalTool> $installed
     */
    private function toolsInstalled(array $installed): void
    {
        if (!is_dir($this->root . '/tools')) {
            mkdir($this->root . '/tools');
        }
        $paths = [];
        foreach (ExternalTool::cases() as $tool) {
            $path = $this->root . '/tools/' . $tool->value . '.exe';
            if (in_array($tool, $installed, true)) {
                file_put_contents($path, '');
                chmod($path, 0755);
            }
            $paths[$tool->settingKey()] = in_array($tool, $installed, true) ? $path : $this->root . '/missing/' . $tool->value . '.exe';
        }
        $this->changeConfig(static function (array $document) use ($paths): array {
            $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
            $document['global_config'] = [...$global, ...$paths];

            return $document;
        });
    }

    /** Writes the three security keys the Sign-In line reads into config.json. */
    private function signInSettings(string $method, string $required, string $access): void
    {
        $this->changeConfig(static function (array $document) use ($method, $required, $access): array {
            $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
            $global['security_authentication_method'] = $method;
            $global['security_authentication_required'] = $required;
            $global['security_network_access'] = $access;
            $document['global_config'] = $global;

            return $document;
        });
    }

    /** @return array<string, SetupLine> */
    private function lines(): array
    {
        $lines = [];
        foreach ($this->service(SetupChecklist::class)->lines() as $line) {
            $lines[$line->name] = $line;
        }

        return $lines;
    }

    private static function assertLine(SetupLine $line, SetupMark $mark, string $value, string $detail): void
    {
        self::assertSame($mark, $line->mark, $line->name);
        self::assertSame($value, $line->value, $line->name);
        self::assertSame($detail, $line->detail, $line->name);
    }
}
