<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Config\SettingsRegistry;
use App\Web\Config\AppDestination;
use App\Web\Config\Feature;
use App\Web\Config\SettingsDestination;
use App\Web\Config\SettingsPage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Each feature's settings say the same thing in Setup and on their Settings page: every name is
 * the `<strong>` of the setting's row on that page, which the settings search reads, every
 * description is drawn from {@see Feature}, and every key is one setting stored in the database
 * that the page saves, so a change in one place shows in the other.
 *
 * Mirrors: src/Web/Config/Feature.php.
 */
final class FeatureSettingsAgreeTest extends TestCase
{
    /** The view file of each feature's section on its Settings page. */
    private const array SECTIONS = [
        'new-subtitles'  => 'src/Web/Views/partials/settings/scanning/section-new-subtitles.php',
        'title-matching' => 'src/Web/Views/partials/settings/metadata/section-title-matching.php',
        'wrong-episodes' => 'src/Web/Views/partials/settings/metadata/section-title-matching.php',
        'online-presets' => 'src/Web/Views/partials/settings/media-table/section-presets.php',
    ];

    /**
     * The step holds New Subtitles and title matching, the wrong episode guard's two switches,
     * and Online Presets, the one setting that lets Tabularr ask presets.tabularr.com for
     * anything by itself. Accepting task results by default stays on the Tasks page, because it
     * is how a task behaves rather than a feature.
     */
    public function testTheStepHoldsTheFeaturesTheOwnerChose(): void
    {
        self::assertSame(
            [
                'new-subtitles'  => ['new_subtitles.enabled'],
                'title-matching' => ['metadata.match_titles'],
                'wrong-episodes' => ['episode_guard.another_episode', 'episode_guard.not_matched'],
                'online-presets' => ['ui.online_presets'],
            ],
            array_combine(
                array_map(static fn(Feature $feature): string => $feature->value, Feature::cases()),
                array_map(static fn(Feature $feature): array => array_map(static fn($setting): string => $setting->key, $feature->switches()), Feature::cases()),
            ),
        );
        foreach (Feature::cases() as $feature) {
            self::assertNotContains('tasks.default_auto_accept', array_map(static fn($setting): string => $setting->key, $feature->settings()));
        }
        self::assertSame([SettingsDestination::Metadata, 'title-matching'], [Feature::TitleMatching->settingsPage(), Feature::TitleMatching->settingsSection()]);
        self::assertSame([SettingsDestination::Metadata, 'title-matching'], [Feature::WrongEpisodes->settingsPage(), Feature::WrongEpisodes->settingsSection()]);
        self::assertSame([SettingsDestination::MediaTable, 'presets'], [Feature::OnlinePresets->settingsPage(), Feature::OnlinePresets->settingsSection()]);
    }

    /**
     * A feature with more than one switch has no other setting, because a setting under a
     * switch dims while that one switch is off.
     */
    #[DataProvider('features')]
    public function testASettingThatIsNoSwitchFollowsTheFeaturesOneSwitch(Feature $feature): void
    {
        $switches = $feature->switches();
        self::assertEquals(array_slice($feature->settings(), 0, count($switches)), $switches, 'The switches come first.');
        if (count($switches) > 1) {
            self::assertEquals($switches, $feature->settings());
        }
    }

    /** @return iterable<string, array{Feature}> */
    public static function features(): iterable
    {
        foreach (Feature::cases() as $feature) {
            yield $feature->label() => [$feature];
        }
    }

    #[DataProvider('features')]
    public function testEachSettingsRowOnItsPageCarriesTheSameName(Feature $feature): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/' . self::SECTIONS[$feature->value]);

        self::assertStringContainsString('id="' . $feature->settingsSection() . '"', $source);
        foreach ($feature->settings() as $setting) {
            self::assertSame(
                1,
                preg_match('~data-setting-key="' . preg_quote($setting->key, '~') . '"[^>]*>.*?<strong(?: id="[^"]*")?>' . preg_quote($setting->label, '~') . '</strong>~s', $source),
                $setting->key . ' is named ' . $setting->label . ' on its Settings page.',
            );
            self::assertSame(1, substr_count($source, 'data-setting-key="' . $setting->key . '"'), $setting->key);
        }
    }

    #[DataProvider('features')]
    public function testEachSettingIsOneStoredSettingItsPageSaves(Feature $feature): void
    {
        foreach ($feature->settings() as $setting) {
            $definition = SettingsRegistry::SETTING_DEFAULTS[$setting->key] ?? null;
            self::assertIsArray($definition, $setting->key);
            self::assertSame(SettingsRegistry::STORE_DB, $definition['store'], $setting->key . ' lives where the step writes it.');
            self::assertNotSame('', $setting->description);
        }
        foreach ($feature->switches() as $switch) {
            self::assertSame('bool', SettingsRegistry::SETTING_DEFAULTS[$switch->key]['type'] ?? null, $switch->key . ' is a switch.');
        }
        if ($feature->settingsPage() === SettingsDestination::Scanning) {
            foreach ($feature->settings() as $setting) {
                self::assertContains($setting->key, SettingsPage::Scanning->keys(), $setting->key . ' is saved by the Scanning page.');
            }
        }
    }

    /**
     * The Features step of Setup says in plain words what the Shows Another Episode switch lists, with
     * "a different episode from" rather than the stiff "another episode than".
     */
    public function testTheWrongEpisodeBriefSaysADifferentEpisode(): void
    {
        self::assertSame(
            'Lists each file that a media server shows as a different episode from the one Tabularr is sure it holds.',
            Feature::WrongEpisodes->settings()[0]->setupDescription(),
        );
    }

    public function testEachFeaturesPageIsAnAlertPageOfItsOwn(): void
    {
        $pages = array_values(array_filter(array_map(static fn(Feature $feature): ?AppDestination => $feature->page(), Feature::cases())));

        self::assertSame([AppDestination::NewSubtitles, AppDestination::ReviewMatches], $pages, 'The wrong episode guard and Online Presets have no page of their own.');
        foreach (Feature::withPages() as $feature) {
            $page = $feature->page();
            self::assertNotNull($page);
            self::assertContains($page, AppDestination::alertPages());
            self::assertSame($feature, Feature::forPage($page));
        }
        self::assertNull(Feature::forPage(AppDestination::Staged));
    }
}
