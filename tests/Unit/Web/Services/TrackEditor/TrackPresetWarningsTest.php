<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Web\Services\TrackEditor\TrackPresetFormMapper;
use App\Web\Services\TrackEditor\TrackPresetWarnings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The builder warns about settings that take away what a later run or a player reads. */
final class TrackPresetWarningsTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, array<string, int>}> the recipe and how many warnings each place has */
    public static function recipes(): iterable
    {
        yield 'nothing set' => [[], []];
        yield 'names take a signs title' => [['text' => ['names' => ['mode' => 'language_name']]], ['text-names' => 1]];
        yield 'names clear it' => [['text' => ['names' => ['mode' => 'clear']]], ['text-names' => 1]];
        yield 'the flag takes its place' => [['text' => ['names' => ['mode' => 'clear'], 'forced' => ['mode' => 'from_title']]], []];
        yield 'an exception keeps the word' => [['text' => ['names' => ['mode' => 'template', 'template' => 'Dialogue', 'exceptions' => [['role' => 'forced', 'template' => 'Signs & Songs']]]]], []];
        yield 'an exception that loses it' => [['text' => ['names' => ['mode' => 'template', 'template' => 'Signs', 'exceptions' => [['role' => 'forced', 'template' => 'Extra']]]]], ['text-names' => 1]];
        yield 'an exception of another role' => [['text' => ['names' => ['mode' => 'template', 'template' => 'Dialogue', 'exceptions' => [['role' => 'commentary', 'template' => 'Signs']]]]], ['text-names' => 1]];
        yield 'the title itself' => [['text' => ['names' => ['mode' => 'template', 'template' => '{source_title}']]], []];
        yield 'no subtitle is left to lose it' => [['text' => ['names' => ['mode' => 'clear'], 'keep' => ['mode' => 'none']]], []];
        yield 'audio names take no forced title' => [['audio' => ['names' => ['mode' => 'clear']]], []];
        yield 'a title that grows' => [['audio' => ['names' => ['mode' => 'template', 'template' => '{source_title} {codec}']]], ['audio-names' => 1]];
        yield 'a choice that grows' => [['video' => ['names' => ['mode' => 'template', 'template' => '{hdr|source_title} x']]], ['video-names' => 1]];
        yield 'an exception that grows' => [['audio' => ['names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => [['role' => 'commentary', 'template' => 'Commentary {source_title}']]]]], ['audio-names' => 1]];
        yield 'a template of a mode not chosen' => [['audio' => ['names' => ['mode' => 'clear', 'template' => '{source_title} {codec}']]], []];
        yield 'clear beside keep forced' => [['text' => ['forced' => ['mode' => 'clear'], 'keep' => ['mode' => 'only', 'languages' => ['en'], 'keep_forced' => true]]], ['text-forced' => 1]];
        yield 'clear beside both' => [['text' => [
            'forced' => ['mode' => 'clear'],
            'keep' => ['mode' => 'except', 'languages' => ['en'], 'keep_forced' => true],
            'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en']], ['by' => 'forced', 'direction' => 'first']]],
        ]], ['text-forced' => 2]];
        yield 'clear beside an order of languages' => [['text' => ['forced' => ['mode' => 'clear'], 'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en']]]]]], []];
        yield 'clear beside keep forced of a mode not chosen' => [['text' => ['forced' => ['mode' => 'clear'], 'keep' => ['mode' => 'none', 'keep_forced' => true]]], []];
        foreach ([true, false] as $enabled) {
            yield 'a rule that grows, ' . ($enabled ? 'on' : 'off') => [['custom_rules' => [[
                'id' => '11111111-1111-4111-8111-111111111111', 'enabled' => $enabled, 'timing' => 'before',
                'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                    ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                        ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                        ['kind' => 'condition', 'field' => 'title', 'operator' => 'contains', 'value' => 'x'],
                    ]],
                ]],
                'edits' => ['disposition' => 'leave', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'template', 'value' => '{source_title} {codec}'], 'title_transforms' => [], 'flags' => []],
            ]]], $enabled ? ['custom' => 1] : []];
        }
    }

    /**
     * @param array<string, mixed> $recipe
     * @param array<string, int> $expected
     */
    #[DataProvider('recipes')]
    public function testEachPlaceWarnsAboutItsOwnSettings(array $recipe, array $expected): void
    {
        $warnings = TrackPresetWarnings::of(TrackPresetFormMapper::state($recipe));

        self::assertSame(['audio-names', 'text-names', 'video-names', 'text-forced', 'custom'], array_keys($warnings));
        self::assertEquals($expected, array_filter(array_map(count(...), $warnings)));
    }
}
