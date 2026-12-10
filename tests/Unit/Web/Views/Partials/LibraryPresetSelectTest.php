<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use PHPUnit\Framework\TestCase;

/**
 * The library menu renders the configured selection mode.
 */
final class LibraryPresetSelectTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../../src/Web/Views/partials/library-preset-select.php';

    /**
     * @param list<string> $activeLibraryIds
     * @param array<mixed> $libraries
     * @return array{config: array{options: list<array{value: string, label: string, optClass: string}>, value: list<string>|string, multiSelect: bool, checkmark: bool, closeOnSelect: bool, clearValue: string, neutralValue: string, separators: list<string>, footerButton: array{label: string, icon: string, href: string}}, html: string}
     */
    private function renderPartial(array $activeLibraryIds = [], array $libraries = [], ?bool $multipleLibrarySelection = null): array
    {
        $render = static function (array $activeLibraryIds, array $libraries, ?bool $multipleLibrarySelection): string {
            ob_start();
            include self::PARTIAL;
            return ob_get_clean() ?: '';
        };

        $html = $render($activeLibraryIds, $libraries, $multipleLibrarySelection);

        $config = [];
        if (preg_match('/data-combo="([^"]*)"/', $html, $m)) {
            /** @var array<string, mixed>|null $decoded */
            $decoded = json_decode(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), true);
            if (is_array($decoded)) {
                /** @var array{options: list<array{value: string, label: string, optClass: string}>, value: list<string>|string, multiSelect: bool, checkmark: bool, closeOnSelect: bool, clearValue: string, neutralValue: string, separators: list<string>, footerButton: array{label: string, icon: string, href: string}} $config */
                $config = $decoded;
            }
        }

        // @phpstan-ignore-next-line (regex always matches in tests; empty fallback never reached)
        return ['config' => $config, 'html' => $html];
    }

    public function testRendersWithAllLibrariesAsDefault(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('__all__', $result['config']['value'], 'Multiple Library Selection is off by default, so the value is one choice.');
        $this->assertCount(1, $result['config']['options'], 'Only All Libraries sentinel when no libraries');
        $this->assertSame('__all__', $result['config']['options'][0]['value']);
        $this->assertSame('All Libraries', $result['config']['options'][0]['label']);
        $this->assertSame('combobox-option--system', $result['config']['options'][0]['optClass']);
    }

    /** All Libraries leaves the list whole, so any library marks the field as narrowing it. */
    public function testAllLibrariesIsTheNeutralValue(): void
    {
        $this->assertSame('__all__', $this->renderPartial()['config']['neutralValue']);
    }

    public function testMultipleSelectionTurnsOnMultiSelectAndCheckmarks(): void
    {
        $result = $this->renderPartial([], [], true);

        $this->assertTrue($result['config']['multiSelect']);
        $this->assertTrue($result['config']['checkmark']);
        $this->assertFalse($result['config']['closeOnSelect']);
    }

    public function testSingleSelectionUsesOneLibraryAndClosesTheMenu(): void
    {
        $result = $this->renderPartial(['3', '1'], [], false);

        self::assertSame('3', $result['config']['value']);
        self::assertFalse($result['config']['multiSelect']);
        self::assertTrue($result['config']['closeOnSelect']);
    }

    public function testSingleSelectionKeepsTheAllLibrariesOption(): void
    {
        $result = $this->renderPartial([], [], false);

        self::assertSame('__all__', $result['config']['value']);
    }

    public function testClearValueIsAllSentinel(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('__all__', $result['config']['clearValue']);
    }

    public function testActiveIdsArePassedAsValue(): void
    {
        $libraries = [
            ['id' => 1, 'name' => 'Movies'],
            ['id' => 2, 'name' => 'TV Shows'],
            ['id' => 3, 'name' => 'Music'],
        ];

        $result = $this->renderPartial(['1', '3'], $libraries, true);

        $this->assertSame(['1', '3'], $result['config']['value']);
    }

    public function testOptionsSortedAlphabetically(): void
    {
        $libraries = [
            ['id' => 3, 'name' => 'Zebra'],
            ['id' => 1, 'name' => 'Alpha'],
            ['id' => 2, 'name' => 'Beta'],
        ];

        $result = $this->renderPartial(['1'], $libraries);

        $labels = array_column($result['config']['options'], 'label');
        $this->assertSame('All Libraries', $labels[0]);
        $this->assertSame('Alpha', $labels[1]);
        $this->assertSame('Beta', $labels[2]);
        $this->assertSame('Zebra', $labels[3]);
        $this->assertCount(4, $result['config']['options']);
    }

    public function testNoNativeSelectRendered(): void
    {
        $result = $this->renderPartial();

        $this->assertStringNotContainsString('<select', $result['html']);
    }

    public function testSeparatorsIncludeAllValue(): void
    {
        $result = $this->renderPartial();

        $this->assertSame(['__all__'], $result['config']['separators']);
    }

    public function testFooterLinksToLibrarySettings(): void
    {
        $result = $this->renderPartial();

        $this->assertSame('Edit Libraries…', $result['config']['footerButton']['label']);
        $this->assertSame('fa-solid fa-sliders', $result['config']['footerButton']['icon']);
        $this->assertSame('/settings/libraries', $result['config']['footerButton']['href']);
    }

    /**
     * The box's text field is named Libraries, as the Filters box is named Filters, because the field
     * shows only the chosen preset's name and no label points at it, so a screen reader would read
     * the name alone.
     */
    public function testTheBoxIsNamedForWhatItChooses(): void
    {
        $this->assertSame('Libraries', $this->renderPartial()['config']['ariaLabel'] ?? null);
    }
}
