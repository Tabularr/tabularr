<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use App\Core\Utils\Cast;
use App\Web\PresetPreview\PresetPreviewFactory;
use App\Web\PresetPreview\StyleSampler;
use PHPUnit\Framework\TestCase;

/**
 * Holds the sample a style draws on a made-up value, which a card of the preset browser shows.
 */
final class StyleSamplerTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../../web/assets/templates/style/';

    public function testEveryShippedStyleDrawsASample(): void
    {
        $sampler = new StyleSampler(new PresetPreviewFactory());
        $blank = [];
        foreach (glob(self::TEMPLATES . '*.json') ?: [] as $file) {
            $template = Cast::toStringKeyedArray(json_decode((string) file_get_contents($file), true));
            foreach (Cast::toList(Cast::toStringKeyedArray($template['config'] ?? null)['styles'] ?? null) as $style) {
                $style = Cast::toStringKeyedArray($style);
                $column = Cast::toStringKeyedArray(Cast::toList($style['columns'] ?? null)[0] ?? null);
                $key = Cast::toString($column['source'] ?? '') . '.' . Cast::toString($column['field'] ?? '');
                if ($sampler->sample($style, $key) === null) {
                    $blank[] = basename($file) . ' ' . $key . ' ' . Cast::toString($style['operator'] ?? '');
                }
            }
        }

        self::assertSame([], $blank, 'A shipped style draws nothing on its card.');
    }

    public function testABarIsDrawnPartWayAlongItsScale(): void
    {
        $sample = (new StyleSampler(new PresetPreviewFactory()))->sample([
            'columns' => [['source' => 'file', 'field' => 'file_size']], 'operator' => 'is_not_null', 'values' => [],
            'decoration' => ['display' => ['as' => 'bar', 'form' => 'behind', 'number' => true, 'from' => '0', 'to' => '20GB', 'color' => 'style-teal']],
        ], 'file.file_size');

        self::assertNotNull($sample);
        self::assertStringContainsString('--style-shape-level:66%', $sample);
        self::assertStringContainsString('GB', $sample, 'The bar holds a size in its own units.');
    }

    public function testADateNewerThanADayAgoIsDrawnAsOneThatIs(): void
    {
        $sample = (new StyleSampler(new PresetPreviewFactory()))->sample([
            'columns' => [['source' => 'file', 'field' => 'created_at']], 'operator' => 'gte', 'values' => ['1 day ago'],
            'decoration' => ['fillColor' => 'style-green', 'fillSoft' => true],
        ], 'file.created_at');

        self::assertNotNull($sample);
    }

    public function testAStyleOnAnotherColumnDrawsNothing(): void
    {
        $sample = (new StyleSampler(new PresetPreviewFactory()))->sample([
            'columns' => [['source' => 'video', 'field' => 'format']], 'operator' => 'eq', 'values' => ['HEVC'], 'decoration' => ['textColor' => 'style-red'],
        ], 'audio.format');

        self::assertNull($sample);
    }

    public function testAnOnlyWhenRuleIsTakenAsMet(): void
    {
        $sample = (new StyleSampler(new PresetPreviewFactory()))->sample([
            'columns' => [['source' => 'video', 'field' => 'format']], 'operator' => 'eq', 'values' => ['HEVC'], 'decoration' => ['textColor' => 'style-red'],
            'when' => [['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie'], 'connector' => 'and', 'enabled' => true]],
        ], 'video.format');

        self::assertNotNull($sample);
        self::assertStringContainsString('HEVC', $sample);
    }

    /** NFO Status Pills says what each of its colors means, so every color it fills is named. */
    public function testNfoStatusPillsNamesEveryColorItFills(): void
    {
        $template = json_decode((string) file_get_contents(self::TEMPLATES . 'nfo-status-pills.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        $description = Cast::toString($template['description'] ?? '');
        $styles = Cast::toList(Cast::toStringKeyedArray($template['config'] ?? [])['styles'] ?? []);
        self::assertNotSame([], $styles);
        foreach ($styles as $style) {
            $fill = Cast::toString(Cast::toStringKeyedArray(Cast::toStringKeyedArray($style)['decoration'] ?? [])['fillColor'] ?? '');
            self::assertStringContainsString(substr($fill, strlen('style-')) . ' when', $description, $fill . ' is not named');
        }
    }
}
