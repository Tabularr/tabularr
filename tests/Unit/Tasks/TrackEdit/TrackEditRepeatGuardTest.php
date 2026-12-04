<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskScheduleRefusal;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2;
use App\Tasks\TrackEdit\TrackEditRepeatGuard;
use App\Tasks\TrackEdit\TrackEditRepeatLook;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\Triggers\TriggerTaskRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TrackEditLeftStatesFactory;
use Tests\Support\TrackRecipes;

/**
 * Edit Tracks runs every preset on a schedule and a trigger, also one that removes or keeps a track
 * by a value it gives to a track by the track's position, and {@see TrackEditRepeatGuard} keeps such
 * a preset from changing a file at every run.
 *
 * The differential test runs each preset of a wide set five times through the real compiler, each
 * run over the file the run before wrote, once as a person runs it and once as a schedule runs it,
 * where the guard looks one run ahead and skips a file whose tracks an earlier run of the preset
 * left while its next run would change them again. Five runs, because a rule that gives a value by
 * position gives it to one more track after any removal and then stops, so three runs can change a
 * file that then stays as it is.
 */
final class TrackEditRepeatGuardTest extends TestCase
{
    /** The values a rule removes or keeps a track by, with the condition and the edit that gives it. */
    private const array VALUES = [
        'forced'           => [['forced', 'is_true', null], ['flags' => ['forced' => 'on']]],
        'hearing_impaired' => [['hearing_impaired', 'is_true', null], ['flags' => ['hearing_impaired' => 'on']]],
        'commentary'       => [['commentary', 'is_true', null], ['flags' => ['commentary' => 'on']]],
        'default'          => [['default', 'is_true', null], ['flags' => ['default' => 'on']]],
        'title'            => [['title', 'contains', 'Marked'], ['base_title' => ['operation' => 'set', 'value' => 'Marked']]],
        'language'         => [['language', 'equals', 'ger'], ['language' => ['operation' => 'set', 'value' => 'ger']]],
    ];

    private const int RUNS = 5;

    /**
     * No preset of the set changes a file at every scheduled run, while more than forty of them
     * change one at every run a person starts, and the guard never skips a file of a preset that
     * settles after one run, so such a preset changes a file on a schedule as it does by hand.
     */
    public function testNoPresetChangesAFileAtEveryScheduledRun(): void
    {
        $recipes = new TrackRecipes();
        $files = self::files();
        $wrong = [];
        $everyCall = 0;
        foreach (self::presets() as $label => $recipe) {
            if ($recipes->parser()->parse($recipe)->isFailure()) {
                continue;
            }
            self::assertSame([null, ''], self::refusals([$recipe]), $label . ' runs on a schedule and a trigger');
            $guard = new TrackEditLeftStatesFactory();
            foreach ($files as $name => $file) {
                $byHand = self::changesPerRun($recipes, $file, [$recipe]);
                $scheduled = self::changesPerRun($recipes, $file, [$recipe], $guard->guard($recipes));
                $everyCall += in_array(0, $byHand, true) ? 0 : 1;
                if (!in_array(0, $scheduled, true)) {
                    $wrong[] = sprintf('%s on %s changed the file at every scheduled run: %s', $label, $name, json_encode($scheduled));
                }
                if ($byHand[0] > 0 && array_sum(array_slice($byHand, 1)) === 0 && $scheduled !== $byHand) {
                    $wrong[] = sprintf('%s on %s settles after one run but ran %s on a schedule', $label, $name, json_encode($scheduled));
                }
            }
        }

        self::assertSame([], $wrong);
        self::assertGreaterThan(40, $everyCall, 'the set holds presets that change a file at every run a person starts');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function typePairs(): iterable
    {
        foreach (array_keys(self::VALUES) as $value) {
            foreach (['audio', 'text'] as $ruleType) {
                foreach (['audio', 'text'] as $givenType) {
                    yield sprintf('a rule of %s tracks by %s, given to %s tracks', $ruleType, $value, $givenType) => [$value, $ruleType, $givenType];
                }
            }
        }
        foreach (['audio', 'text', 'video'] as $markedType) {
            foreach (['audio', 'text'] as $ruleType) {
                yield sprintf('a rule of %s tracks by the Default mark, beside Default Track of %s', $ruleType, $markedType) => ['default track', $ruleType, $markedType];
            }
        }
    }

    /**
     * A rule that removes tracks by a value another rule or Default Track gives by position runs on
     * a schedule and a trigger, of whichever track types the two are, and its last scheduled runs
     * change no file.
     */
    #[DataProvider('typePairs')]
    public function testARuleByAValueGivenByPositionRunsAndSettlesOnASchedule(string $value, string $ruleType, string $givenType): void
    {
        if ($value === 'default track') {
            $recipe = self::recipe([self::rule('remove', $ruleType, ['default', 'is_true', null])], [$givenType => ['default' => ['mode' => 'position', 'position' => 1]]]);
        } else {
            [$condition, $edits] = self::VALUES[$value];
            $recipe = self::recipe([self::rule('remove', $ruleType, $condition), self::rule('leave', $givenType, ['stream_kind_order', 'equals', 0], $edits)]);
        }

        self::assertSame([null, ''], self::refusals([$recipe]), 'it runs on a schedule and a trigger');
        $recipes = new TrackRecipes();
        foreach (self::files() as $name => $file) {
            $scheduled = self::changesPerRun($recipes, $file, [$recipe], new TrackEditLeftStatesFactory()->guard($recipes));
            self::assertSame([0, 0], array_slice($scheduled, -2), $name . ': ' . json_encode($scheduled));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function removingValues(): iterable
    {
        yield 'Forced flag' => ['forced'];
        yield 'title' => ['title'];
        yield 'language' => ['language'];
    }

    /**
     * A preset that removes a track by a value it gives to the first subtitle track gives the value
     * at one run and removes that track at the next, so a person who runs it again and again loses a
     * subtitle track at every second run, and on a schedule it gives the value at its first run and
     * then leaves every track where it is.
     */
    #[DataProvider('removingValues')]
    public function testAPresetThatRemovesByAValueItMovesRemovesOnlyAtItsFirstScheduledRun(string $value): void
    {
        [$condition, $edits] = self::VALUES[$value];
        $recipe = self::recipe([self::rule('remove', 'text', $condition), self::rule('leave', 'text', ['stream_kind_order', 'equals', 0], $edits)]);
        $recipes = new TrackRecipes();
        $file = self::files()['English'];

        $byHand = self::tracksPerRun($recipes, $file, [$recipe]);
        $scheduled = self::tracksPerRun($recipes, $file, [$recipe], new TrackEditLeftStatesFactory()->guard($recipes));

        self::assertSame([0, 1, 1, 2, 2], array_map(static fn(int $tracks): int => count($file->tracks) - $tracks, $byHand), 'by hand, every second run removes a subtitle track');
        self::assertSame(array_fill(0, self::RUNS, count($file->tracks)), $scheduled, 'on a schedule, no run removes a track');
    }

    /**
     * A chain runs as one recipe, so a rule of the second preset follows a value the first one gives
     * by position, and the guard reads the chain as the launch compiles it.
     */
    public function testAChainWhoseSecondPresetFollowsTheFirstSettlesOnASchedule(): void
    {
        [$condition, $edits] = self::VALUES['forced'];
        $chain = [
            self::recipe([self::rule('leave', 'text', ['stream_kind_order', 'equals', 0], $edits)]),
            self::recipe([self::rule('remove', 'text', $condition)]),
        ];
        $recipes = new TrackRecipes();
        $file = self::files()['English'];

        self::assertSame([null, ''], self::refusals($chain));
        self::assertNotContains(0, self::changesPerRun($recipes, $file, $chain), 'by hand, the chain changes the file at every run');
        self::assertSame([0, 0, 0, 0], array_slice(self::changesPerRun($recipes, $file, $chain, new TrackEditLeftStatesFactory()->guard($recipes)), 1));
    }

    /**
     * The presets of the differential test, by a label that says what each does.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function presets(): array
    {
        $presets = [];
        $places = ['by language' => ['language', 'equals', 'eng'], 'by position' => ['stream_kind_order', 'equals', 0], 'by count' => ['stream_kind_count', 'greater_than', 1]];
        foreach (self::VALUES as $value => [$condition, $edits]) {
            foreach (['audio', 'text'] as $type) {
                foreach (['remove' => [], 'keep' => [$type => ['keep' => ['mode' => 'only', 'languages' => ['es']]]]] as $disposition => $types) {
                    $decider = self::rule($disposition, $type, $condition);
                    foreach ($places as $placeName => $place) {
                        foreach (['audio', 'text'] as $givenType) {
                            $presets["$disposition $type by $value, a rule gives it to $givenType $placeName"] = self::recipe([$decider, self::rule('leave', $givenType, $place, $edits)], $types);
                        }
                    }
                    foreach (self::settingsThatGive($value) as $settingName => $settings) {
                        $presets["$disposition $type by $value, $settingName"] = self::recipe([$decider], Cast::toStringKeyedArray(array_replace_recursive($types, $settings)));
                    }
                }
                foreach (['only eng' => ['mode' => 'only', 'languages' => ['en']], 'none' => ['mode' => 'none'], 'except eng' => ['mode' => 'except', 'languages' => ['en']]] as $keepName => $keep) {
                    foreach ([0, 2] as $position) {
                        $presets["keep $type by $value, Tracks to Keep $keepName, a rule gives it to position $position"] = self::recipe(
                            [self::rule('keep', $type, $condition), self::rule('leave', $type, ['stream_kind_order', 'equals', $position], $edits)],
                            [$type => ['keep' => $keep]],
                        );
                    }
                }
            }
        }

        $inverse = [
            'without the Forced flag, a rule sets it' => [['forced', 'is_false', null], ['flags' => ['forced' => 'on']]],
            'without the Forced flag, a rule clears it' => [['forced', 'is_false', null], ['flags' => ['forced' => 'off']]],
            'with the Forced flag, a rule clears it' => [['forced', 'is_true', null], ['flags' => ['forced' => 'off']]],
            'without the Commentary flag, a rule clears it' => [['commentary', 'is_false', null], ['flags' => ['commentary' => 'off']]],
            'a title without Marked, a rule sets Marked' => [['title', 'not_contains', 'Marked'], ['base_title' => ['operation' => 'set', 'value' => 'Marked']]],
            'a blank title, a rule clears titles' => [['title', 'is_blank', null], ['base_title' => ['operation' => 'clear']]],
            'a language other than German, a rule sets German' => [['language', 'not_equals', 'ger'], ['language' => ['operation' => 'set', 'value' => 'ger']]],
            'German, a rule sets de' => [['language', 'equals', 'ger'], ['language' => ['operation' => 'set', 'value' => 'de']]],
        ];
        foreach ($inverse as $name => [$condition, $edits]) {
            foreach (['audio', 'text'] as $type) {
                $presets["remove $type $name at position 0"] = self::recipe([self::rule('remove', $type, $condition), self::rule('leave', $type, ['stream_kind_order', 'equals', 0], $edits)]);
                $presets["remove $type $name at file position 2"] = self::recipe([self::rule('remove', $type, $condition), self::rule('leave', null, ['stream_order', 'equals', 2], $edits)]);
            }
        }

        foreach (['forced' => ['Forced', 'forced'], 'hearing_impaired' => ['SDH', 'sdh']] as $flag => [$word, $setting]) {
            foreach (['text', 'audio'] as $namedType) {
                $presets["remove subtitles by $flag, a rule names $namedType position 0 $word, $setting from the title"] = self::recipe(
                    [self::rule('remove', 'text', [$flag, 'is_true', null]), self::rule('leave', $namedType, ['stream_kind_order', 'equals', 0], ['base_title' => ['operation' => 'set', 'value' => $word]])],
                    ['text' => [$setting => ['mode' => 'from_title']]],
                );
            }
        }
        foreach (['audio', 'text'] as $type) {
            $presets["remove $type by the title German, a rule sets German at position 0, Track Names by language"] = self::recipe(
                [self::rule('remove', $type, ['title', 'contains', 'German']), self::rule('leave', $type, ['stream_kind_order', 'equals', 0], ['language' => ['operation' => 'set', 'value' => 'ger']])],
                [$type => ['names' => ['mode' => 'language_name']]],
            );
            $presets["remove $type by the title Commentary, a rule sets Commentary at position 0, Track Names with flags"] = self::recipe(
                [self::rule('remove', $type, ['title', 'contains', 'Commentary']), self::rule('leave', $type, ['stream_kind_order', 'equals', 0], ['flags' => ['commentary' => 'on']])],
                [$type => ['names' => ['mode' => 'template', 'template' => '{language_name} {properties}']]],
            );
            $presets["remove $type by the Default mark, a rule forces subtitle position 0, Default Track by language"] = self::recipe(
                [self::rule('remove', $type, ['default', 'is_true', null]), self::rule('leave', 'text', ['stream_kind_order', 'equals', 0], ['flags' => ['forced' => 'on']])],
                [$type => ['default' => ['mode' => 'language', 'language' => 'en']]],
            );
        }

        return $presets;
    }

    /**
     * The settings that give a value to the tracks of a type, by a label.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function settingsThatGive(string $value): array
    {
        $settings = [];
        foreach (['audio', 'text'] as $type) {
            if ($value === 'default') {
                foreach (['position' => ['mode' => 'position', 'position' => 1], 'language' => ['mode' => 'language', 'language' => 'en'], 'original language' => ['mode' => 'original_language'], 'none' => ['mode' => 'none']] as $mode => $setting) {
                    $settings["Default Track by $mode for $type"] = [$type => ['default' => $setting]];
                }
            }
            if ($value === 'title') {
                $settings["Track Names by a template for $type"] = [$type => ['names' => ['mode' => 'template', 'template' => 'Marked {language_name}']]];
                $settings["Track Names cleared for $type"] = [$type => ['names' => ['mode' => 'clear']]];
            }
            if ($value === 'language') {
                $settings["Missing Languages for $type"] = [$type => ['missing_language' => ['mode' => 'language', 'language' => 'de']]];
            }
        }
        if ($value === 'forced' || $value === 'hearing_impaired') {
            $key = $value === 'forced' ? 'forced' : 'sdh';
            $settings["$key from the title"] = ['text' => [$key => ['mode' => 'from_title']]];
            $settings["$key cleared"] = ['text' => [$key => ['mode' => 'clear']]];
        }

        return $settings;
    }

    /**
     * Files with enough tracks of each kind for every cycle to show at each of the runs.
     *
     * @return array<string, TrackFileSnapshot>
     */
    private static function files(): array
    {
        $languages = ['fre', 'ger', 'ita', 'eng', 'spa', 'jpn'];

        return [
            'English' => TrackRecipes::file(self::tracks(10, static fn(int $i): string => 'eng', static fn(int $i): array => $i === 0 ? ['default'] : []), 'en'),
            'many languages' => TrackRecipes::file(self::tracks(6, static fn(int $i): string => $languages[$i], static fn(int $i): array => $i === 0 ? ['default'] : []), 'en'),
            'flagged' => TrackRecipes::file(self::tracks(8, static fn(int $i): string => 'eng', static fn(int $i): array => ['forced', 'hearing_impaired', 'commentary', ...($i === 0 ? ['default'] : [])]), 'en'),
            'Spanish first' => TrackRecipes::file(self::tracks(10, static fn(int $i): string => $i < 8 ? 'spa' : 'eng', static fn(int $i): array => $i === 0 ? ['default'] : []), 'en'),
            'one audio track' => TrackRecipes::file([['audio', 'eng', 'A', ['default'], 6], ...array_map(static fn(int $i): array => ['text', 'eng', "T$i", ['forced', 'commentary', ...($i === 0 ? ['default'] : [])]], range(0, 9))], 'en'),
            'mixed' => TrackRecipes::file([
                ['audio', 'eng', '', ['default'], 6], ['audio', 'spa', '', [], 6], ['audio', 'fre', '', [], 2], ['audio', 'eng', 'Commentary', ['commentary'], 2],
                ['text', 'eng', '', ['default']], ['text', 'eng', 'Forced', ['forced']], ['text', 'eng', 'SDH', ['hearing_impaired']], ['text', 'spa', ''], ['text', 'fre', ''],
            ], 'en'),
        ];
    }

    /**
     * As many audio tracks and subtitle tracks, each titled by its number.
     *
     * @param \Closure(int): string $language
     * @param \Closure(int): list<string> $flags
     * @return list<array{0: 'audio'|'text', 1: string, 2: string, 3: list<string>, 4?: int}>
     */
    private static function tracks(int $count, \Closure $language, \Closure $flags): array
    {
        $tracks = [];
        foreach (['audio', 'text'] as $type) {
            foreach (range(0, $count - 1) as $i) {
                $tracks[] = $type === 'audio' ? [$type, $language($i), "A$i", $flags($i), 6] : [$type, $language($i), "T$i", $flags($i)];
            }
        }

        return $tracks;
    }

    /**
     * What a schedule and a trigger say of a chain of Edit Tracks presets: the schedule's refusal or
     * null, and the trigger's refusal or an empty text.
     *
     * @param list<array<string, mixed>> $chain
     * @return array{?string, string}
     */
    private static function refusals(array $chain): array
    {
        $definition = new TaskRegistry()->get('c89a360c');
        self::assertNotNull($definition);
        $presets = array_map(static fn(array $recipe): TaskPreset => new TaskPreset(1, 'Nightly', 'c89a360c', null, ['track_recipe' => $recipe], '2026-12-03 00:00:00', '2026-12-03 00:00:00', null, null), $chain);

        return [TaskScheduleRefusal::of($definition, $presets), TriggerTaskRefusal::ofOptions($definition, $presets)];
    }

    /**
     * How many changes each run made, each run over the file the one before wrote, where a guard
     * skips a file as a schedule's launch does.
     *
     * @param list<array<string, mixed>> $chain
     * @return list<int>
     */
    private static function changesPerRun(TrackRecipes $recipes, TrackFileSnapshot $file, array $chain, ?TrackEditRepeatGuard $guard = null): array
    {
        $changes = [];
        foreach (self::runs($recipes, $file, $chain, $guard) as [$preview, $skipped]) {
            $changes[] = $skipped ? 0 : count(TrackRecipes::changes($preview));
        }

        return $changes;
    }

    /**
     * How many tracks the file holds after each run.
     *
     * @param list<array<string, mixed>> $chain
     * @return list<int>
     */
    private static function tracksPerRun(TrackRecipes $recipes, TrackFileSnapshot $file, array $chain, ?TrackEditRepeatGuard $guard = null): array
    {
        $tracks = [];
        foreach (self::runs($recipes, $file, $chain, $guard) as [, , $after]) {
            $tracks[] = count($after->tracks);
        }

        return $tracks;
    }

    /**
     * Each run's plan, whether the guard skipped the file, and the file the run left.
     *
     * @param list<array<string, mixed>> $chain
     * @return list<array{\App\Tasks\TrackEdit\Compiler\TrackCompilationPreview, bool, TrackFileSnapshot}>
     */
    private static function runs(TrackRecipes $recipes, TrackFileSnapshot $file, array $chain, ?TrackEditRepeatGuard $guard): array
    {
        $parsed = array_map(static fn(array $recipe): TrackRecipeV2 => $recipes->parse($recipe), $chain);
        $key = hash('sha256', serialize($chain));
        $runs = [];
        for ($run = 0; $run < self::RUNS; $run++) {
            $preview = $recipes->compileChain($file, $chain);
            $skipped = $guard !== null && $guard->look($key, $parsed, $file, $preview, 1000 + $run) === TrackEditRepeatLook::Left;
            if (!$skipped) {
                $file = TrackRecipes::written($file, $preview);
            }
            $runs[] = [$preview, $skipped, $file];
        }

        return $runs;
    }

    /**
     * @param list<array<string, mixed>> $rules
     * @param array<string, mixed> $types
     * @return array<string, mixed>
     */
    private static function recipe(array $rules, array $types = []): array
    {
        return ['version' => 2] + $types + ['custom_rules' => $rules];
    }

    /**
     * A rule of the tracks of one type, or of every type when it is null, that match a condition.
     *
     * @param array{string, string, mixed} $condition
     * @param array<string, mixed> $edits
     * @return array<string, mixed>
     */
    private static function rule(string $disposition, ?string $type, array $condition, array $edits = []): array
    {
        $children = $type === null ? [] : [['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => $type]];
        $children[] = ['kind' => 'condition', 'field' => $condition[0], 'operator' => $condition[1]] + ($condition[2] === null ? [] : ['value' => $condition[2]]);

        return [
            'id' => sprintf('%08x-0000-4000-8000-000000000000', crc32(serialize([$disposition, $type, $condition, $edits]))),
            'enabled' => true,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => $children],
            'edits' => $edits + ['disposition' => $disposition, 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
        ];
    }
}
