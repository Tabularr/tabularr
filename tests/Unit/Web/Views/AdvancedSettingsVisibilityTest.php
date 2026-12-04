<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use App\Web\Config\SettingsPage;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * What the five settings pages actually look like once the Show-advanced switch is off.
 *
 * `SettingsPageTest` reads the view *sources* and checks the `$adv()` markers against the
 * registry. That catches a missing or stale marker, and it is blind to the only two things
 * that can still go wrong once the markers are right. Both of which are about the shape of
 * the rendered page, so this test renders it:
 *
 *  1. What is left behind. Hiding is CSS, and CSS hides the marked element. A
 *     `.settings-section` whose every card or row is marked keeps its heading and bottom
 *     margin unless the section carries the marker too, so a marker on the rows alone
 *     leaves a heading standing over nothing.
 *  2. What the page posts. Advanced rows stay in the DOM and in the form on purpose.
 *     a control that posts only what it drew is how a save silently deletes a hidden key's
 *     stored value. The switch is a view input, so the same page can be rendered both ways
 *     and the two payloads compared field for field. Nothing else in the suite would notice
 *     a view growing an `if (!$showAdvanced)`.
 *
 * The visibility helpers below mirror the one `settings.css` rule keyed on
 * `data-hide-advanced`. The stylesheet is the authority. Change a selector there and
 * these move with it. See docs/SETTINGS_UI.md, "Show advanced".
 */
final class AdvancedSettingsVisibilityTest extends TestCase
{
    /** @return array<string, array{SettingsPage}> */
    public static function pageProvider(): array
    {
        $cases = [];
        foreach (SettingsPage::cases() as $page) {
            $cases[$page->value] = [$page];
        }

        return $cases;
    }

    /** @return array<string, array{SettingsPage}> */
    public static function advancedPageProvider(): array
    {
        return array_filter(
            self::pageProvider(),
            static fn(array $row): bool => $row[0]->advancedKeys() !== [],
        );
    }

    /**
     * No visible section is left with every card inside it hidden.
     *
     * Such a section renders its icon, title and description above an empty gap.
     */
    #[DataProvider('pageProvider')]
    public function testNoSectionContainerIsLeftEmpty(SettingsPage $page): void
    {
        $xpath = $this->xpath($this->render($page, showAdvanced: false));

        $examined = 0;
        $stranded = [];
        foreach ($this->elements($xpath, '//*[' . self::hasClass('settings-section') . ']') as $section) {
            if ($this->isHidden($section)) {
                continue;
            }

            $cards = $this->elements($xpath, './*[' . self::hasClass('card') . ']', $section);
            if ($cards === []) {
                continue;
            }

            ++$examined;
            foreach ($cards as $card) {
                if (!$this->isMarkedOrInsideMarked($card)) {
                    continue 2;
                }
            }

            $stranded[] = $this->describe($xpath, $section);
        }

        self::assertGreaterThan(
            0,
            $examined,
            sprintf('The %s page rendered no visible .settings-section with a .card, so nothing was checked.', $page->value),
        );
        self::assertSame(
            [],
            $stranded,
            sprintf(
                'On the %s page with Show advanced off, a .settings-section stays visible with every '
                . '.card inside it hidden, so its heading stands over nothing. Mark the '
                . 'section itself with $adv() or data-advanced: %s',
                $page->value,
                implode('; ', $stranded),
            ),
        );
    }

    /**
     * A section that still shows must still have something to show.
     *
     * No rule hides a section because its rows are hidden. A section whose every row is
     * marked, or sits inside a marked block, keeps its heading and card and loses its
     * contents unless the section carries the marker too.
     */
    #[DataProvider('pageProvider')]
    public function testNoVisibleCardLosesEveryRowItHas(SettingsPage $page): void
    {
        $xpath = $this->xpath($this->render($page, showAdvanced: false));

        $hollow = [];
        foreach ($this->elements($xpath, '//*[' . self::hasClass('settings-section') . ']') as $card) {
            if ($this->isHidden($card)) {
                continue;
            }

            $rows = $this->elements($xpath, './/*[' . self::hasClass('settings-row') . ']', $card);
            if ($rows === []) {
                // An info-only card. A preview, a status panel, an action list. It has no
                // rows to lose, and it hides only when its section is declared advanced.
                continue;
            }

            foreach ($rows as $row) {
                if (!$this->isMarkedOrInsideMarked($row)) {
                    continue 2;
                }
            }

            $hollow[] = $this->describe($xpath, $card);
        }

        self::assertSame(
            [],
            $hollow,
            sprintf(
                'On the %s page with Show advanced off, a section renders its heading and card with every '
                . 'row under it hidden. Hidden rows do not hide their section, so mark the section itself '
                . 'with $adv() or data-advanced: %s',
                $page->value,
                implode('; ', $hollow),
            ),
        );
    }

    /**
     * The load-bearing one: hiding changes nothing about what the page would post.
     *
     * Every field the form carries with the switch on it carries with the switch off, under
     * the same name. This is the recorded bug class. A narrowed payload deletes the stored
     * bindings of the fields it dropped. And the reason the rows are hidden with CSS rather
     * than skipped in PHP.
     */
    #[DataProvider('pageProvider')]
    public function testHidingChangesNothingAboutWhatThePagePosts(SettingsPage $page): void
    {
        $shown = $this->fieldNames($this->render($page, showAdvanced: true));
        $hidden = $this->fieldNames($this->render($page, showAdvanced: false));

        self::assertNotSame([], $shown, 'The rendered page carries no named fields at all — the scan drifted.');
        self::assertSame(
            $shown,
            $hidden,
            sprintf(
                'The %s page posts a different set of fields with Show advanced off. Hiding must be CSS only: '
                . 'a control that posts only what it drew is how a save wipes the stored value of a key the '
                . 'user could not see.',
                $page->value,
            ),
        );
    }

    /**
     * The switch itself: rendered once, nameless, and honest about the stored state.
     *
     * Nameless because it sits inside the page form. A name would put it in the save
     * payload and in the Reset baseline's dirty tracking, and Save would light up because
     * the user looked at some settings.
     */
    #[DataProvider('advancedPageProvider')]
    public function testTheSwitchIsRenderedOnceNamelessAndReflectsTheStoredState(SettingsPage $page): void
    {
        foreach ([true, false] as $showAdvanced) {
            $html = $this->render($page, showAdvanced: $showAdvanced);
            $xpath = $this->xpath($html);

            $toggles = $this->elements($xpath, '//input[@id="show-advanced-toggle"]');
            self::assertCount(1, $toggles, 'Exactly one Show-advanced switch per page.');
            self::assertFalse(
                $toggles[0]->hasAttribute('name'),
                'The switch must stay out of the page form: a named input joins the save payload and the '
                . 'Reset baseline.',
            );
            self::assertSame(
                $showAdvanced,
                $toggles[0]->hasAttribute('checked'),
                'The switch must show the stored state, not the default.',
            );

            $pageDiv = $this->elements($xpath, '//*[' . self::hasClass('settings-page') . ']')[0] ?? null;
            self::assertInstanceOf(DOMElement::class, $pageDiv);
            self::assertSame(
                !$showAdvanced,
                $pageDiv->hasAttribute('data-hide-advanced'),
                'The attribute the CSS keys on must follow the stored state exactly.',
            );
        }
    }

    // The CSS, in PHP

    // One rule hides things while `.settings-page[data-hide-advanced]` is set: settings.css
    // hides any `[data-advanced]` element and everything inside it. The helpers below are
    // that rule and nothing more. A section whose every row is advanced stays visible
    // unless the section carries the marker itself.

    private function isMarkedOrInsideMarked(DOMElement $element): bool
    {
        for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
            if ($node->hasAttribute('data-advanced')) {
                return true;
            }
        }

        return false;
    }

    private function isHidden(DOMElement $element): bool
    {
        return $this->isMarkedOrInsideMarked($element);
    }

    // Rendering

    private function render(SettingsPage $page, bool $showAdvanced): string
    {
        $_SESSION['_csrf_token'] = 'test-token';

        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        // Development mode on, so the Table-rendering section renders and its eight
        // advanced rows are part of what this test sees. The install that hides it is
        // covered by MediaTableSettingsViewTest.
        $renderer->setGlobal('developmentMode', true);

        return $renderer->render(
            'pages/settings/' . $page->value . '.php',
            self::payloadFor($page) + ['showAdvancedSettings' => $showAdvanced],
        );
    }

    /** @return array<string, mixed> */
    private static function payloadFor(SettingsPage $page): array
    {
        $shared = [
            'values'   => [],
            'defaults' => SettingsRegistry::SETTING_DEFAULTS,
        ];

        return $shared + match ($page) {
            SettingsPage::General => [
                'config'            => null,
                'themes'            => ['dark' => 'Dark', 'light' => 'Light', 'auto' => 'Auto'],
                'csrfToken'         => 'test-token',
                'client_mounts'     => [],
                'client_filesystem' => 'native',
                'external_tools'    => [],
                'automaticTimezone' => 'Europe/Berlin',
            ],
            SettingsPage::MediaTable => [
                'columnPresets' => [],
                'filterPresets' => [],
                'stylePresets'  => [],
                'libraries'     => [],
            ],
            SettingsPage::Tools => [
                'external_tools' => array_fill_keys(
                    SettingsPage::externalToolKeys(),
                    ['label' => 'Tool', 'desc' => 'Purpose', 'path' => '', 'resolved' => 'tool', 'status' => ''],
                ),
            ],
            SettingsPage::Backups => [
                'supportExportDir' => 'C:/tmp',
            ],
            // The Tabularr Metadata Provider on, so the Custom Metadata Provider for Plex rows and the advanced Address for
            // Plex among them are part of what this test sees.
            SettingsPage::Metadata => [
                'plexProviderOn' => true,
            ],
            SettingsPage::Scanning,
            SettingsPage::Tasks,
            SettingsPage::FileNaming,
            SettingsPage::Database,
            SettingsPage::Events,
            SettingsPage::Logs,
            SettingsPage::Trash => [],
        };
    }

    // DOM plumbing

    /** @return list<string> the names the page would post, sorted and deduplicated */
    private function fieldNames(string $html): array
    {
        $names = [];
        foreach ($this->elements($this->xpath($html), '//*[@name]') as $field) {
            $names[$field->getAttribute('name')] = true;
        }

        $sorted = array_keys($names);
        sort($sorted);

        return $sorted;
    }

    /** An XPath predicate for one whole class token, the `.foo` of CSS. */
    private static function hasClass(string $class): string
    {
        return sprintf("contains(concat(' ', normalize-space(@class), ' '), ' %s ')", $class);
    }

    /** @return list<DOMElement> */
    private function elements(DOMXPath $xpath, string $expression, ?DOMElement $context = null): array
    {
        $nodes = $xpath->query($expression, $context);
        self::assertNotFalse($nodes, 'Bad XPath: ' . $expression);

        $elements = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /** Enough of an element to find it in the view. The heading it wears, or its id. */
    private function describe(DOMXPath $xpath, DOMElement $element): string
    {
        $headings = $this->elements($xpath, './/*[' . self::hasClass('settings-section-text') . ']/h2', $element);
        if ($headings !== []) {
            return trim((string) preg_replace('/\s+/', ' ', $headings[0]->textContent));
        }

        return $element->getAttribute('id') !== ''
            ? '#' . $element->getAttribute('id')
            : '<' . $element->tagName . ' class="' . $element->getAttribute('class') . '">';
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<meta charset="utf-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
