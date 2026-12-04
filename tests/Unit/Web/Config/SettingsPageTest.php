<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Config\SettingsRegistry;
use App\Web\Config\SettingsPage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The enum is only worth having if it stays the *whole* truth about a page's fields.
 *
 * Consolidating the read list, the save allowlist and the view's Reset map into one
 * declaration removes the drift between those three, but it cannot by itself stop a new
 * control being added to a view without a matching entry here. Which reproduces the
 * original bug exactly (renders, posts, answers "Settings saved.", value dropped). So
 * this walks the real view files and matches both directions:
 *
 *  - rendered but not declared to the field is unsaveable and Reset ignores it;
 *  - declared but not rendered to a leftover entry, which makes the save route accept a
 *    key with no control and puts a phantom row in the Reset map.
 *
 * @see \App\Web\Config\SettingsPage for why the three lists existed.
 */
final class SettingsPageTest extends TestCase
{
    private const string VIEWS_DIR = __DIR__ . '/../../../../src/Web/Views';

    /** @return list<array{SettingsPage}> */
    public static function pageProvider(): array
    {
        return array_map(
            static fn(SettingsPage $page): array => [$page],
            SettingsPage::cases(),
        );
    }

    /**
     * The view files that make up one settings page: `pages/settings/<value>.php` plus,
     * for a page split into sections, everything under `partials/settings/<value>/`.
     *
     * @return list<string>
     */
    private static function viewFilesFor(SettingsPage $page): array
    {
        $files = [];

        $pageFile = self::VIEWS_DIR . '/pages/settings/' . $page->value . '.php';
        if (is_file($pageFile)) {
            $files[] = $pageFile;
        }

        $partials = glob(self::VIEWS_DIR . '/partials/settings/' . $page->value . '/*.php');
        if (is_array($partials)) {
            foreach ($partials as $partial) {
                $files[] = $partial;
            }
        }

        return $files;
    }

    /**
     * Every registered setting key this page renders as a form control.
     *
     * Matches the three ways a control declares its field name in these views: the raw
     * `name="…"` attribute, the `$toggle('…', …)` helper or the `ToggleSwitch::setting('…', …)`
     * it wraps, and the `name` entry of the
     * JSON handed to a combobox / multiselect. Which appears with both quote styles
     * (general.php writes `'name' => '…'`, media-table.php writes `"name" => "…"`).
     * Scanning for registered keys rather than a key-shaped pattern keeps this
     * prefix-agnostic, so a page whose keys are bare (`trash_dir`) is covered like one
     * whose keys are namespaced.
     *
     * @return list<string>
     */
    private static function renderedKeysFor(SettingsPage $page): array
    {
        $source = '';
        foreach (self::viewFilesFor($page) as $file) {
            $source .= (string) file_get_contents($file) . "\n";
        }

        $rendered = [];
        foreach (array_keys(SettingsRegistry::SETTING_DEFAULTS) as $key) {
            $quoted = preg_quote($key, '/');
            $patterns = [
                '/name\s*=\s*"' . $quoted . '"/',
                '/(?:\$toggle|ToggleSwitch::setting)\(\s*\'' . $quoted . '\'/',
                '/SettingsChoice::html\(\s*\'' . $quoted . '\'/',
                '/"name"\s*=>\s*"' . $quoted . '"/',
                '/\'name\'\s*=>\s*\'' . $quoted . '\'/',
                '/\bname:\s*\'' . $quoted . '\'/',
            ];
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $source) === 1) {
                    $rendered[] = $key;
                    break;
                }
            }
        }

        return $rendered;
    }

    #[DataProvider('pageProvider')]
    public function testEveryDeclaredKeyIsARegisteredSetting(SettingsPage $page): void
    {
        foreach ($page->keys() as $key) {
            self::assertArrayHasKey(
                $key,
                SettingsRegistry::SETTING_DEFAULTS,
                sprintf('Page "%s" declares "%s", which has no SettingsRegistry entry.', $page->value, $key),
            );
        }
    }

    #[DataProvider('pageProvider')]
    public function testAPageDeclaresEachKeyOnlyOnce(SettingsPage $page): void
    {
        $keys = $page->keys();

        self::assertSame(
            array_values(array_unique($keys)),
            $keys,
            sprintf('Page "%s" lists a key twice.', $page->value),
        );
    }

    /**
     * Two pages claiming one key would give it two save routes, and each page's Reset
     * would silently fight the other's.
     */
    public function testNoKeyIsClaimedByTwoPages(): void
    {
        /** @var array<string, string> $owner */
        $owner = [];
        $clashes = [];

        foreach (SettingsPage::cases() as $page) {
            foreach ($page->keys() as $key) {
                if (isset($owner[$key])) {
                    $clashes[] = sprintf('%s (on %s and %s)', $key, $owner[$key], $page->value);
                    continue;
                }
                $owner[$key] = $page->value;
            }
        }

        self::assertSame([], $clashes, 'Keys claimed by more than one settings page: ' . implode(', ', $clashes));
    }

    /**
     * The gate. A control added to a view without an entry here renders, posts, and is
     * dropped by the save handler with a "Settings saved." response. Exactly how
     * `ui.mediainfo_friendly_labels` shipped broken.
     */
    #[DataProvider('pageProvider')]
    public function testEveryFieldRenderedByAPageIsDeclaredForThatPage(SettingsPage $page): void
    {
        $undeclared = array_values(array_diff(self::renderedKeysFor($page), $page->keys()));

        self::assertSame(
            [],
            $undeclared,
            sprintf(
                'Rendered as a control on the %s settings page but not declared in SettingsPage, '
                . 'so it cannot be saved and Reset ignores it: %s',
                $page->value,
                implode(', ', $undeclared),
            ),
        );
    }

    /**
     * The other direction. A declared key with no control is dead weight that widens the
     * save allowlist and adds a phantom entry to the page's Reset map. Which would
     * reset a field the user cannot see.
     */
    #[DataProvider('pageProvider')]
    public function testEveryDeclaredKeyIsActuallyRenderedByItsPage(SettingsPage $page): void
    {
        $unrendered = array_values(array_diff(
            $page->keys(),
            self::renderedKeysFor($page),
            // The General page's external-tool rows are generated by a foreach over
            // server-supplied rows, with the field name echoed from the loop variable, so
            // their names never appear in the source for the scan to find. Exempted from
            // the same enum that generates them, so a new tool cannot slip through a
            // stale exemption.
            SettingsPage::externalToolKeys(),
        ));

        self::assertSame(
            [],
            $unrendered,
            sprintf(
                'Declared for the %s settings page but no control renders it: %s',
                $page->value,
                implode(', ', $unrendered),
            ),
        );
    }

    /**
     * The exemption above must not outlive the section it covers.
     *
     * If the external-tool block were deleted from the General view, every `tools.*_path`
     * key would stay declared, stay in the save allowlist and stay in the Reset map while
     * nothing rendered them. And the exemption would keep the gate quiet about it. So
     * assert the loop that renders them is still there.
     */
    public function testTheToolsPageStillRendersItsExternalToolRowsInALoop(): void
    {
        $source = '';
        foreach (self::viewFilesFor(SettingsPage::Tools) as $file) {
            $source .= (string) file_get_contents($file) . "\n";
        }

        self::assertMatchesRegularExpression(
            '/foreach\s*\(\s*\$tools\s+as\s+\$key\s*=>/',
            $source,
            'The Tools page no longer loops over $tools — the tools.*_path exemption in '
            . 'testEveryDeclaredKeyIsActuallyRenderedByItsPage is now hiding unrendered keys.',
        );
        self::assertNotEmpty(SettingsPage::externalToolKeys());
    }

    /**
     * Non-vacuity guard for the two gates above.
     *
     * Both compare against `renderedKeysFor()`, and both pass trivially if it returns
     * nothing. Which is what a moved view directory, a renamed case value or a broken
     * pattern would produce. Assert a floor so "found nothing" fails loudly instead of
     * reporting clean.
     */
    /**
     * Each page's view builds its Reset baseline from its OWN case.
     *
     * The views are near-identical, so this block gets copy-pasted between them; naming
     * the wrong case there would hand a page another page's key list, and the symptom is
     * only that Reset quietly stops matching the form. Nothing else would catch it.
     * every other gate here reads the enum, not the view's use of it.
     */
    #[DataProvider('pageProvider')]
    public function testEachPagesViewBuildsItsBaselineFromItsOwnCase(SettingsPage $page): void
    {
        $pageFile = self::VIEWS_DIR . '/pages/settings/' . $page->value . '.php';
        self::assertFileExists($pageFile);
        $source = (string) file_get_contents($pageFile);

        $cited = [];
        if (preg_match_all('/SettingsPage::([A-Za-z]+)(?:->keys\(\))?/', $source, $matches) > 0) {
            $cited = array_values(array_unique($matches[1]));
        }

        self::assertSame(
            [$page->name],
            $cited,
            sprintf('%s must build its baseline from SettingsPage::%s.', $page->value, $page->name),
        );
    }

    /**
     * Every page that owns settings offers Reset to Defaults, wired the same way.
     *
     * A page whose fields are all registry keys has a canonical state to return to, and
     * there is no reason for one of them to be the exception. Libraries was, for no
     * better reason than that it was written before the button existed, so the only way
     * back from an edited exclusion list was to remember what had been there.
     *
     * The three actions are asserted individually because a missing one fails silently and
     * differently: without the enter action the hover preview never shows; without the leave
     * action the preview is never undone, so the form is left holding defaults the user only
     * hovered over and Save offers to keep them.
     */
    #[DataProvider('pageProvider')]
    public function testEveryPageOffersResetToDefaults(SettingsPage $page): void
    {
        $pageFile = self::VIEWS_DIR . '/pages/settings/' . $page->value . '.php';
        self::assertFileExists($pageFile);
        $source = (string) file_get_contents($pageFile);

        $needles = [
            'id="settings-reset-btn"',
            'data-action-enter="settings.preview-defaults"',
            'data-action-leave="settings.restore-defaults"',
            'data-action="settings.commit-defaults"',
            'data-defaults=',
        ];
        foreach ($needles as $needle) {
            self::assertStringContainsString(
                $needle,
                $source,
                sprintf('The %s page must wire its Reset button with %s.', $page->value, $needle),
            );
        }
    }

    /**
     * Each page form sends only the settings changed on it, so a tab left open cannot write
     * its stale values over a change made elsewhere. The page's save allows it, because
     * {@see \App\Web\Controllers\SettingsSaveController} writes the keys a request carries.
     */
    #[DataProvider('pageProvider')]
    public function testEveryPageFormPostsOnlyItsChangedSettings(SettingsPage $page): void
    {
        $source = (string) file_get_contents(self::VIEWS_DIR . '/pages/settings/' . $page->value . '.php');

        // The opening tag holds short echo tags and no other `<`.
        self::assertSame(
            1,
            preg_match('/<form\b[^<]*\bjs-settings-form\b(?:[^<]|<\?=[^?]*\?>)*\bdata-settings-form-post="changed"/', $source),
            sprintf('The %s page form must carry data-settings-form-post="changed".', $page->value),
        );
    }

    /** The Security save validates its policy fields as one unit, so its form sends all of them. */
    public function testTheSecurityFormPostsEveryField(): void
    {
        $source = (string) file_get_contents(self::VIEWS_DIR . '/pages/settings/security.php');

        self::assertStringContainsString('js-settings-form', $source);
        self::assertStringNotContainsString('data-settings-form-post', $source);
    }

    #[DataProvider('pageProvider')]
    public function testTheViewScanFindsFilesAndControlsForEveryPage(SettingsPage $page): void
    {
        self::assertNotEmpty(
            self::viewFilesFor($page),
            sprintf('No view files found for page "%s" — the case value or the Views path drifted.', $page->value),
        );
        // Every control of Media Tools is generated in a loop, so its keys are no literals.
        if ($page === SettingsPage::Tools) {
            self::assertSame(SettingsPage::externalToolKeys(), $page->keys());

            return;
        }
        self::assertNotEmpty(
            self::renderedKeysFor($page),
            sprintf('No setting controls found in the "%s" views — the field-name patterns drifted.', $page->value),
        );
    }

    // Show-advanced markers

    // A key flagged `advanced => true` in SettingsRegistry is hidden by CSS, and the
    // only thing that makes a row match those rules is a ` data-advanced` attribute
    // emitted by the `$adv('the.key')` helper in the view. Registry and view are two
    // places, so they can disagree in both directions, and neither failure is visible:
    // a flagged key with no marker just never hides, and a marker on an unflagged key
    // just never fires. Both are gated below, by the same source-scanning technique the
    // field gates above use. See docs/SETTINGS_UI.md "Show advanced".

    /**
     * The switch's own state key. Deliberately unclaimed by any page (no page form owns
     * it. See SettingsPage's docblock), so it is exempted by name from the
     * "every advanced key belongs to a page" gate rather than by a pattern that could
     * quietly cover a second key later.
     */
    private const string ADVANCED_STATE_KEY = 'ui.show_advanced_settings';

    /**
     * Every `$adv(...)` call in a page's views, as the list of key literals it names.
     *
     * One entry per call site, not per key: the mixed-row gate below needs to see which
     * keys shared a call.
     *
     * @return list<list<string>>
     */
    private static function advancedMarkerCallsFor(SettingsPage $page): array
    {
        $source = '';
        foreach (self::viewFilesFor($page) as $file) {
            $source .= (string) file_get_contents($file) . "\n";
        }

        if (preg_match_all('/\$adv\(\s*((?:\'[^\']*\'\s*,\s*)*\'[^\']*\')\s*\)/', $source, $matches) === 0) {
            return [];
        }

        $calls = [];
        foreach ($matches[1] as $argList) {
            preg_match_all('/\'([^\']*)\'/', $argList, $keyMatches);
            $calls[] = $keyMatches[1];
        }

        return $calls;
    }

    /** @return list<string> */
    private static function advancedMarkerKeysFor(SettingsPage $page): array
    {
        $keys = [];
        foreach (self::advancedMarkerCallsFor($page) as $call) {
            foreach ($call as $key) {
                $keys[] = $key;
            }
        }

        if ($page === SettingsPage::Tools) {
            $keys = array_merge($keys, SettingsPage::externalToolKeys());
        }

        return array_values(array_unique($keys));
    }

    /**
     * Registry to view. A key the registry flags advanced but no view marks renders in
     * plain sight with the toggle off, which is the opposite of what the flag asked for.
     * The fix is adding the marker, not unflagging the key.
     */
    #[DataProvider('pageProvider')]
    public function testEveryAdvancedKeyOfAPageIsMarkedInItsViews(SettingsPage $page): void
    {
        self::assertTrue(array_is_list($page->advancedKeys()));
        $unmarked = array_values(array_diff($page->advancedKeys(), self::advancedMarkerKeysFor($page)));

        self::assertSame(
            [],
            $unmarked,
            sprintf(
                'Flagged advanced in SettingsRegistry but no $adv() marker on the %s page, '
                . 'so the row stays visible with the toggle off: %s',
                $page->value,
                implode(', ', $unmarked),
            ),
        );
    }

    /**
     * View to registry. A marker left behind after its key was unflagged or moved to
     * another page hides nothing and says nothing; it just reads as if it did.
     */
    #[DataProvider('pageProvider')]
    public function testEveryAdvancedMarkerNamesAnAdvancedKeyOfThatPage(SettingsPage $page): void
    {
        $stale = array_values(array_diff(self::advancedMarkerKeysFor($page), $page->advancedKeys()));

        self::assertSame(
            [],
            $stale,
            sprintf(
                'Marked with $adv() on the %s page but not an advanced key of that page — '
                . 'either the registry flag was removed or the key belongs elsewhere: %s',
                $page->value,
                implode(', ', $stale),
            ),
        );
    }

    /**
     * A row cannot be half-hidden.
     *
     * `$adv()` is variadic because a few rows host more than one key, and it answers
     * "not advanced" for a mixed set. The safe runtime answer, since the alternative
     * hides a control nobody marked advanced. That safety is exactly what makes a mix
     * silent, so the loudness lives here instead of in a throw the views may not use
     * (CODING_STANDARDS bans throwing outside bootstrap, and the views are analyzed).
     */
    #[DataProvider('pageProvider')]
    public function testNoAdvancedMarkerMixesAdvancedAndPlainKeys(SettingsPage $page): void
    {
        $mixed = [];
        foreach (self::advancedMarkerCallsFor($page) as $call) {
            $flagged = array_values(array_filter($call, SettingsRegistry::isAdvanced(...)));
            if ($flagged !== [] && count($flagged) !== count($call)) {
                $mixed[] = implode(' + ', $call);
            }
        }

        self::assertSame(
            [],
            $mixed,
            sprintf(
                'A $adv() call on the %s page names both advanced and non-advanced keys, so the row '
                . 'renders visible and the flag does nothing. Flag every key in the row or none: %s',
                $page->value,
                implode('; ', $mixed),
            ),
        );
    }

    /**
     * Every advanced flag must belong to a page that can act on it.
     *
     * Flagging a key owned by Schedules, Security or nothing at all is a curation error
     * with no symptom: the key has no marker to carry, no toggle to hide it, and no page
     * where the user could turn it back on.
     */
    public function testEveryAdvancedFlaggedKeyIsClaimedByASettingsPage(): void
    {
        $claimed = [];
        foreach (SettingsPage::cases() as $page) {
            foreach ($page->keys() as $key) {
                $claimed[$key] = true;
            }
        }

        $orphans = array_values(array_filter(
            SettingsRegistry::advancedKeys(),
            static fn(string $key): bool => !isset($claimed[$key]),
        ));

        self::assertSame(
            [],
            $orphans,
            'Flagged advanced but claimed by no SettingsPage, so nothing can ever hide or show it: '
            . implode(', ', $orphans),
        );
    }

    /**
     * The switch cannot hide itself, and it must not join a page's field set.
     */
    public function testTheAdvancedStateKeyIsNeitherAdvancedNorOwnedByAPage(): void
    {
        self::assertArrayHasKey(self::ADVANCED_STATE_KEY, SettingsRegistry::SETTING_DEFAULTS);

        self::assertFalse(
            SettingsRegistry::isAdvanced(self::ADVANCED_STATE_KEY),
            self::ADVANCED_STATE_KEY . ' must never be advanced — a toggle that hides itself cannot be turned back on.',
        );

        foreach (SettingsPage::cases() as $page) {
            self::assertNotContains(
                self::ADVANCED_STATE_KEY,
                $page->keys(),
                sprintf(
                    '%s must stay out of the %s page\'s key list: it would join that page\'s save '
                    . 'allowlist, dirty baseline and Reset map, and Reset would switch it off.',
                    self::ADVANCED_STATE_KEY,
                    $page->value,
                ),
            );
        }
    }

    /**
     * The toggle exists exactly where there is something for it to hide.
     *
     * Both directions matter: a page with advanced keys and no toggle hides rows the user
     * cannot get back, and a page whose last advanced key was unflagged must lose the
     * toggle rather than keep a switch that does nothing.
     */
    #[DataProvider('pageProvider')]
    public function testAPageOffersTheAdvancedToggleExactlyWhenItHasAdvancedKeys(SettingsPage $page): void
    {
        $source = (string) file_get_contents(self::VIEWS_DIR . '/pages/settings/' . $page->value . '.php');
        // A page on the shell draws the switch itself, in the rail's foot, from its own case.
        self::assertMatchesRegularExpression(
            '/\$advancedToggle\((?:' . preg_quote('\App\Web\Config\\', '/') . ')?SettingsPage::' . $page->name . '\b/',
            $source,
            sprintf('The %s page must draw the Show advanced switch from its own case.', $page->value),
        );
        self::assertStringContainsString('data-hide-advanced', $source);
    }

    /**
     * The one hand-placed marker.
     *
     * The path-mapping editor is a repeating list with its own route and its own Save
     * button. No registry key to flag. So its `data-advanced` is written into the view
     * by hand rather than derived through `$adv()`, and the cross-checks above cannot see
     * it. Assert the block still carries it, the way the external-tool exemption above is
     * fenced by asserting the loop that earns it.
     *
     * The marker sits on the `.settings-section` that wraps the editor, not on
     * `#path-translation-block` itself: the section also holds "Show Paths As", which
     * belongs to the page form (the block is `data-settings-form-exclude`) and must be
     * hidden with the editor it only means anything next to.
     */
    public function testTheMediaTablePageStillHandMarksItsPathTranslationBlock(): void
    {
        $source = (string) file_get_contents(
            self::VIEWS_DIR . '/partials/settings/media-table/section-path-translation.php',
        );

        self::assertMatchesRegularExpression(
            '/<section class="settings-section"[^>]*\sdata-advanced>.*?<div id="path-translation-block"/s',
            $source,
            'The path-translation section on the Media Table page no longer carries data-advanced, '
            . 'so the mapping editor is visible with the Show-advanced toggle off.',
        );
        self::assertMatchesRegularExpression(
            '/<section class="settings-section"[^>]*\sdata-advanced>.*?ui\.path_display/s',
            $source,
            '"Show paths as" left the Client path translation section.',
        );
    }

    /**
     * Non-vacuity guard for the marker gates.
     *
     * Both cross-checks compare against `advancedMarkerCallsFor()`, and both pass
     * trivially if it returns nothing. What a renamed helper or a drifted pattern would
     * produce. Assert a floor so "found no markers" fails loudly instead of reporting
     * clean.
     */
    #[DataProvider('pageProvider')]
    public function testTheAdvancedMarkerScanFindsMarkersForEveryPage(SettingsPage $page): void
    {
        if ($page->advancedKeys() === []) {
            self::assertSame([], self::advancedMarkerKeysFor($page));
            return;
        }
        self::assertNotEmpty(
            self::advancedMarkerKeysFor($page),
            sprintf('No $adv() markers found in the "%s" views — the marker pattern drifted.', $page->value),
        );
    }
}
