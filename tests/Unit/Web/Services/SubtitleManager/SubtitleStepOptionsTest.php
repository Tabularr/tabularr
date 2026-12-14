<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\SubtitleManager;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\BuildsSubtitleCleanStep;
use Tests\Support\Tasks\TaskKeys;

final class SubtitleStepOptionsTest extends TestCase
{
    use BuildsSubtitleCleanStep;

    private const array BOTH = [CleanSubtitleFiles::class => SubtitleOrigin::External, CleanEmbeddedSubtitles::class => SubtitleOrigin::Embedded];

    public function testPerFilePlansDoNotOfferRunWideTrackSelectionFieldsOrValues(): void
    {
        $options = ['track_roles' => ['forced'], 'excluded_track_roles' => ['sdh'], 'track_positions' => ['2']];
        $view = $this->subtitleStepOptions()->describe(self::BOTH, $options, [], '');
        foreach (array_keys($options) as $key) {
            self::assertNotContains($key, array_column($view['fields'], 'key'));
            self::assertArrayNotHasKey($key, $view['values']);
        }
        self::assertFalse($view['changed']);
    }

    public function testTheFieldsOfBothTasksAreListedOnceInTheirOrderWithoutTheHiddenOnes(): void
    {
        $view = $this->subtitleStepOptions()->describe(self::BOTH, [], ['subtitle_languages'], '');

        self::assertSame(
            ['cleaning_languages', 'purge_threshold', 'ad_block_gap_seconds', 'opening_grace_seconds', 'remove_advertisements',
                'fix_music_notes', 'repair_broken_characters', 'remove_escape_codes', 'remove_stray_cue_numbers', 'remove_malformed_timing_lines', 'strings_to_keep', 'strings_to_remove',
                'keep_companies', 'keep_websites', 'keep_phrases', 'flag_credits', 'flag_phrases',
                'score_credits', 'score_names', 'score_websites', 'score_phrases', 'score_spam', 'score_release_tags', 'score_symbols',
                'remove_credits', 'remove_names', 'remove_websites', 'remove_email', 'remove_phrases', 'remove_spam', 'remove_release_tags', 'subtitle_formats'],
            array_column($view['fields'], 'key'),
        );
        self::assertSame([
            'cleaning_languages' => ['en', 'enm', 'und'],
            'purge_threshold' => 3,
            'ad_block_gap_seconds' => 1.0,
            'opening_grace_seconds' => 2.0,
            'remove_advertisements' => true,
            'fix_music_notes' => true,
            'repair_broken_characters' => true,
            'remove_escape_codes' => true,
            'remove_stray_cue_numbers' => true,
            'remove_malformed_timing_lines' => true,
            'strings_to_keep' => [],
            'strings_to_remove' => [],
            'keep_companies' => true,
            'keep_websites' => true,
            'keep_phrases' => true,
            'flag_credits' => true,
            'flag_phrases' => true,
            'score_credits' => true,
            'score_names' => true,
            'score_websites' => true,
            'score_phrases' => true,
            'score_spam' => true,
            'score_release_tags' => true,
            'score_symbols' => true,
            'remove_credits' => true,
            'remove_names' => true,
            'remove_websites' => true,
            'remove_email' => true,
            'remove_phrases' => true,
            'remove_spam' => true,
            'remove_release_tags' => true,
            'subtitle_formats' => ['srt', 'ass'],
        ], $view['values']);
        self::assertFalse($view['changed']);
        self::assertSame('', $view['preset']);
    }

    /** One set of values reaches both tasks, so a field one task alone takes says which files it reaches. */
    public function testAFieldOneKindAloneTakesSaysSoWhenTheSelectionHoldsBoth(): void
    {
        $fields = array_column($this->subtitleStepOptions()->describe(self::BOTH, [], ['subtitle_languages'], '')['fields'], 'description', 'key');
        $external = array_column($this->subtitleStepOptions()->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], [], [], '')['fields'], 'description', 'key');

        self::assertStringEndsWith('It applies to external files, and embedded tracks keep the default.', Cast::toString($fields['purge_threshold']));
        self::assertStringEndsWith('It applies to embedded tracks.', Cast::toString($fields['subtitle_formats']));
        self::assertStringNotContainsString('It applies to', Cast::toString($fields['cleaning_languages']), 'Both tasks take the language gate.');
        self::assertStringNotContainsString('It applies to', Cast::toString($external['purge_threshold']), 'With one kind there is no other to name.');
    }

    /** A preset belongs to one task, so Save As names the task only when the Apply runs one. */
    public function testSaveAsStoresUnderTheOneTaskTheApplyRuns(): void
    {
        $options = $this->subtitleStepOptions();

        self::assertSame(TaskKeys::of(CleanSubtitleFiles::class), $options->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], [], [], '')['saveTask']);
        self::assertSame('', $options->describe(self::BOTH, [], [], '')['saveTask']);
    }

    public function testTheSetValuesOverTheDefaultsAndUnknownKeysAreLeftOut(): void
    {
        $view = $this->subtitleStepOptions()->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], ['purge_threshold' => 2, 'bogus' => 1], [], '');

        self::assertSame(2, $view['values']['purge_threshold']);
        self::assertArrayNotHasKey('bogus', $view['values']);
        self::assertTrue($view['changed']);
        self::assertSame('custom', $view['preset']);
    }

    /** Values that equal the defaults, as a preset of the task defaults sets them, change nothing, so the options show no dot. */
    public function testValuesThatEqualTheDefaultsAreNoChange(): void
    {
        $options = $this->subtitleStepOptions();
        $default = Cast::toInt($options->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], [], [], '')['values']['purge_threshold']);

        self::assertFalse($options->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], ['purge_threshold' => $default], [], '')['changed']);
        self::assertTrue($options->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], ['purge_threshold' => $default + 1], [], '')['changed']);
    }

    public function testAPresetIsOfferedWithTheValuesOfTheShownFieldsAndShownAsChosenWhileTheyHold(): void
    {
        $presets = [
            self::preset(6, 'Aggressive', TaskKeys::of(CleanSubtitleFiles::class), ['purge_threshold' => 2, 'skip_processed' => true]),
            self::preset(7, 'Timeouts only', TaskKeys::of(CleanSubtitleFiles::class), ['file_time_limit_seconds' => 60]),
            self::preset(8, 'Other task', TaskKeys::of(FixSubtitleFiles::class), ['cleaning_languages' => []]),
        ];
        $options = $this->subtitleStepOptions($presets);

        $offered = $options->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], [], [], '')['presets'];
        self::assertSame([['id' => 6, 'name' => 'Aggressive', 'task' => 'Clean Subtitle Files', 'options' => ['purge_threshold' => 2], 'menu' => ['value' => '6', 'label' => 'Aggressive']]], $offered);

        self::assertSame('6', $options->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], ['purge_threshold' => '2'], [], '6')['preset']);
        self::assertSame('custom', $options->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], ['purge_threshold' => 4], [], '6')['preset']);
    }

    /** Presets of both tasks are listed task by task under each task's label, so two of one name stay apart. */
    public function testAMixedSelectionGroupsThePresetsByTask(): void
    {
        $files = TaskKeys::of(CleanSubtitleFiles::class);
        $embedded = TaskKeys::of(CleanEmbeddedSubtitles::class);
        $options = $this->subtitleStepOptions([
            self::preset(1, 'Standard', $embedded, ['purge_threshold' => 2], $embedded . ':standard'),
            self::preset(2, 'Standard', $files, ['purge_threshold' => 2], $files . ':standard'),
            self::preset(3, 'Anime', $embedded, ['purge_threshold' => 4]),
            self::preset(4, 'Anime', $files, ['purge_threshold' => 4]),
        ]);

        $menu = array_column($options->describe(self::BOTH, [], [], '')['presets'], 'menu');

        self::assertSame(
            [['2', 'Clean Subtitle Files'], ['4', 'Clean Subtitle Files'], ['1', 'Clean Embedded Subtitles'], ['3', 'Clean Embedded Subtitles']],
            array_map(static fn(array $option): array => [$option['value'], $option['group'] ?? ''], $menu),
        );
        self::assertSame([true, false, true, false], array_map(static fn(array $option): bool => isset($option['icon']), $menu), 'A built-in keeps its lock inside its task.');
    }

    /** A menu of one task keeps the Built-in heading over its built-ins. */
    public function testASingleTaskMenuKeepsTheBuiltInGroup(): void
    {
        $files = TaskKeys::of(CleanSubtitleFiles::class);
        $options = $this->subtitleStepOptions([
            self::preset(2, 'Standard', $files, ['purge_threshold' => 2], $files . ':standard'),
            self::preset(4, 'Anime', $files, ['purge_threshold' => 4]),
        ]);

        $menu = array_column($options->describe([CleanSubtitleFiles::class => SubtitleOrigin::External], [], [], '')['presets'], 'menu');

        self::assertSame(['Built-in', ''], array_map(static fn(array $option): string => $option['group'] ?? '', $menu));
    }

    /** @param array<string, mixed> $options */
    private static function preset(int $id, string $name, string $taskKey, array $options, ?string $builtinKey = null): TaskPreset
    {
        return new TaskPreset($id, $name, $taskKey, null, $options, '', '', null, null, $builtinKey);
    }
}
