<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\Kind;
use PresetSite\View\PresetView;

/**
 * Holds How to use it on a preset's page to the app's own controls, so a renamed button fails here
 * until the page names the new one.
 */
final class PresetGuideTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../src/Web/Views/partials';

    public function testTheListAboveTheTableAndItsEntryAreTheApps(): void
    {
        foreach (array_filter(Kind::cases(), static fn(Kind $kind): bool => $kind->isTablePreset()) as $kind) {
            $view = (string) file_get_contents(self::VIEWS . "/{$kind->value}-preset-select.php");

            self::assertMatchesRegularExpression("~'title'\s*=>\s*'" . $kind->plural() . "'~", $view, "The {$kind->value} list is not named {$kind->plural()}.");
            self::assertMatchesRegularExpression("~'label'\s*=>\s*'Edit " . ucfirst($kind->value) . " Presets…'~u", $view);
        }
    }

    public function testATagSetsStepsNameTheTitleTagsPagesOwnControls(): void
    {
        $tags = self::VIEWS . '/settings/tags';
        $where = [
            PresetView::TAG_SETS_VIEW         => __DIR__ . '/../../../src/Web/Config/TitleTagViews.php',
            // The Tag Sets view is the preset browser, whose page foot holds Import….
            PresetView::TAG_SET_IMPORT        => self::VIEWS . '/media-table/builder-preset-browser-page.php',
            PresetView::TAG_SET_FROM_FILE     => $tags . '/pane.php',
            PresetView::TAG_SET_REVIEW        => $tags . '/modals.php',
            PresetView::LOAD_BUTTON           => $tags . '/modals.php',
            PresetView::TAG_SET_ADD           => $tags . '/modals.php',
            PresetView::TAG_SET_USE_YOURS     => __DIR__ . '/../../../web/assets/js/app/settings-title-tags-sets.js',
            PresetView::TAG_SET_RENAME        => __DIR__ . '/../../../web/assets/js/app/settings-title-tags-sets.js',
        ];

        foreach ($where as $name => $file) {
            self::assertMatchesRegularExpression('~(?:>|\'|<b>)\s*' . preg_quote($name, '~') . '\s*(?:<|\')~u', (string) file_get_contents($file), "The Title Tags page has no {$name} in " . basename($file) . '.');
        }
    }

    public function testTheBuildersMenuAndButtonsAreTheApps(): void
    {
        foreach (array_filter(Kind::cases(), static fn(Kind $kind): bool => $kind->isTablePreset()) as $kind) {
            // The modal and the partials every builder includes, such as Import's footer.
            $view = (string) file_get_contents(self::VIEWS . "/media-table/{$kind->value}-builder-modal.php")
                . implode('', array_map(static fn(string $file): string => (string) file_get_contents($file), glob(self::VIEWS . '/media-table/builder-*.php') ?: []));
            $texts = array_map(
                static fn(string $text): string => trim((string) preg_replace('~\s+~', ' ', html_entity_decode($text))),
                preg_split('~<[^>]+>~', (string) preg_replace('~<\?.*?\?>~s', '', $view)) ?: [],
            );

            self::assertStringContainsString('aria-label="Preset menu"', $view, 'The menu stands beside Preset.');
            foreach ([PresetView::PRESET_LABEL, PresetView::IMPORT_ITEM, PresetView::IMPORT_BUTTON, PresetView::SAVE_BUTTON, PresetView::TEMPLATES_ITEM, PresetView::TEMPLATE_BUTTON, PresetView::LOAD_BUTTON] as $name) {
                self::assertContains($name, $texts, "The {$kind->value} builder has no {$name}.");
            }
            self::assertStringContainsString('data-action="builder.import-preset"', $view);
            self::assertStringContainsString('data-action="builder.save-close"', $view);
            self::assertStringContainsString('data-action="builder.choose-import-file"', $view);
        }
    }
}
