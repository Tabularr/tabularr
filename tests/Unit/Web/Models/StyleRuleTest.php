<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Models;

use App\Web\Models\StyleRule;
use PHPUnit\Framework\TestCase;

final class StyleRuleTest extends TestCase
{
    public function testDecorationFieldsTrimAndValuesBecomeAContiguousStringList(): void
    {
        $rule = StyleRule::fromArray([
            'values' => [7 => 42, 11 => true, 19 => null, 20 => 'HEVC'],
            'decoration' => [
                'icon' => '  fa-film  ',
                'iconColor' => '  navy  ',
                'borderColor' => '  style-red  ',
                'textColor' => '  #123456  ',
                'fillColor' => '  #abcdef  ',
                'fillSoft' => 1,
            ],
        ]);

        self::assertSame(['42', '1', '', 'HEVC'], $rule->values);
        self::assertSame('fa-film', $rule->decorationIcon);
        self::assertSame('navy', $rule->decorationIconColor);
        self::assertSame('style-red', $rule->decorationBorderColor);
        self::assertSame('#123456', $rule->decorationTextColor);
        self::assertSame('#abcdef', $rule->decorationFillColor);
        self::assertFalse($rule->decorationIconOnly);
        self::assertFalse($rule->decorationFillSoft);
        self::assertFalse((new StyleRule('', true, [], '', [], '', '', '', ''))->decorationFillSoft);
        self::assertFalse((new StyleRule('', true, [], '', [], '', '', '', ''))->decorationIconOnly);
    }

    public function testFromArrayWithFullData(): void
    {
        $data = [
            'id'         => 'style_abc1',
            'enabled'    => true,
            'columns'    => [['source' => 'video', 'field' => 'format']],
            'operator'   => 'eq',
            'values'     => ['HEVC', 'AVC'],
            'decoration' => [
                'icon'        => 'fa-clapperboard',
                'iconColor'   => 'style-red',
                'borderColor' => 'style-blue',
                'fillColor'   => 'style-amber',
                'fillSoft'    => true,
                'textColor'   => 'style-green',
                'iconOnly'    => true,
            ],
        ];

        $rule = StyleRule::fromArray($data);

        $this->assertSame('style_abc1', $rule->id);
        $this->assertTrue($rule->enabled);
        $this->assertSame([['source' => 'video', 'field' => 'format']], $rule->columns);
        $this->assertSame([], $rule->when);
        $this->assertSame('eq', $rule->operator);
        $this->assertSame(['HEVC', 'AVC'], $rule->values);
        $this->assertSame('fa-clapperboard', $rule->decorationIcon);
        $this->assertSame('style-red', $rule->decorationIconColor);
        $this->assertSame('style-blue', $rule->decorationBorderColor);
        $this->assertSame('style-amber', $rule->decorationFillColor);
        $this->assertTrue($rule->decorationFillSoft);
        $this->assertSame('style-green', $rule->decorationTextColor);
        $this->assertTrue($rule->decorationIconOnly);
    }

    public function testFromArrayWithDefaults(): void
    {
        $data = [
            'columns'  => [['source' => 'general', 'field' => 'duration']],
            'operator' => 'gt',
        ];

        $rule = StyleRule::fromArray($data);

        $this->assertSame('', $rule->id);
        $this->assertTrue($rule->enabled);
        $this->assertSame([], $rule->values);
        $this->assertSame('', $rule->decorationIcon);
        $this->assertSame('', $rule->decorationIconColor);
        $this->assertSame('', $rule->decorationBorderColor);
        $this->assertSame('', $rule->decorationFillColor);
        $this->assertSame('', $rule->decorationTextColor);
        $this->assertFalse($rule->decorationIconOnly);
    }

    /** A saved pill with no shade, or a shade with no fill, is not Soft. */
    public function testSoftNeedsAFill(): void
    {
        foreach ([['fillColor' => 'style-red'], ['fillSoft' => true], ['fillColor' => ' ', 'fillSoft' => true]] as $decoration) {
            $rule = StyleRule::fromArray(['decoration' => $decoration]);

            self::assertFalse($rule->decorationFillSoft);
        }
    }

    public function testFromArrayWithDisabledRule(): void
    {
        $data = [
            'id'         => 'style_xyz',
            'enabled'    => false,
            'columns'    => [['source' => 'audio', 'field' => 'language']],
            'operator'   => 'eq',
            'values'     => ['eng'],
            'decoration' => [
                'icon'        => '',
                'iconColor'   => '',
                'borderColor' => '',
                'textColor'   => '',
                'iconOnly'    => true,
            ],
        ];

        $rule = StyleRule::fromArray($data);

        $this->assertFalse($rule->enabled);
        $this->assertSame('', $rule->decorationIconColor);
        $this->assertSame('', $rule->decorationBorderColor);
        $this->assertFalse($rule->decorationIconOnly);
    }

    public function testAColumnWithoutASourceOrAFieldIsLeftOutAndOnlyWhenRulesAreKept(): void
    {
        $when = ['source' => 'audio', 'field' => 'default', 'operator' => 'eq', 'values' => ['1'], 'track' => 'same'];
        $rule = StyleRule::fromArray([
            'columns' => ['audio', ['source' => 'audio'], ['field' => 'language'], ['source' => 'audio', 'field' => 'language'], ['source' => 'text', 'field' => 'language']],
            'operator' => 'is_not_null',
            'when' => ['not a rule', $when],
        ]);

        $this->assertSame([['source' => 'audio', 'field' => 'language'], ['source' => 'text', 'field' => 'language']], $rule->columns);
        $this->assertSame([$when], $rule->when);
        $this->assertSame([], StyleRule::fromArray(['columns' => 'audio.language', 'when' => 'x'])->columns);
    }

    public function testToArrayRoundTrip(): void
    {
        $data = [
            'id'         => 'style_test',
            'enabled'    => true,
            'columns'    => [['source' => 'file', 'field' => 'file_extension']],
            'operator'   => 'eq',
            'values'     => ['mkv'],
            'decoration' => [
                'icon'        => 'fa-film',
                'iconColor'   => '#ff0000',
                'borderColor' => 'style-blue',
                'fillColor'   => '#123456',
                'fillSoft'    => true,
                'textColor'   => '',
                'iconOnly'    => true,
            ],
        ];

        $rule = StyleRule::fromArray($data);
        $exported = $rule->toArray();

        $this->assertSame('style_test', $exported['id']);
        $this->assertTrue($exported['enabled']);
        $this->assertSame([['source' => 'file', 'field' => 'file_extension']], $exported['columns']);
        $this->assertSame([], $exported['when']);
        $this->assertSame('eq', $exported['operator']);
        $this->assertSame(['mkv'], $exported['values']);
        $this->assertIsArray($exported['decoration']);
        $this->assertSame('fa-film', $exported['decoration']['icon']);
        $this->assertSame('#ff0000', $exported['decoration']['iconColor']);
        $this->assertSame('style-blue', $exported['decoration']['borderColor']);
        $this->assertSame('#123456', $exported['decoration']['fillColor']);
        $this->assertTrue($exported['decoration']['fillSoft']);
        $this->assertSame('', $exported['decoration']['textColor']);
        $this->assertTrue($exported['decoration']['iconOnly']);
    }

    public function testATrackPositionSurvivesTheRoundTripOnATrackSourceOnly(): void
    {
        $rule = StyleRule::fromArray(['columns' => [['source' => 'audio', 'field' => 'language']], 'track' => '2']);
        self::assertSame(2, $rule->track);
        self::assertSame(2, $rule->toArray()['track']);

        $anyTrack = StyleRule::fromArray(['columns' => [['source' => 'audio', 'field' => 'language']]]);
        self::assertNull($anyTrack->track);
        self::assertArrayNotHasKey('track', $anyTrack->toArray());

        self::assertNull(StyleRule::fromArray(['columns' => [['source' => 'file', 'field' => 'filename']], 'track' => 2])->track);
    }
}
