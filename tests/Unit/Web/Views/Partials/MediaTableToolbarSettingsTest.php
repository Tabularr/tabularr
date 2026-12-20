<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\MediaTable\Presets\PresetSelectionSettings;
use App\MediaTable\Presets\UiPreset;
use DOMDocument;
use DOMElement;
use DOMNodeList;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Settings, Media Table, Toolbar section.
 *
 * Every "Default" row picks from a list, so every one of them must be the same
 * control. Two of them were not: "Default style presets" and "Default Library" ran a
 * bespoke `.style-multiselect-*` dropdown, its own trigger, panel, radio/checkbox
 * items and inline script, which rendered visibly unlike the shared combobox in the
 * rows above and below them.
 *
 * The multi-select semantics are pinned here too. All three shapes of the stored
 * value have to survive the swap: a sentinel ("last_used" / "__all__"), "" for none,
 * and a comma-joined id list.
 */
final class MediaTableToolbarSettingsTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private const array PRESET_ROWS = [
        'ui.default_header_visibility',
        'ui.default_view_mode',
        'ui.default_style_presets',
        'ui.default_column_preset',
        'ui.default_filter_preset',
        'ui.default_library',
    ];

    public function testEveryToolbarChoiceIsTheSharedCombobox(): void
    {
        $xpath = $this->xpath($this->render());

        foreach (self::PRESET_ROWS as $name) {
            // comboConfig() fails the test when the row is not a [data-combo].
            self::assertNotSame([], $this->comboConfig($xpath, $name), $name . ' renders as a combobox');
        }

        self::assertCount(
            0,
            $this->nodes($xpath, '//*[contains(@class, "style-multiselect")]'),
            'the bespoke dropdown is gone, not merely restyled',
        );
    }

    public function testStylePresetsKeepTheirMultiSelectSentinels(): void
    {
        $config = $this->comboConfig($this->xpath($this->render()), 'ui.default_style_presets');

        self::assertTrue($this->flag($config, 'multiSelect'));
        self::assertFalse($this->flag($config, 'closeOnSelect'), 'checking one preset must not shut the list');
        self::assertSame('__none__', $this->text($config, 'clearValue'));
        self::assertSame('__all__', $this->text($config, 'allValue'));
        self::assertEqualsCanonicalizing(
            ['last_used', '__all__', '__none__'],
            $this->strings($config, 'separators'),
            'each sentinel is exclusive: picking one drops the rest',
        );

        $values = $this->optionValues($config);
        self::assertSame(['last_used', '__all__', '__none__'], array_slice($values, 0, 3));
        self::assertContains('4', $values, 'user presets follow the sentinels');
    }

    /** An import's report names each default as its row does. */
    public function testEachDefaultPresetRowIsNamedAsTheImportReportNamesIt(): void
    {
        $xpath = $this->xpath($this->render());
        $labels = array_filter(array_map(PresetSelectionSettings::defaultLabel(...), array_keys(PresetSelectionSettings::translatedKeys())));

        self::assertCount(3, $labels);
        foreach ($labels as $label) {
            self::assertCount(1, $this->nodes($xpath, '//strong[text()="' . $label . '"]'), $label);
        }
    }

    /** A hidden preset can be a default, so each list keeps it, last and under its heading. */
    public function testTheDefaultRowsListHiddenPresetsLastUnderTheirHeading(): void
    {
        $xpath = $this->xpath($this->render());

        foreach (['ui.default_style_presets' => ['4', '5'], 'ui.default_column_preset' => ['1', '11'], 'ui.default_filter_preset' => ['2', '12']] as $name => $ids) {
            $config = $this->comboConfig($xpath, $name);
            self::assertSame($ids, array_slice($this->optionValues($config), -2), $name);
            self::assertIsArray($config['options']);
            $groups = array_column(array_filter($config['options'], is_array(...)), 'group', 'value');
            self::assertSame([$ids[1] => 'Hidden'], $groups, $name);
        }
        $styles = $this->comboConfig($xpath, 'ui.default_style_presets');
        self::assertIsArray($styles['options']);
        self::assertSame([5 => true], array_column(array_filter($styles['options'], is_array(...)), 'outsideAll', 'value'));
    }

    /**
     * "All Libraries" is both the clear sentinel and the everything sentinel, and
     * `allValue` has to say so. Left to the fallback, the first separator that is not
     * the clear value, checking the last library would consolidate to "last_used": a
     * different setting, chosen without the user noticing.
     */
    public function testDefaultLibraryNamesItsAllSentinelExplicitly(): void
    {
        $config = $this->comboConfig($this->xpath($this->render()), 'ui.default_library');

        self::assertTrue($this->flag($config, 'multiSelect'));
        self::assertSame('__all__', $this->text($config, 'clearValue'));
        self::assertSame('__all__', $this->text($config, 'allValue'));
        self::assertSame(['last_used', '__all__'], array_slice($this->optionValues($config), 0, 2));
    }

    /** @return array<string, array{string, string}> */
    public static function multiSelectValueProvider(): array
    {
        return [
            'sentinel'                   => ['last_used', 'last_used'],
            'all'                        => ['__all__', '__all__'],
            'none'                       => ['', ''],
            'id list'                    => ['4,5', '4,5'],
            'legacy __none__ on library' => ['__none__', '__all__'],
        ];
    }

    #[DataProvider('multiSelectValueProvider')]
    public function testStoredValueReachesTheComboboxUnchanged(string $stored, string $expected): void
    {
        $xpath = $this->xpath($this->render([
            'ui.default_style_presets' => $stored,
            'ui.default_library'       => $stored,
        ]));

        // Only the library row rewrites a value, and only the retired __none__ one.
        $style = $stored === '__none__' ? '__none__' : $expected;
        self::assertSame($style, $this->text($this->comboConfig($xpath, 'ui.default_style_presets'), 'value'));
        self::assertSame($expected, $this->text($this->comboConfig($xpath, 'ui.default_library'), 'value'));
    }

    /** A deleted preset's id has no option to show, and turns nothing on. */
    public function testADefaultStylePresetThatIsGoneIsLeftOut(): void
    {
        foreach (['4,9' => '4', '9, 5' => '5', '9' => '__none__'] as $stored => $shown) {
            $config = $this->comboConfig($this->xpath($this->render(['ui.default_style_presets' => (string) $stored])), 'ui.default_style_presets');
            self::assertSame($shown, $this->text($config, 'value'), (string) $stored);
        }
    }

    /**
     * A list that could not be read names nothing as gone, so the row keeps the stored default, and
     * a save of the page, which sends every row, does not write another one over it.
     */
    public function testADefaultStaysAsStoredWhileItsListCannotBeRead(): void
    {
        $stored = ['ui.default_style_presets' => '41,42', 'ui.default_column_preset' => '43', 'ui.default_filter_preset' => '44', 'ui.default_library' => '45,46'];
        $xpath = $this->xpath($this->render($stored, ['style' => false, 'column' => false, 'filter' => false, 'library' => false]));

        foreach ($stored as $name => $value) {
            self::assertSame($value, $this->text($this->comboConfig($xpath, $name), 'value'), $name);
        }
    }

    /**
     * While its list cannot be read, the row says so, and the box names the stored default as the
     * person's own rather than show its ID or nothing at all.
     */
    public function testARowSaysThatItsListCouldNotBeRead(): void
    {
        $stored = ['ui.default_style_presets' => '41', 'ui.default_column_preset' => '43', 'ui.default_filter_preset' => '44', 'ui.default_library' => '45,46'];
        $html = $this->render($stored, ['style' => false, 'column' => false, 'filter' => false, 'library' => false]);
        $xpath = $this->xpath($html);

        $labels = [];
        foreach (array_keys($stored) as $name) {
            $options = $this->comboConfig($xpath, $name)['options'];
            self::assertIsArray($options);
            foreach (array_filter($options, is_array(...)) as $option) {
                $labels[$this->text($option, 'value')] = $this->text($option, 'label');
            }
        }
        self::assertSame(['41' => 'Your Default', '43' => 'Your Default', '44' => 'Your Default', '45' => 'Your Default 1', '46' => 'Your Default 2'], array_intersect_key($labels, array_flip(['41', '43', '44', '45', '46'])));
        foreach (['style presets', 'column presets', 'filter presets', 'libraries'] as $list) {
            self::assertStringContainsString('The ' . $list . ' could not be read. Your default is kept. Reload the page to try again.', $html);
        }
        self::assertStringNotContainsString('could not be read', $this->render($stored));
    }

    /** A default that names no preset, such as Last Used, needs no name of its own. */
    public function testAnUnreadListLeavesTheOtherChoicesAsTheyAre(): void
    {
        $xpath = $this->xpath($this->render(['ui.default_column_preset' => 'last_used', 'ui.default_library' => '__all__'], ['style' => false, 'column' => false, 'filter' => false, 'library' => false]));

        foreach (['ui.default_column_preset', 'ui.default_library'] as $name) {
            $options = $this->comboConfig($xpath, $name)['options'];
            self::assertIsArray($options);
            self::assertNotContains('Your Default', array_column(array_filter($options, is_array(...)), 'label'));
        }
    }

    /**
     * @param array<string, string> $values
     * @param array{style: bool, column: bool, filter: bool, library: bool} $listsRead
     */
    private function render(array $values = [], array $listsRead = ['style' => true, 'column' => true, 'filter' => true, 'library' => true]): string
    {
        $stored = $values + [
            'ui.default_header_visibility' => 'last_used',
            'ui.default_view_mode'         => 'last_used',
            'ui.default_style_presets'     => 'last_used',
            'ui.default_column_preset'     => 'last_used',
            'ui.default_filter_preset'     => 'last_used',
            'ui.default_library'           => 'last_used',
        ];

        $val = static fn(string $key): ?string => $stored[$key] ?? null;
        $def = static fn(string $key): string => '';
        // The parent page builds these beside $val/$def: the number fields read their
        // min/max through $bound, and the section renders its header through $sectionHead.
        $bound = static fn(string $key, string $which, string $absent = ''): string => $absent;
        $sectionHead = static fn(string $id, string $actionsHtml = ''): string => '<header class="settings-section-head"><h2>' . $id . '</h2></header>';
        $esc = static fn(mixed $v): string => htmlspecialchars(is_scalar($v) ? (string) $v : '', ENT_QUOTES, 'UTF-8');
        // The hidden preset of each kind sorts first by name.
        $columnPresets = [$this->preset(11, 'A hidden layout', isHidden: true), $this->preset(1, 'Wide')];
        $filterPresets = [$this->preset(12, 'A hidden filter', isHidden: true), $this->preset(2, 'Recent')];
        $stylePresets = [$this->preset(5, 'A hidden style', isHidden: true), $this->preset(4, 'AAC')];
        $libraries = [['id' => 3, 'name' => 'Movies'], ['id' => 4, 'name' => 'Music'], ['id' => 5, 'name' => 'Concerts'], ['id' => 6, 'name' => 'Shows']];
        $defaults = [];

        ob_start();
        try {
            include __DIR__ . '/../../../../../src/Web/Views/partials/settings/media-table/section-defaults.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    private function preset(int $id, string $name, bool $isHidden = false): UiPreset
    {
        return self::assertSucceeded(UiPreset::fromRow([
            'id'          => $id,
            'type'        => 'style',
            'name'        => $name,
            'is_system'   => 0,
            'is_hidden'   => $isHidden ? 1 : 0,
            'config_json' => '{}',
            'created_at'  => '2024-01-01 00:00:00',
            'updated_at'  => '2024-01-01 00:00:00',
        ]));
    }

    private function xpath(string $html): DOMXPath
    {
        $doc = new DOMDocument();
        $doc->loadHTML('<!DOCTYPE html><html lang="en"><body>' . $html . '</body></html>', LIBXML_NOERROR);

        return new DOMXPath($doc);
    }

    /** @return list<DOMElement> */
    private function nodes(DOMXPath $xpath, string $query): array
    {
        $found = $xpath->query($query);
        self::assertInstanceOf(DOMNodeList::class, $found, 'malformed XPath: ' . $query);

        $elements = [];
        foreach ($found as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /**
     * The `data-combo` payload for the row bound to `$name`, decoded.
     * @return array<string, mixed>
     */
    private function comboConfig(DOMXPath $xpath, string $name): array
    {
        foreach ($this->nodes($xpath, '//*[@data-combo]') as $node) {
            $decoded = json_decode($node->getAttribute('data-combo'), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || ($decoded['name'] ?? null) !== $name) {
                continue;
            }

            $config = [];
            foreach ($decoded as $key => $value) {
                self::assertIsString($key, 'a combobox config is a string-keyed map');
                $config[$key] = $value;
            }

            return $config;
        }

        self::fail($name . ' is not rendered as a [data-combo] control');
    }

    /** @param array<string, mixed> $config */
    private function text(array $config, string $key): string
    {
        self::assertArrayHasKey($key, $config);
        $value = $config[$key];
        self::assertIsString($value, $key . ' must be a string');

        return $value;
    }

    /** @param array<string, mixed> $config */
    private function flag(array $config, string $key): bool
    {
        self::assertArrayHasKey($key, $config);
        $value = $config[$key];
        self::assertIsBool($value, $key . ' must be a boolean');

        return $value;
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private function strings(array $config, string $key): array
    {
        self::assertArrayHasKey($key, $config);
        $value = $config[$key];
        self::assertIsArray($value);

        $out = [];
        foreach ($value as $entry) {
            self::assertIsString($entry);
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private function optionValues(array $config): array
    {
        self::assertArrayHasKey('options', $config);
        $options = $config['options'];
        self::assertIsArray($options);

        $values = [];
        foreach ($options as $option) {
            self::assertIsArray($option);
            self::assertArrayHasKey('value', $option);
            self::assertIsString($option['value']);
            $values[] = $option['value'];
        }

        return $values;
    }
}
