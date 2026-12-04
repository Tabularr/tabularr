<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PresetBrowser;

use App\Core\Utils\Cast;
use App\Web\PresetBrowser\StyleMatchRules;
use PHPUnit\Framework\TestCase;

/**
 * Holds the filter that finds the files a style preset marks, which Your Library counts.
 */
final class StyleMatchRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function rule(string $field, string $connector = 'and'): array
    {
        return ['source' => 'title', 'field' => $field, 'operator' => 'eq', 'values' => ['x'], 'connector' => $connector, 'enabled' => true];
    }

    public function testEachColumnOfEachStyleIsAGroupOfItsOwn(): void
    {
        $rules = StyleMatchRules::of(['styles' => [
            ['columns' => [['source' => 'video', 'field' => 'format'], ['source' => 'audio', 'field' => 'format']], 'operator' => 'eq', 'values' => ['HEVC'], 'track' => '1', 'when' => []],
            ['columns' => [['source' => 'file', 'field' => 'file_size']], 'operator' => 'is_not_null', 'values' => [], 'when' => [self::rule('kind')], 'enabled' => true],
            ['columns' => [['source' => 'file', 'field' => 'file_size']], 'operator' => 'gt', 'values' => ['1'], 'when' => [], 'enabled' => false],
        ]]);

        self::assertSame(
            [['video.format', 'or'], ['audio.format', 'or'], ['file.file_size', 'and'], ['title.kind', 'and']],
            array_map(static fn(array $rule): array => [Cast::toString($rule['source']) . '.' . Cast::toString($rule['field']), $rule['connector']], $rules),
        );
        self::assertSame('1', $rules[0]['track'], 'A style\'s track is its column\'s.');
    }

    public function testAnOnlyWhenWithOrBecomesAGroupForEachOfItsParts(): void
    {
        $rules = StyleMatchRules::of(['styles' => [
            ['columns' => [['source' => 'audio', 'field' => 'language']], 'operator' => 'is_not_null', 'values' => [], 'when' => [self::rule('a'), self::rule('b', 'or'), self::rule('c')]],
        ]]);

        self::assertSame(
            [['audio.language', 'and'], ['title.a', 'and'], ['title.b', 'or'], ['audio.language', 'and'], ['title.c', 'and']],
            array_map(static fn(array $rule): array => [Cast::toString($rule['source']) . '.' . Cast::toString($rule['field']), $rule['connector']], $rules),
        );
    }

    public function testAPresetThatMarksNothingFindsNothing(): void
    {
        self::assertSame([], StyleMatchRules::of(['styles' => []]));
    }
}
