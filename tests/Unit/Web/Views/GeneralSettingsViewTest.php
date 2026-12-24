<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Cli\FinishedOutput;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Guards the General page's timezone picker presentation: the zone "Automatic"
 * resolves to is an info callout under the control, shown only while Automatic
 * is what is selected. Plus two smaller presentation contracts on the same page.
 * the time-display options and the unit chip on Event History Retention.
 */
final class GeneralSettingsViewTest extends TestCase
{
    /**
     * Time-display options are names. What each produces is its description in the open menu,
     * the locale form included, because nobody can choose a month name and a 12-hour clock on
     * purpose without seeing them.
     */
    public function testTimeDisplayOptionsAreNamesAndTheirDescriptionsCarryExamples(): void
    {
        $html = $this->render([]);

        $options = $this->comboOptions($html, 'general.date_format');
        self::assertSame(['relative' => 'Relative', 'iso' => 'Absolute', 'locale' => 'Local Format'], $options);
        self::assertSame([
            'relative' => 'Shows 3 hours ago.',
            'iso' => 'Shows 2026-05-31 14:22:00.',
            'locale' => 'Shows May 31, 2026, 2:22 PM, written in the language of your browser.',
        ], $this->comboOptions($html, 'general.date_format', 'description'));
    }

    /**
     * The "Days" chip on Event History Retention is the shared
     * {@see \App\Web\Presenters\SettingsUnitChip} recipe, not a bare span.
     *
     * It was a bare `<span class="control-affix-unit">Days</span>` for a while, and
     * that class carries only the geometry. Absolute, parked on the field's trailing
     * edge. Padding, fill, radius and type size all live on `.badge`/`.badge--muted`,
     * so without them the word rendered as raw text sitting over the number.
     */
    public function testEventRetentionNoLongerLivesOnGeneral(): void
    {
        self::assertStringNotContainsString('events.retention_days', $this->render([]));
    }

    /** One control per key the page declares, and no control for a key it does not. */
    public function testGeneralContainsOneControlPerKeyItOwns(): void
    {
        $xpath = $this->xpath($this->render([]));
        foreach (\App\Web\Config\SettingsPage::General->keys() as $key) {
            self::assertSame(1, $this->queryCount(
                $xpath,
                '//*[(@name="' . $key . '" and not(@type="radio")) or contains(@data-combo, \'"name":"' . $key . '"\')]'
                . ' | //*[@role="radiogroup"][.//input[@name="' . $key . '"]]',
            ));
        }
    }

    /**
     * The Safety section leads the page in the accent card, and each of its three settings is
     * a large control of names. The anchor is the section id, because every Read
     * Only refusal links straight at it and a reader who followed one has to land on the row.
     */
    public function testSafetyLeadsThePageWithThreeLargeChoices(): void
    {
        $html = $this->render([]);
        $xpath = $this->xpath($html);

        $first = $xpath->query('(//section[contains(@class, "settings-section")])[1]/@id');
        self::assertNotFalse($first);
        self::assertSame(\App\Web\Presenters\LibraryAccessLink::SECTION, $first->item(0)?->nodeValue);
        self::assertSame(1, $this->queryCount($xpath, '//section[@id="safety"]/div[contains(@class, "card--accent")]'));
        self::assertSame(['1' => 'Read Only', '0' => 'Read and Write'], $this->choiceNames($xpath, 'library_read_only'));
        self::assertSame(['0' => 'Refused', '1' => 'Allowed'], $this->choiceNames($xpath, 'tasks_outside_libraries'));
        self::assertSame(['install' => 'Automatic', 'wait-when-unsure' => 'Wait When Unsure', 'always-wait' => 'Always Wait'], $this->choiceNames($xpath, 'tasks.default_finished_output'));
        self::assertSame(3, $this->queryCount($xpath, '//section[@id="safety"]//*[contains(concat(" ", @class, " "), " segmented-control--fill ")]'));
        self::assertSame(0, $this->queryCount($xpath, '//section[@id="safety"]//*[contains(@class, "segmented-control--lg")]'));
        self::assertStringContainsString(
            'Read Only stops every task and action that creates, changes, moves, or deletes a file.',
            strip_tags($html),
        );
    }

    /**
     * Finished Output is the third row, with the stored choice checked, Automatic when none is
     * stored, and with the sentence about the edits no choice holds back in the words Edit Tracks uses.
     */
    public function testFinishedOutputStandsInSafetyWithTheStoredChoice(): void
    {
        foreach (['' => 'install', 'install' => 'install', 'wait-when-unsure' => 'wait-when-unsure', 'always-wait' => 'always-wait'] as $stored => $checked) {
            $xpath = $this->xpath($this->render($stored === '' ? [] : ['tasks.default_finished_output' => $stored]));
            self::assertSame(1, $this->queryCount($xpath, '//section[@id="safety"]//input[@name="tasks.default_finished_output" and @value="' . $checked . '" and @checked]'), $stored);
            self::assertSame(1, $this->queryCount($xpath, '//div[@data-setting-key="tasks.default_finished_output" and @data-choice="' . $checked . '"]'), $stored);
        }
        $html = $this->render([]);
        self::assertStringContainsString(FinishedOutput::WRITTEN_AT_ONCE, $html);
        $tasks = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('pages/settings/tasks.php', ['values' => [], 'defaults' => SettingsRegistry::definitions(), 'taskDefinitions' => []]);
        self::assertStringNotContainsString('tasks.default_finished_output', $tasks, 'The setting stands on one page.');
    }

    /**
     * Each choice carries the sentence that states its effect, and the row names the checked
     * value so only that sentence shows. The stored value decides the check, and the registry
     * default decides it for an install that has never saved the page. A bool arrives from
     * config.json as "1" or "", and reading it as the raw string would check neither radio.
     */
    public function testEachChoiceStatesItsEffectAndTheRowNamesTheStoredOne(): void
    {
        foreach (['' => '0', '1' => '1'] as $stored => $checked) {
            $xpath = $this->xpath($this->render(['library_read_only' => (string) $stored]));
            self::assertSame(1, $this->queryCount($xpath, '//input[@name="library_read_only" and @value="' . $checked . '" and @checked]'));
            self::assertSame(1, $this->queryCount($xpath, '//div[@data-setting-key="library_read_only" and @data-choice="' . $checked . '"]'));
        }

        $xpath = $this->xpath($this->render([]));
        self::assertSame(1, $this->queryCount($xpath, '//div[@data-setting-key="library_read_only" and @data-choice="1"]'));
        self::assertSame(1, $this->queryCount($xpath, '//div[@data-setting-key="tasks_outside_libraries" and @data-choice="0"]'));
        $effects = [];
        foreach (['library_read_only', 'tasks_outside_libraries'] as $name) {
            $nodes = $xpath->query('//*[@id="' . $name . '-effect"]/span[@data-when]');
            self::assertNotFalse($nodes);
            foreach ($nodes as $node) {
                self::assertInstanceOf(DOMElement::class, $node);
                $effects[$name . ':' . $node->getAttribute('data-when')] = $node->textContent;
            }
        }
        self::assertSame([
            'library_read_only:1' => 'Nothing can change files in your libraries.',
            'library_read_only:0' => 'Tasks and actions can create, change, move, and delete files in your libraries.',
            'tasks_outside_libraries:0' => 'Tasks run only in your libraries and in work folders you already have.',
            'tasks_outside_libraries:1' => 'A task can also run on a folder outside your libraries.',
        ], $effects);
    }

    /**
     * The page holds the element the save replaces out of band, carrying the theme in view.
     *
     * HTMX drops an out-of-band swap whose id the document does not hold, and it says
     * nothing when it does. The save would then answer "Settings saved." while the page
     * stayed on the old theme, which is the failure the script it replaced already had.
     */
    public function testTheThemeTheSaveReplacesIsPublishedOnThePage(): void
    {
        $xpath = $this->xpath($this->render(['general.theme' => 'dark']));

        self::assertSame(1, $this->queryCount(
            $xpath,
            '//section[@id="appearance"]//*[@id="settings-applied-theme" and @data-applied-theme="dark"]',
        ));
    }

    /** An install that has never saved the page publishes the registry default. */
    public function testThePublishedThemeFallsBackToTheRegistryDefault(): void
    {
        $xpath = $this->xpath($this->render([]));

        self::assertSame(1, $this->queryCount($xpath, sprintf(
            '//*[@id="settings-applied-theme" and @data-applied-theme="%s"]',
            SettingsRegistry::definitions()['general.theme']['default'],
        )));
    }

    public function testAutomaticTimezoneRendersAsInfoCalloutUnderTheControl(): void
    {
        $xpath = $this->xpath($this->render(['general.timezone' => SettingsRegistry::AUTO]));

        self::assertSame(1, $this->queryCount(
            $xpath,
            '//*[@data-combo and contains(@data-combo, \'"name":"general.timezone"\') and contains(@data-combo, \'"value":"auto"\')]'
                . '/following-sibling::*[@data-automatic-resolved-for="general.timezone" and not(@hidden)][contains(normalize-space(.), "This server: Europe/Berlin")]',
        ));
    }

    public function testAutomaticTimezoneCalloutIsHiddenWhenAZoneIsPinned(): void
    {
        $xpath = $this->xpath($this->render(['general.timezone' => 'Europe/London']));

        self::assertSame(1, $this->queryCount(
            $xpath,
            '//*[@data-combo and contains(@data-combo, \'"name":"general.timezone"\') and contains(@data-combo, \'"value":"Europe/London"\')]'
                . '/following-sibling::*[@data-automatic-resolved-for="general.timezone" and @hidden]',
        ));
    }

    /** Tag Chips is a two-option combo, and a value no option names shows as Simple. */
    public function testTagChipsOffersSimpleAndColorful(): void
    {
        $html = $this->render(['ui.title_tag_style' => 'colorful']);

        self::assertStringContainsString('<strong>Tag Chips</strong>', $html);
        self::assertStringContainsString('&quot;name&quot;:&quot;ui.title_tag_style&quot;', $html);
        self::assertStringContainsString('&quot;label&quot;:&quot;Simple&quot;', $html);
        self::assertStringContainsString('&quot;label&quot;:&quot;Colorful&quot;', $html);
        self::assertStringContainsString('&quot;value&quot;:&quot;colorful&quot;,&quot;defaultValues&quot;:[&quot;simple&quot;]}', $html);
        self::assertStringContainsString(
            '&quot;value&quot;:&quot;simple&quot;,&quot;defaultValues&quot;:[&quot;simple&quot;]}',
            $this->render(['ui.title_tag_style' => 'loud']),
        );
    }

    /** The app-wide controls immediately follow Theme in General's Appearance section. */
    public function testAppWideAppearanceControlsFollowTheme(): void
    {
        $nodes = $this->xpath($this->render([]))->query('//section[@id="appearance"]//div[@class="settings-row-key"]/strong');
        self::assertNotFalse($nodes);
        $labels = [];
        foreach ($nodes as $node) {
            self::assertInstanceOf(DOMElement::class, $node);
            $labels[] = $node->textContent;
        }
        self::assertSame(['Theme', 'Tag Chips', 'Slim Scrollbars', 'Illustrations'], array_slice($labels, 0, 4));
    }

    /** Both stored scrollbar states remain visible, with the registry default when unset. */
    public function testSlimScrollbarsShowsItsStoredValue(): void
    {
        foreach (['1' => true, '0' => false] as $stored => $checked) {
            $xpath = $this->xpath($this->render(['ui.thin_scrollbars' => (string) $stored]));
            self::assertSame(1, $this->queryCount($xpath, '//section[@id="appearance"]//input[@name="ui.thin_scrollbars" and @value="' . $stored . '"]'));
            self::assertSame($checked ? 1 : 0, $this->queryCount($xpath, '//input[@name="ui.thin_scrollbars"]/following-sibling::input[@type="checkbox" and @checked]'));
        }
        self::assertSame(1, $this->queryCount(
            $this->xpath($this->render([])),
            '//input[@name="ui.thin_scrollbars" and @value="' . SettingsRegistry::defaultFor('ui.thin_scrollbars') . '"]',
        ));
    }

    /** Both stored Illustrations states remain visible, with the registry default when unset. */
    public function testIllustrationsShowsItsStoredValue(): void
    {
        foreach (['1' => true, '0' => false] as $stored => $checked) {
            $xpath = $this->xpath($this->render(['ui.illustrations' => (string) $stored]));
            self::assertSame(1, $this->queryCount($xpath, '//section[@id="appearance"]//input[@name="ui.illustrations" and @value="' . $stored . '"]'));
            self::assertSame($checked ? 1 : 0, $this->queryCount($xpath, '//input[@name="ui.illustrations"]/following-sibling::input[@type="checkbox" and @checked]'));
        }
        self::assertSame('1', SettingsRegistry::defaultFor('ui.illustrations'));
        self::assertSame(1, $this->queryCount(
            $this->xpath($this->render([])),
            '//input[@name="ui.illustrations" and @value="1"]',
        ));
    }

    /** @param array<string, string> $values */
    private function render(array $values): string
    {
        $_SESSION['_csrf_token'] = 'test-token';

        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))
            ->render('pages/settings/general.php', [
                'values'        => $values,
                'defaults'      => SettingsRegistry::definitions(),
                'config'        => null,
                'themes'        => ['dark' => 'Dark', 'light' => 'Light', 'auto' => 'Auto'],
                'csrfToken'     => 'test-token',
                'client_mounts' => [],
                'client_filesystem' => 'native',
                'external_tools' => [],
                'automaticTimezone' => 'Europe/Berlin',
                'updatesConfigured' => true,
                'channelChoices' => [['value' => '', 'label' => 'Automatic'], ['value' => 'stable', 'label' => 'Stable']],
            ]);
    }


    /**
     * Each option's `$field` by its value, of the combobox named `$name`, decoded from its `data-combo`.
     *
     * @return array<string, string>
     */
    private function comboOptions(string $html, string $name, string $field = 'label'): array
    {
        $nodes = $this->xpath($html)->query('//*[@data-combo and contains(@data-combo, \'"name":"' . $name . '"\')]');
        self::assertNotFalse($nodes);
        self::assertCount(1, $nodes, 'exactly one combobox is named ' . $name);
        $mount = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $mount);
        $config = json_decode($mount->getAttribute('data-combo'), true);
        self::assertIsArray($config);

        $options = [];
        foreach ((array) ($config['options'] ?? []) as $option) {
            self::assertIsArray($option);
            $options[Cast::toString($option['value'] ?? '')] = Cast::toString($option[$field] ?? '');
        }

        return $options;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    /**
     * A radio group's choice names, keyed by value, in page order.
     *
     * @return array<string, string>
     */
    private function choiceNames(DOMXPath $xpath, string $name): array
    {
        $names = [];
        $radios = $xpath->query('//section[@id="safety"]//input[@type="radio" and @name="' . $name . '"]');
        self::assertNotFalse($radios);
        foreach ($radios as $radio) {
            self::assertInstanceOf(DOMElement::class, $radio);
            $label = $xpath->query('//label[@for="' . $radio->getAttribute('id') . '"]');
            self::assertNotFalse($label);
            $node = $label->item(0);
            self::assertInstanceOf(DOMElement::class, $node);
            $names[$radio->getAttribute('value')] = trim($node->textContent);
        }

        return $names;
    }

    private function queryCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }
}
