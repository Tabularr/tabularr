<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Web\Services\TrackEditor\TrackPresetFormMapper;
use App\Web\Services\TrackEditor\TrackRecipeSummary;
use PHPUnit\Framework\TestCase;

/** A recipe's settings in words name every value with the builder's own labels. */
final class TrackRecipeSummaryTest extends TestCase
{
    private const array NAMES = ['en' => 'English', 'ja' => 'Japanese'];

    public function testAnEmptyRecipeHasNoSections(): void
    {
        self::assertSame([], TrackRecipeSummary::of(TrackPresetFormMapper::state(['version' => 2]), self::NAMES));
    }

    public function testEverySettingIsSaidWithItsValues(): void
    {
        $recipe = [
            'version' => 2,
            'audio' => [
                'keep' => ['mode' => 'only', 'languages' => ['original', 'en'], 'remove_commentary' => true, 'if_none_match' => 'skip_file'],
                'order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['ja', 'en', 'und']], ['by' => 'format', 'values' => ['FLAC', 'AAC']], ['by' => 'channels', 'direction' => 'ascending'], ['by' => 'commentary', 'direction' => 'last'], ['by' => 'audio_description', 'direction' => 'last']]],
                'default' => ['mode' => 'position', 'position' => 2],
                'missing_language' => ['mode' => 'language', 'language' => 'ja'],
                'names' => ['mode' => 'template', 'template' => '{codec}', 'exceptions' => [['role' => 'hearing_impaired', 'template' => 'A'], ['role' => 'visual_impaired', 'template' => 'B']]],
            ],
            'text' => [
                'keep' => ['mode' => 'none'],
                'default' => ['mode' => 'language', 'language' => 'en'],
                'forced' => ['mode' => 'from_title'],
                'sdh' => ['mode' => 'clear'],
                'names' => ['mode' => 'language_name'],
            ],
            'video' => ['missing_language' => ['mode' => 'original_language'], 'names' => ['mode' => 'clear']],
        ];

        self::assertSame([
            ['kind' => 'video', 'label' => 'Video', 'rows' => [
                ['label' => 'Missing Languages', 'lines' => ['Original Language']],
                ['label' => 'Track Names', 'lines' => ['Clear']],
            ]],
            ['kind' => 'audio', 'label' => 'Audio', 'rows' => [
                ['label' => 'Tracks to Keep', 'lines' => ['Only These Languages: Original Language and English', 'Also Remove All Commentary Tracks', 'If None Match: Skip the File']],
                ['label' => 'Order', 'lines' => ['Language: Japanese, English, then Undetermined', 'Format: FLAC, AAC', 'Channels: Fewest First', 'Commentary: Last', 'Audio Description: Last']],
                ['label' => 'Default Track', 'lines' => ['Track Number 2']],
                ['label' => 'Missing Languages', 'lines' => ['Japanese']],
                ['label' => 'Track Names', 'lines' => ['{codec}', 'SDH: A', 'Audio Description: B']],
            ]],
            ['kind' => 'text', 'label' => 'Subtitles', 'rows' => [
                ['label' => 'Tracks to Keep', 'lines' => ['None']],
                ['label' => 'Default Track', 'lines' => ['English']],
                ['label' => 'Forced Flag', 'lines' => ['From Title']],
                ['label' => 'SDH Flag', 'lines' => ['Clear']],
                ['label' => 'Track Names', 'lines' => ['Language Name']],
            ]],
        ], TrackRecipeSummary::of(TrackPresetFormMapper::state($recipe), self::NAMES));
    }

    public function testACustomRuleIsSaidAsItsRows(): void
    {
        $condition = static fn(string $field, string $operator, mixed $value = null): array => ['kind' => 'condition', 'field' => $field, 'operator' => $operator] + ($value === null ? [] : ['value' => $value]);
        $rule = static fn(string $id, bool $enabled, array $children, array $edits): array => [
            'id' => $id,
            'enabled' => $enabled,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => $children]]],
            'edits' => $edits,
        ];
        $state = TrackPresetFormMapper::state(['version' => 2, 'custom_rules' => [
            $rule('6f3b2a1c-4d5e-4f60-8a7b-9c0d1e2f3a41', true, [$condition('stream_kind', 'equals', 'text'), $condition('language', 'equals', 'en')], ['disposition' => 'remove']),
            $rule('6f3b2a1c-4d5e-4f60-8a7b-9c0d1e2f3a42', false, [$condition('stream_kind', 'equals', 'audio'), $condition('language', 'is_blank')], ['flags' => ['default' => 'off'], 'base_title' => ['operation' => 'template', 'value' => '{codec}']]),
        ]]);
        $rows = TrackRecipeSummary::of($state, self::NAMES)[0]['rows'];

        self::assertSame(['IF Subtitles, Language = English', 'THEN Remove the Track'], $rows[0]['lines']);
        self::assertSame(['Off', 'IF Audio, Language is empty', 'THEN Title from Template: {codec} AND Set a Flag: Default Off'], $rows[1]['lines']);
    }
}
