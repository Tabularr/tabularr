<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\MediaTable\Presets\PresetLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every Description field of a preset says what it is for in a placeholder short enough to show
 * whole beside the Name field, which every builder's header shares with it.
 */
final class PresetDescriptionPlaceholderTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../../../src/Web/Views/partials/';

    public function testThePlaceholderIsShortEnoughToShowWhole(): void
    {
        self::assertSame('Shown under the name', PresetLimits::DESCRIPTION_PLACEHOLDER);
    }

    public function testTheColumnFilterAndStyleBuildersSayIt(): void
    {
        foreach (['column', 'filter', 'style'] as $builderKind) {
            ob_start();
            include self::ROOT . 'media-table/builder-description.php';
            $html = (string) ob_get_clean();

            self::assertStringContainsString('placeholder="Shown under the name"', $html, $builderKind);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function otherFields(): iterable
    {
        yield 'the Track Preset Builder' => ['track-preset-builder/builder.php'];
        yield 'Bulk Rename Save As' => ['ctx-dialog-bulk-rename.php'];
    }

    #[DataProvider('otherFields')]
    public function testTheOtherDescriptionFieldsSayIt(string $view): void
    {
        $source = (string) file_get_contents(self::ROOT . $view);

        self::assertStringContainsString('placeholder="<?= PresetLimits::DESCRIPTION_PLACEHOLDER ?>"', $source);
        self::assertStringNotContainsString('Every preset menu shows it', $source);
    }
}
