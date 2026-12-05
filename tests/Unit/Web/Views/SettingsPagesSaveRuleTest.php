<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * Holds the one rule every Settings page follows, which docs/SETTINGS_UI.md "Two kinds of page"
 * states: a page of settings holds values that wait for the Save button at the top right of the
 * page, and a page of things a person adds has an Add button and no setting of its own.
 *
 * The test reads every settings view and finds each registered setting it shows, by the row's
 * `data-setting-key` or by the control's name. A setting passes when its page has the page Save
 * button and its own row sends no request of its own, so a change to it waits for Save. Every
 * other setting acts at once, and it passes only when {@see ACTS_AT_ONCE} names it with the reason.
 * A new setting placed on a page of things a person adds, or saved by its own row on a page of
 * settings, therefore fails here until it moves or its reason is written down.
 */
#[ReadsFolders('src/Web/Views')]
final class SettingsPagesSaveRuleTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /**
     * The settings that act at once, each with the reason it cannot wait for a page Save button.
     *
     * @var array<string, string>
     */
    private const array ACTS_AT_ONCE = [
        'plex_provider.enabled' => 'The Tabularr Metadata Provider makes or ends the secret address at once, and the rows below it, the address among them, only exist while it is on. Its description says that it acts at once.',
    ];

    public function testEverySettingWaitsForThePageSaveButtonOrActsAtOnceForAListedReason(): void
    {
        $broken = [];
        foreach (self::shownSettings() as $page => $settings) {
            $hasSave = self::pageHasSaveButton($page);
            foreach ($settings as $key => $file) {
                $selfSaving = self::rowSavesItself($file, $key);
                if ($hasSave && !$selfSaving) {
                    continue;
                }
                if (!isset(self::ACTS_AT_ONCE[$key])) {
                    $broken[] = sprintf(
                        '%s on the %s page %s',
                        $key,
                        $page,
                        $hasSave ? 'saves itself instead of waiting for the page Save button' : 'is on a page with no Save button',
                    );
                }
            }
        }

        self::assertSame([], $broken, "Every setting a Settings page shows waits for that page's Save button, or acts at once for a reason this test lists:\n" . implode("\n", $broken));
    }

    public function testEveryListedReasonStillNamesASettingThatActsAtOnce(): void
    {
        $stale = [];
        foreach (array_keys(self::ACTS_AT_ONCE) as $key) {
            $found = false;
            foreach (self::shownSettings() as $page => $settings) {
                if (isset($settings[$key]) && (!self::pageHasSaveButton($page) || self::rowSavesItself($settings[$key], $key))) {
                    $found = true;
                }
            }
            if (!$found) {
                $stale[] = $key;
            }
        }

        self::assertSame([], $stale, 'These settings no longer act at once, so their reasons go: ' . implode(', ', $stale));
    }

    public function testTheMovedSettingsShowOnTheirNewPages(): void
    {
        $shown = self::shownSettings();

        self::assertArrayHasKey('episode_guard.another_episode', $shown['metadata'] ?? []);
        self::assertArrayHasKey('episode_guard.not_matched', $shown['metadata'] ?? []);
        self::assertArrayHasKey('library.new_paths_read_nfo', $shown['scanning'] ?? []);
        self::assertArrayHasKey('updates.channel', $shown['general'] ?? []);
        self::assertArrayNotHasKey('episode_guard.another_episode', $shown['connections'] ?? []);
        self::assertArrayNotHasKey('library.new_paths_read_nfo', $shown['libraries'] ?? []);
        self::assertArrayNotHasKey('updates.channel', $shown['status'] ?? []);
    }

    /**
     * Each settings page's shown settings, keyed by the page's view name, each with the file that
     * shows it.
     *
     * @return array<string, array<string, string>>
     */
    private static function shownSettings(): array
    {
        $keys = array_keys(SettingsRegistry::SETTING_DEFAULTS);
        $pages = [];
        foreach (self::viewFiles() as $file => $page) {
            $source = (string) file_get_contents($file);
            foreach ($keys as $key) {
                if (self::shows($source, $key)) {
                    $pages[$page][$key] ??= $file;
                }
            }
        }

        return $pages;
    }

    /**
     * Every settings view, keyed by path, with the page it belongs to: `pages/settings/<page>.php`
     * and everything under `partials/settings/<page>/`.
     *
     * @return array<string, string>
     */
    private static function viewFiles(): array
    {
        $files = [];
        foreach (glob(self::VIEWS_DIR . '/pages/settings/*.php') ?: [] as $file) {
            $files[$file] = basename($file, '.php');
        }
        foreach (glob(self::VIEWS_DIR . '/partials/settings/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $entry) {
                if ($entry instanceof \SplFileInfo && $entry->getExtension() === 'php') {
                    $files[$entry->getPathname()] = basename($dir);
                }
            }
        }

        return $files;
    }

    private static function shows(string $source, string $key): bool
    {
        $quoted = preg_quote($key, '/');
        foreach ([
            '/data-setting-key\s*=\s*"' . $quoted . '"/',
            '/name\s*=\s*"' . $quoted . '"/',
            '/(?:\$toggle|ToggleSwitch::setting)\(\s*\'' . $quoted . '\'/',
            '/SettingsChoice::html\(\s*\'' . $quoted . '\'/',
            '/"name"\s*=>\s*"' . $quoted . '"/',
            '/\'name\'\s*=>\s*\'' . $quoted . '\'/',
            '/\bname:\s*\'' . $quoted . '\'/',
            '/name="key"\s+value="' . $quoted . '"/',
        ] as $pattern) {
            if (preg_match($pattern, $source) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Whether the page's own view draws the page Save button. */
    private static function pageHasSaveButton(string $page): bool
    {
        $file = self::VIEWS_DIR . '/pages/settings/' . $page . '.php';

        return is_file($file) && str_contains((string) file_get_contents($file), 'id="settings-save-btn"');
    }

    /**
     * Whether the element that carries the setting's `data-setting-key` sends a request of its
     * own, or the view posts the setting to the single setting save, which saves it at once.
     */
    private static function rowSavesItself(string $file, string $key): bool
    {
        $source = (string) file_get_contents($file);
        $quoted = preg_quote($key, '/');
        if (preg_match('/name="key"\s+value="' . $quoted . '"/', $source) === 1) {
            return true;
        }

        return preg_match('/<[a-z]+\b[^>]*data-setting-key="' . $quoted . '"[^>]*\bhx-(?:post|put|patch|delete)=/s', $source) === 1
            || preg_match('/<[a-z]+\b[^>]*\bhx-(?:post|put|patch|delete)=[^>]*data-setting-key="' . $quoted . '"/s', $source) === 1;
    }
}
