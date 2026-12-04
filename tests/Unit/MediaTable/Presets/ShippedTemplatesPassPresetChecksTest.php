<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\MediaTable\Presets\ColumnPresetCheck;
use App\MediaTable\Presets\FilterRuleCheck;
use App\MediaTable\Presets\ImportedPresetCheck;
use App\MediaTable\Presets\StylePresetCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Every shipped template saves and imports whole, so no limit or check is below what the app ships. */
final class ShippedTemplatesPassPresetChecksTest extends TestCase
{
    use AssertsResults;

    /** @return array<string, array{string}> */
    public static function types(): array
    {
        return ['column' => ['column'], 'filter' => ['filter'], 'style' => ['style']];
    }

    #[DataProvider('types')]
    public function testEveryTemplatePasses(string $type): void
    {
        $files = glob(dirname(__DIR__, 4) . '/web/assets/templates/' . $type . '/*.json');
        self::assertIsArray($files);
        self::assertGreaterThan(20, count($files));
        foreach ($files as $file) {
            $template = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($template);
            $config = $template['config'] ?? null;
            $name = $template['name'] ?? null;
            self::assertIsArray($config);
            self::assertIsString($name);

            $imported = self::assertSucceeded(ImportedPresetCheck::check($type, $name, $config));
            self::assertSame([$name, []], [$imported['name'], $imported['notes']], $file);
            if ($type === 'column') {
                self::assertNull(ColumnPresetCheck::tooLarge($config), $file);
                self::assertCount(count($config), $imported['config'], $file);
            } elseif ($type === 'filter') {
                $rules = $config['rules'] ?? null;
                self::assertIsArray($rules);
                self::assertCount(count($rules), self::assertSucceeded(FilterRuleCheck::filter($rules)), $file);
            } else {
                $styles = $config['styles'] ?? null;
                self::assertIsArray($styles);
                self::assertCount(count($styles), self::assertSucceeded(StylePresetCheck::forSave($config))['styles'], $file);
            }
        }
    }
}
