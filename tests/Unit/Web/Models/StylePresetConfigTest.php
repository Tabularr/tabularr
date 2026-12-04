<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Web\Models\StylePresetConfig;
use App\Web\Models\StyleRule;
use PHPUnit\Framework\TestCase;

final class StylePresetConfigTest extends TestCase
{
    public function testMissingVersionDefaultsToTheCurrentOneAndScalarStylesAreSkipped(): void
    {
        $config = StylePresetConfig::fromArray(['styles' => 'not a rule']);

        self::assertSame(2, $config->version);
        self::assertSame([], $config->styles);
    }

    public function testExportReindexesSparseRulesForAJsonList(): void
    {
        $first = StyleRule::fromArray(['id' => 'first']);
        $second = StyleRule::fromArray(['id' => 'second']);
        $config = new StylePresetConfig(1, [7 => $first, 19 => $second]);

        self::assertSame(['version' => 1, 'styles' => [$first->toArray(), $second->toArray()]], $config->toArray());
    }

    public function testFromArrayWithStyles(): void
    {
        $data = [
            'version' => 1,
            'styles'  => [
                [
                    'id'         => 'style_01',
                    'enabled'    => true,
                    'columns'    => [['source' => 'video', 'field' => 'format']],
                    'operator'   => 'eq',
                    'values'     => ['HEVC'],
                    'decoration' => ['icon' => 'fa-clapperboard', 'iconColor' => 'style-red', 'borderColor' => '', 'textColor' => ''],
                ],
                [
                    'id'         => 'style_02',
                    'enabled'    => false,
                    'columns'    => [['source' => 'audio', 'field' => 'language']],
                    'operator'   => 'eq',
                    'values'     => ['eng'],
                    'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => 'style-blue', 'textColor' => ''],
                ],
            ],
        ];

        $config = StylePresetConfig::fromArray($data);

        $this->assertSame(1, $config->version);
        $this->assertCount(2, $config->styles);
        $this->assertInstanceOf(StyleRule::class, $config->styles[0]);
        $this->assertInstanceOf(StyleRule::class, $config->styles[1]);
        $this->assertSame('style_01', $config->styles[0]->id);
        $this->assertTrue($config->styles[0]->enabled);
        $this->assertSame('style_02', $config->styles[1]->id);
        $this->assertFalse($config->styles[1]->enabled);
    }

    public function testFromArrayWithEmptyStyles(): void
    {
        $data = [
            'version' => 1,
            'styles'  => [],
        ];

        $config = StylePresetConfig::fromArray($data);

        $this->assertSame(1, $config->version);
        $this->assertCount(0, $config->styles);
    }

    public function testFromArraySkipsNonArrayStyles(): void
    {
        $data = [
            'version' => 2,
            'styles'  => [
                'not-an-array',
                [
                    'id'         => 'style_valid',
                    'columns'    => [['source' => 'general', 'field' => 'duration']],
                    'operator'   => 'gt',
                    'values'     => ['60'],
                    'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => '', 'textColor' => ''],
                ],
                null,
            ],
        ];

        $config = StylePresetConfig::fromArray($data);

        $this->assertSame(2, $config->version);
        $this->assertCount(1, $config->styles);
        $this->assertSame('style_valid', $config->styles[0]->id);
    }

    public function testToArrayRoundTrip(): void
    {
        $data = [
            'version' => 1,
            'styles'  => [
                [
                    'id'         => 'style_01',
                    'enabled'    => true,
                    'columns'    => [['source' => 'video', 'field' => 'format']],
                    'operator'   => 'eq',
                    'values'     => ['HEVC'],
                    'decoration' => ['icon' => 'fa-clapperboard', 'iconColor' => 'style-red', 'borderColor' => 'style-blue', 'textColor' => ''],
                ],
            ],
        ];

        $config = StylePresetConfig::fromArray($data);
        $exported = $config->toArray();

        $this->assertSame(1, $exported['version']);
        $this->assertCount(1, $exported['styles']);
        $this->assertSame('style_01', $exported['styles'][0]['id']);
        $this->assertSame([['source' => 'video', 'field' => 'format']], $exported['styles'][0]['columns']);
    }
}
