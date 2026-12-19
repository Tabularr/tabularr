<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\MetadataProvider\MetadataProviderMatching;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\Feature;
use App\Web\Controllers\MetadataSettingsController;
use App\Web\Controllers\SettingsController;
use App\Web\Controllers\SettingsSaveController;
use App\Web\Controllers\SetupController;
use App\Web\Http\Request;
use App\Web\Presenters\OptionName;
use App\Web\Services\TopbarPagesNotifier;
use App\Web\Setup\SetupFeaturesStep;
use App\Web\Setup\SetupStep;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The Features step reads and writes the same settings as the Scanning and Metadata pages of
 * Settings, on the settings of a disposable install, so a change in one place shows in the other.
 */
final class SetupFeaturesStepTest extends SettingsControllerFixture
{
    public function testAFreshInstallShowsEveryFeatureOnWithItsDefaults(): void
    {
        $view = $this->service(SetupFeaturesStep::class)->view();

        self::assertSame(Feature::cases(), array_column($view['features'], 'feature'));
        self::assertSame([true, true, true, true], array_column($view['features'], 'on'), 'Online Presets is on until a person turns it off.');
        $rows = array_merge(...array_map(static fn(array $feature): array => $feature['rows'], $view['features']));
        $byKey = array_combine(array_map(static fn(array $row): string => $row['setting']->key, $rows), $rows);
        self::assertSame(
            [SubtitleChecks::ENABLED_SETTING, SubtitleChecks::LANGUAGES_SETTING, SubtitleChecks::LIST_NO_LANGUAGE_SETTING, SpeechCheckSetting::KEY, MetadataProviderMatching::SETTING, 'episode_guard.another_episode', 'episode_guard.not_matched', OnlinePresets::SETTING],
            array_keys($byKey),
            'List Embedded Subtitles is left out of the step.',
        );
        self::assertSame('en', $byKey[SubtitleChecks::LANGUAGES_SETTING]['value']);
        self::assertTrue($byKey[SubtitleChecks::LIST_NO_LANGUAGE_SETTING]['on']);
        self::assertSame(SpeechCheckSetting::EveryNewSubtitle->value, $byKey[SpeechCheckSetting::KEY]['value'], 'Every new subtitle is checked against the speech until a person chooses otherwise.');
        self::assertNotEmpty($view['languages']);
    }

    /**
     * List Embedded Subtitles is off by default and has had less testing than subtitle files, so
     * Setup leaves it out, while the Scanning page of Settings keeps it with its full description,
     * where a person who wants it finds it.
     */
    public function testListEmbeddedSubtitlesIsLeftOutOfTheStepAndKeptInSettings(): void
    {
        $embedded = Feature::NewSubtitles->setting(SubtitleChecks::LIST_EMBEDDED_SETTING);
        self::assertNotNull($embedded);
        self::assertFalse($embedded->inSetup);
        self::assertNotContains($embedded, Feature::NewSubtitles->setupSettings());
        self::assertFalse($this->service(Config::class)->settingBool(SubtitleChecks::LIST_EMBEDDED_SETTING), 'It stays off by default.');

        $this->service(SetupController::class)->show(new Request('GET', '/setup/features', [], [], [], ['step' => SetupStep::Features->value]));
        $step = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
        self::assertStringNotContainsString(SubtitleChecks::LIST_EMBEDDED_SETTING, $step);
        self::assertStringNotContainsString('List Embedded Subtitles', $step);
        self::assertStringNotContainsString(Feature::wordsHtml($embedded->setupDescription()), $step);

        $scanning = $this->settingsPage('pages/settings/scanning.php', fn(): mixed => $this->service(SettingsController::class)->scanning(new Request('GET', '/settings/scanning')));
        $row = $this->rowOf($scanning, SubtitleChecks::LIST_EMBEDDED_SETTING);
        self::assertStringContainsString('List Embedded Subtitles', $row);
        self::assertStringContainsString(htmlspecialchars(NameMark::plain($embedded->description), ENT_QUOTES), $row);
    }

    /** Setup saves nothing for a setting it does not show, so a person who turned it on keeps it on. */
    public function testTheStepsSaveKeepsListEmbeddedSubtitlesAsItWas(): void
    {
        $this->service(SettingsSaveController::class)->save($this->post('/settings/save', [
            'key' => SubtitleChecks::LIST_EMBEDDED_SETTING, 'category' => 'scanning', 'value_type' => 'bool', 'value' => '1',
        ]));
        $this->rehydrate();
        self::assertTrue($this->service(Config::class)->settingBool(SubtitleChecks::LIST_EMBEDDED_SETTING));

        $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', [SubtitleChecks::ENABLED_SETTING => '1']));
        $this->rehydrate();
        self::assertTrue($this->service(Config::class)->settingBool(SubtitleChecks::LIST_EMBEDDED_SETTING), 'A switch the step does not show is not read as off.');

        $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', [SubtitleChecks::LIST_EMBEDDED_SETTING => '0', SubtitleChecks::ENABLED_SETTING => '1']));
        $this->rehydrate();
        self::assertTrue($this->service(Config::class)->settingBool(SubtitleChecks::LIST_EMBEDDED_SETTING), 'A value posted for it anyway is not saved.');
    }

    /**
     * The step says only what a new person needs: a short description under each setting, the
     * page names in bold as the other names are, and the true reasons, while the Settings pages
     * keep each setting's full description.
     */
    public function testTheStepShowsShortDescriptionsWithThePageNamesInBold(): void
    {
        $this->service(SetupController::class)->show(new Request('GET', '/setup/features', [], [], [], ['step' => SetupStep::Features->value]));
        $html = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));

        self::assertStringContainsString('The ' . OptionName::html('New Subtitles') . ' page lists each subtitle that arrives', $html);
        self::assertStringNotContainsString('cannot tell which language', $html);
        $this->connectAPlex();
        $this->service(SetupController::class)->show(new Request('GET', '/setup/features', [], [], [], ['step' => SetupStep::Features->value]));
        $withServer = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
        foreach (Feature::cases() as $feature) {
            foreach ($feature->setupSettings() as $setting) {
                self::assertLessThanOrEqual(220, strlen($setting->setupDescription()), $setting->label . ' says more than a new person needs.');
                self::assertStringContainsString(Feature::wordsHtml($setting->setupDescription()), $feature->connectionNeed() === null ? $html : $withServer, $setting->label);
            }
        }
        $embedded = Feature::NewSubtitles->setting(SubtitleChecks::LIST_EMBEDDED_SETTING);
        self::assertNotNull($embedded);
        self::assertStringEndsWith('It is off unless you turn it on, because most embedded subtitles are already synced.', $embedded->description);
        self::assertStringNotContainsString('cannot tell', Feature::NewSubtitles->setting(SubtitleChecks::LIST_NO_LANGUAGE_SETTING)->description ?? '');
    }

    /**
     * With no media server, Media Server Matching says once that it needs one in place of its two
     * switches, and posts them as they are, so a save of the step keeps the guard on for the day
     * a server is added. With a server connected, the switches are back.
     */
    public function testMediaServerMatchingWithoutAServerSaysWhatItNeedsAndKeepsItsSwitches(): void
    {
        $this->service(SetupController::class)->show(new Request('GET', '/setup/features', [], [], [], ['step' => SetupStep::Features->value]));
        $html = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));

        self::assertSame(1, preg_match('~<section class="setup-section" data-setup-feature="wrong-episodes">(.*?)</section>~s', $html, $section));
        self::assertSame(1, substr_count(($section[1] ?? ''), 'Needs a media server'));
        self::assertStringNotContainsString('role="switch"', ($section[1] ?? ''));
        self::assertStringContainsString('<input type="hidden" name="episode_guard.another_episode" value="1">', ($section[1] ?? ''));
        self::assertStringContainsString('<input type="hidden" name="episode_guard.not_matched" value="1">', ($section[1] ?? ''));

        $this->connectAPlex();
        $this->service(SetupController::class)->show(new Request('GET', '/setup/features', [], [], [], ['step' => SetupStep::Features->value]));
        $connected = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
        self::assertSame(1, preg_match('~<section class="setup-section" data-setup-feature="wrong-episodes">(.*?)</section>~s', $connected, $withServer));
        self::assertStringNotContainsString('Needs a media server', ($withServer[1] ?? ''));
        self::assertSame(2, substr_count(($withServer[1] ?? ''), 'role="switch"'));
    }

    /**
     * List Subtitles with No Language says what it lists in words that read on first try, where
     * "file name or track names no language" read as if "track names" were a noun.
     */
    public function testListSubtitlesWithNoLanguageSaysWhatItListsPlainly(): void
    {
        $noLanguage = Feature::NewSubtitles->setting(SubtitleChecks::LIST_NO_LANGUAGE_SETTING);
        self::assertNotNull($noLanguage);
        foreach ([$noLanguage->description, $noLanguage->brief] as $text) {
            self::assertStringStartsWith('Lists a subtitle when neither its file name nor its track says a language, ', $text);
            self::assertStringNotContainsString('names no language', $text);
            self::assertStringNotContainsString('track names', $text);
        }
    }

    /**
     * A switch that posts nothing is off, and the Settings pages then show it off: the Scanning
     * page's New Subtitles switch and the Metadata page's Match Titles by Name.
     */
    public function testTheStepsSaveShowsOnBothSettingsPages(): void
    {
        $saved = $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', [
            SubtitleChecks::LANGUAGES_SETTING => 'EN, fr,xx-YY,fr',
            SubtitleChecks::LIST_NO_LANGUAGE_SETTING => '1',
        ]));
        $this->rehydrate();

        self::assertSame([200, ['ok' => true]], $this->jsonResponse($saved));
        $config = $this->service(Config::class);
        self::assertFalse($config->settingBool(SubtitleChecks::ENABLED_SETTING));
        self::assertTrue($config->settingBool(SubtitleChecks::LIST_NO_LANGUAGE_SETTING));
        self::assertSame('en,fr', $config->settingString(SubtitleChecks::LANGUAGES_SETTING));
        self::assertFalse($config->settingBool(MetadataProviderMatching::SETTING));

        $scanning = $this->settingsPage('pages/settings/scanning.php', fn(): mixed => $this->service(SettingsController::class)->scanning(new Request('GET', '/settings/scanning')));
        self::assertSame(0, preg_match('~data-setting-key="new_subtitles\.enabled".*?<input type="checkbox" role="switch"[^>]* checked~s', $this->rowOf($scanning, 'new_subtitles.enabled')));
        self::assertSame(1, preg_match('~<input type="checkbox" role="switch"[^>]* checked~', $this->rowOf($scanning, 'new_subtitles.list_no_language')));
        self::assertStringContainsString('&quot;en&quot;,&quot;fr&quot;', $this->rowOf($scanning, 'new_subtitles.languages'));
        $metadata = $this->settingsPage('pages/settings/metadata.php', fn(): mixed => $this->service(MetadataSettingsController::class)->index(new Request('GET', '/settings/metadata')));
        self::assertSame(0, preg_match('~<input type="checkbox" role="switch"[^>]* checked~', $this->rowOf($metadata, 'metadata.match_titles')));
    }

    /** A switch turned off on a Settings page shows off when Setup is opened again. */
    public function testAChangeOnASettingsPageShowsOnTheStep(): void
    {
        $answer = $this->service(SettingsSaveController::class)->save($this->post('/settings/save', [
            'key' => MetadataProviderMatching::SETTING, 'category' => 'metadata', 'value_type' => 'bool', 'value' => '0',
        ]));
        $this->rehydrate();

        self::assertSame(200, $answer->getStatusCode());
        self::assertSame([true, false, true, true], array_column($this->service(SetupFeaturesStep::class)->view()['features'], 'on'));

        $this->service(SetupController::class)->show(new Request('GET', '/setup/features', [], [], [], ['step' => SetupStep::Features->value]));
        $html = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
        self::assertStringContainsString('Step 6 of 7', $html);
        self::assertStringContainsString('<h2>Which features do you want?</h2>', $html);
        self::assertSame(1, preg_match('~<input type="checkbox" role="switch"[^>]*name="new_subtitles\.enabled"[^>]* checked~', $html));
        self::assertSame(0, preg_match('~<input type="checkbox" role="switch"[^>]*name="metadata\.match_titles"[^>]* checked~', $html));
        self::assertStringContainsString('data-setup-muted-when="new_subtitles.enabled="', $html);
        self::assertStringContainsString('data-save-url="/setup/features/save"', $html);
        // The presets website is a link that opens in a new tab.
        self::assertStringContainsString('the presets that people share on <a class="reference-link" href="https://presets.tabularr.com/" target="_blank" rel="noopener noreferrer">presets.tabularr.com</a>.', $html);
    }

    /**
     * Online Presets and the wrong episode guard's two switches are saved by the step and show on
     * the Media Table and Metadata pages of Settings, each under the name and with the
     * description of its row there. Both guard switches are switches of their own, so neither
     * dims the other on the step.
     */
    public function testOnlinePresetsAndTheGuardShowOnTheirSettingsPages(): void
    {
        $saved = $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', [
            OnlinePresets::SETTING => '1',
            'episode_guard_another_episode' => '1',
        ]));
        $this->rehydrate();

        self::assertSame([200, ['ok' => true]], $this->jsonResponse($saved));
        $config = $this->service(Config::class);
        self::assertTrue($config->settingBool(OnlinePresets::SETTING));
        self::assertTrue($config->settingBool('episode_guard.another_episode'));
        self::assertFalse($config->settingBool('episode_guard.not_matched'));

        $mediaTable = $this->settingsPage('pages/settings/media-table.php', fn(): mixed => $this->service(SettingsController::class)->mediaTableSettings(new Request('GET', '/settings/media-table')));
        self::assertSame(1, preg_match('~<input type="checkbox" role="switch"[^>]* checked~', $this->rowOf($mediaTable, OnlinePresets::SETTING)));
        self::assertStringContainsString(htmlspecialchars(Feature::OnlinePresets->settings()[0]->description, ENT_QUOTES), $this->rowOf($mediaTable, OnlinePresets::SETTING));
        $metadata = $this->settingsPage('pages/settings/metadata.php', fn(): mixed => $this->service(MetadataSettingsController::class)->index(new Request('GET', '/settings/metadata')));
        self::assertSame(1, preg_match('~<input type="checkbox" role="switch"[^>]* checked~', $this->rowOf($metadata, 'episode_guard.another_episode')));
        self::assertSame(0, preg_match('~<input type="checkbox" role="switch"[^>]* checked~', $this->rowOf($metadata, 'episode_guard.not_matched')));
        foreach (Feature::WrongEpisodes->settings() as $setting) {
            self::assertStringContainsString(htmlspecialchars($setting->description, ENT_QUOTES), $this->rowOf($metadata, $setting->key));
        }

        $this->service(SetupController::class)->show(new Request('GET', '/setup/features', [], [], [], ['step' => SetupStep::Features->value]));
        $html = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
        self::assertSame(1, preg_match('~<input type="checkbox" role="switch"[^>]*name="ui\.online_presets"[^>]* checked~', $html));
        self::assertSame(0, preg_match('~<input type="checkbox" role="switch"[^>]*name="episode_guard\.not_matched"[^>]* checked~', $html));
        self::assertStringNotContainsString('data-setup-muted-when="episode_guard', $html, 'Neither guard switch dims the other.');
        self::assertStringContainsString('<h3 class="setup-section__title">Media Server Matching</h3>', $html);
        self::assertStringContainsString('<h3 class="setup-section__title">Online Presets</h3>', $html);
    }

    /**
     * Online Presets turned off on the step deletes the saved list at once, as its description on
     * the step says and as turning it off on the Media Table page of Settings does.
     */
    public function testOnlinePresetsTurnedOffOnTheStepDeletesTheSavedList(): void
    {
        $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', [OnlinePresets::SETTING => '1']));
        $this->rehydrate();
        $store = $this->service(\App\MediaTable\OnlinePresets\OnlinePresetListStore::class);
        $entry = \App\MediaTable\OnlinePresets\OnlinePresetEntry::fromList(['id' => '0000000a', 'kind' => 'filter', 'name' => 'Shared', 'number' => 1, 'file' => '{}']);
        self::assertNotNull($entry);
        self::assertTrue($store->write([$entry], time(), false));
        self::assertTrue($store->isKept());

        $saved = $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', []));

        self::assertSame([200, ['ok' => true]], $this->jsonResponse($saved));
        self::assertFalse($store->isKept());
    }

    /** A languages field that posts nothing keeps its value, and a switch that posts "1" is on. */
    public function testAFieldThatPostsNothingKeepsItsValue(): void
    {
        $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', [
            SubtitleChecks::ENABLED_SETTING => '1',
            MetadataProviderMatching::SETTING => '1',
        ]));
        $this->rehydrate();

        $config = $this->service(Config::class);
        self::assertTrue($config->settingBool(SubtitleChecks::ENABLED_SETTING));
        self::assertTrue($config->settingBool(MetadataProviderMatching::SETTING));
        self::assertSame('en', $config->settingString(SubtitleChecks::LANGUAGES_SETTING));
    }

    /**
     * Check New Subtitles Against the Audio saves the option chosen on the step, and an option
     * the menu does not offer keeps the value the setting has.
     */
    public function testTheSpeechCheckSavesAChoiceItOffersAndKeepsItsValueForOneItDoesNot(): void
    {
        $save = fn(string $value) => $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', [
            SubtitleChecks::ENABLED_SETTING => '1',
            SpeechCheckSetting::KEY => $value,
        ]));

        $save(SpeechCheckSetting::WhenAsked->value);
        $this->rehydrate();
        self::assertSame('asked', $this->service(Config::class)->settingString(SpeechCheckSetting::KEY));

        $save('sometimes');
        $this->rehydrate();
        self::assertSame('asked', $this->service(Config::class)->settingString(SpeechCheckSetting::KEY));
    }

    /**
     * The step posts a multipart form, which PHP parses into `$_POST` with each dot of a field
     * name turned into an underscore, so the save finds `new_subtitles.enabled` under
     * `new_subtitles_enabled` too, as every settings save does.
     */
    public function testTheSaveReadsFieldNamesWhosDotsPhpTurnedIntoUnderscores(): void
    {
        $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', [
            'new_subtitles_enabled' => '1',
            'new_subtitles_languages' => 'en,de',
            'new_subtitles_list_no_language' => '1',
            'metadata_match_titles' => '1',
        ]));
        $this->rehydrate();

        $config = $this->service(Config::class);
        self::assertTrue($config->settingBool(SubtitleChecks::ENABLED_SETTING));
        self::assertTrue($config->settingBool(SubtitleChecks::LIST_NO_LANGUAGE_SETTING));
        self::assertFalse($config->settingBool(SubtitleChecks::LIST_EMBEDDED_SETTING));
        self::assertSame('en,de', $config->settingString(SubtitleChecks::LANGUAGES_SETTING));
        self::assertTrue($config->settingBool(MetadataProviderMatching::SETTING));
    }

    /**
     * Turning a feature's switch on or off on a Settings page or on the step tells every open
     * page's top bar through Mercure, and the save's own answer names the body event, so the tab
     * that saved refreshes its bar even while the hub is away. A save that changes no switch
     * tells nobody.
     */
    public function testASwitchThatChangesTellsEveryTopBarAndTheTabThatSaved(): void
    {
        $published = [];
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(static function (string $topic, MercureEvent $event) use (&$published): Result {
            $published[] = [$topic, $event->eventType()];

            return Result::success();
        });
        $this->replace(MercurePublisher::class, $publisher);
        $told = [[MercureTopics::tasks(), MercureEvents::TOPBAR_PAGES_CHANGED]];

        $settings = $this->service(SettingsSaveController::class)->save($this->post('/settings/save', [
            'key' => MetadataProviderMatching::SETTING, 'category' => 'metadata', 'value_type' => 'bool', 'value' => '0',
        ]));
        self::assertSame(TopbarPagesNotifier::EVENT, $settings->getHeaders()['HX-Trigger'] ?? '');
        self::assertSame($told, $published);

        $published = [];
        $languages = $this->service(SettingsSaveController::class)->save($this->post('/settings/save', [
            'key' => SubtitleChecks::LANGUAGES_SETTING, 'category' => 'scanning', 'value_type' => 'string', 'value' => 'en,fr',
        ]));
        self::assertArrayNotHasKey('HX-Trigger', $languages->getHeaders());
        self::assertSame([], $published, 'A setting that is no switch changes no page of the bar.');
        $this->rehydrate();

        // The step saves a switch it does not post as off, so the guard's two switches, on by
        // default, are posted on.
        $guard = [ShownEpisodeKind::Another->setting() => '1', ShownEpisodeKind::Unmatched->setting() => '1'];
        $same = $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', $guard + [
            SubtitleChecks::ENABLED_SETTING => '1',
            SubtitleChecks::LANGUAGES_SETTING => 'en',
        ]));
        self::assertArrayNotHasKey('HX-Trigger', $same->getHeaders());
        self::assertSame([], $published, 'New Subtitles and the guard stayed on and Match Titles by Name stayed off, so the step tells nobody.');
        $this->rehydrate();

        $step = $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', $guard + [
            SubtitleChecks::ENABLED_SETTING => '1',
            MetadataProviderMatching::SETTING => '1',
        ]));
        self::assertSame(TopbarPagesNotifier::EVENT, $step->getHeaders()['HX-Trigger'] ?? '');
        self::assertSame($told, $published, 'Match Titles by Name is on again.');
    }

    /**
     * The wrong episode guard's two switches change what Metadata Matches counts in the top bar
     * while matching is off, so each one tells every top bar and the tab that saved, from its row
     * on Settings, Metadata and from the step, even when the other switch keeps the guard on.
     */
    public function testAGuardSwitchThatChangesTellsEveryTopBarAndTheTabThatSaved(): void
    {
        $published = [];
        $publisher = self::createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(static function (string $topic, MercureEvent $event) use (&$published): Result {
            $published[] = [$topic, $event->eventType()];

            return Result::success();
        });
        $this->replace(MercurePublisher::class, $publisher);
        $told = [[MercureTopics::tasks(), MercureEvents::TOPBAR_PAGES_CHANGED]];

        $settings = $this->service(SettingsSaveController::class)->save($this->post('/settings/save', [
            'key' => ShownEpisodeKind::Another->setting(), 'category' => 'library', 'value_type' => 'bool', 'value' => '0',
        ]));
        self::assertSame(TopbarPagesNotifier::EVENT, $settings->getHeaders()['HX-Trigger'] ?? '', 'Shows Another Episode turned off on Settings, Metadata.');
        self::assertSame($told, $published);
        $this->rehydrate();

        $published = [];
        $kept = [
            SubtitleChecks::ENABLED_SETTING => $this->service(Config::class)->settingBool(SubtitleChecks::ENABLED_SETTING) ? '1' : '0',
            MetadataProviderMatching::SETTING => $this->service(Config::class)->settingBool(MetadataProviderMatching::SETTING) ? '1' : '0',
        ];
        $same = $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', $kept + [
            ShownEpisodeKind::Another->setting() => '0',
            ShownEpisodeKind::Unmatched->setting() => '1',
        ]));
        self::assertArrayNotHasKey('HX-Trigger', $same->getHeaders());
        self::assertSame([], $published, 'Both guard switches stayed as they were, so the step tells nobody.');
        $this->rehydrate();

        $step = $this->service(SetupController::class)->saveFeatures($this->post('/setup/features/save', $kept + [
            ShownEpisodeKind::Another->setting() => '1',
            ShownEpisodeKind::Unmatched->setting() => '1',
        ]));
        self::assertSame(TopbarPagesNotifier::EVENT, $step->getHeaders()['HX-Trigger'] ?? '', 'Shows Another Episode is on again while Not Matched kept the guard on.');
        self::assertSame($told, $published);
    }

    /** Reads the settings again, as the next request does once a save bumped their cache. */
    private function rehydrate(): void
    {
        $this->service(ConfigSettingsHydrator::class)->hydrate($this->service(Config::class))
            ->log($this->service(ResultHandler::class), __METHOD__);
    }

    /** Renders a Settings page through its controller and the real views. */
    private function settingsPage(string $template, \Closure $open): string
    {
        $open();

        return $this->realRenderer->render($template, Cast::toStringKeyedArray($this->rendered[$template] ?? []));
    }

    /**
     * The row of one setting, from its `data-setting-key` to the next row or the end of its
     * section, whichever comes first, because the last row of a section has no next row in it.
     */
    private function rowOf(string $html, string $key): string
    {
        $start = strpos($html, 'data-setting-key="' . $key . '"');
        self::assertNotFalse($start, $key);
        $ends = array_filter([strpos($html, 'data-setting-key="', $start + 1), strpos($html, '</section>', $start)], static fn(int|false $at): bool => $at !== false);

        return $ends === [] ? substr($html, $start) : substr($html, $start, min($ends) - $start);
    }

    private function connectAPlex(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true, 'address' => 'plex.invalid', 'port' => 32400,
                'ssl' => false, 'base_url' => '', 'api_key' => 'key']];

            return $document;
        });
    }
}
