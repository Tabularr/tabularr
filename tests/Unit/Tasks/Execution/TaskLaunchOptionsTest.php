<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Utils\NameMark;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskLaunchOptions;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Manage\AddReleaseGroupTags;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** Launch option snapshots preserve preset precedence and ordered track recipes. */
final class TaskLaunchOptionsTest extends TestCase
{
    /** @return iterable<string, array{bool, list<array<string, mixed>>, array<string, mixed>, array<string, mixed>}> */
    public static function snapshots(): iterable
    {
        yield 'posted options without a preset' => [false, [], ['release_groups' => ['Netflix']], ['release_groups' => ['Netflix']]];
        yield 'preset options without posted options' => [false, [['release_groups' => ['Netflix']]], [], ['release_groups' => ['Netflix']]];
        yield 'posted clear wins' => [false, [['release_groups' => ['Netflix']]], ['release_groups' => []], ['release_groups' => []]];
        yield 'a trigger preset sets File List Source' => [false, [['release_groups' => ['Netflix'], 'file_source' => 'database']], [], ['release_groups' => ['Netflix'], 'file_source' => 'database']];
        yield 'a posted File List Source beats the preset' => [false, [['release_groups' => ['Netflix'], 'file_source' => 'database']], ['file_source' => 'disk'], ['release_groups' => ['Netflix'], 'file_source' => 'disk']];
        yield 'generic only uses first preset' => [false, [['release_groups' => ['First']], ['release_groups' => ['Second']]], [], ['release_groups' => ['First']]];
        yield 'track recipes replace posted recipes in order' => [true, [['track_recipe' => ['first' => true], 'release_groups' => ['ignored']], ['track_recipe' => 'ignored'], ['track_recipe' => ['second' => true]]], ['track_recipes' => [['posted' => true]], 'dry_run' => true], ['track_recipes' => [['first' => true], ['second' => true]], 'dry_run' => true]];
        yield 'no preset recipe leaves posted recipes' => [true, [['track_recipe' => null], []], ['track_recipes' => [['posted' => true]]], ['track_recipes' => [['posted' => true]]]];
        yield 'empty recipe is still a recipe' => [true, [['track_recipe' => []]], [], ['track_recipes' => [[]]]];
    }

    /**
     * @param list<array<string, mixed>> $presetOptions
     * @param array<string, mixed> $posted
     * @param array<string, mixed> $expected
     */
    #[DataProvider('snapshots')]
    public function testResolvedSnapshotPreservesLaunchBehavior(bool $editTracks, array $presetOptions, array $posted, array $expected): void
    {
        $key = TaskKeys::of($editTracks ? EditTracks::class : AddReleaseGroupTags::class);
        $definition = (new TaskRegistry())->get($key);
        self::assertNotNull($definition);
        $presets = [];
        foreach ($presetOptions as $index => $options) {
            $presets[] = new TaskPreset($index + 1, 'Preset', $key, null, $options, '', '', null, null);
        }
        $resolved = TaskLaunchOptions::resolve($definition, $presets, $posted);
        self::assertSame($expected, $resolved->options);
        $refused = !$editTracks && ($expected['release_groups'] ?? []) === [];
        self::assertSame($refused ? NameMark::fromStars('*Add Release Group Tags* requires *Release Groups to Tag*.') : null, $resolved->refusal);
    }

    public function testDefinitionDefaultsValidateWithoutBeingStoredAndExplicitClearsWin(): void
    {
        $definition = new TaskDefinition('test', '', 'Test', '', false, false, 1, 'user', [], ['list' => ['en']], requiresOneOf: ['list']);
        $resolved = TaskLaunchOptions::resolve($definition, []);
        self::assertNull($resolved->refusal);
        self::assertSame([], $resolved->options);
        $cleared = TaskLaunchOptions::resolve($definition, [], ['list' => []]);
        self::assertSame('Test cannot run until one of its options is set.', $cleared->refusal);
        self::assertSame(['list' => []], $cleared->options);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}> */
    public static function unnamedLanguages(): iterable
    {
        yield 'old preset' => [['languages' => ['en']], [], true];
        yield 'default ignores multiple choices' => [[], ['unnamed_subtitle_language' => ['en', 'fr']], true];
        yield 'detect ignores empty choice' => [[], ['unnamed_subtitles' => 'detect'], true];
        yield 'set missing choice' => [[], ['unnamed_subtitles' => 'set'], false];
        yield 'set blank choice' => [[], ['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => [' ']], false];
        yield 'set multiple choices' => [[], ['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => ['en', 'fr']], false];
        yield 'set single choice' => [[], ['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => ['en']], true];
        yield 'set single CLI choice' => [[], ['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => 'en'], true];
        yield 'set multiple CLI choices' => [[], ['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => 'en,fr'], false];
        yield 'preset supplies the language' => [['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => ['en']], [], true];
        yield 'posted clear beats preset' => [['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => ['en']], ['unnamed_subtitle_language' => []], false];
        yield 'posted mode beats preset' => [['unnamed_subtitles' => 'set'], ['unnamed_subtitles' => 'undetermined'], true];
        yield 'posted language beats preset' => [['unnamed_subtitles' => 'set', 'unnamed_subtitle_language' => ['en', 'fr']], ['unnamed_subtitle_language' => ['de']], true];
    }

    /**
     * @param array<string, mixed> $presetOptions
     * @param array<string, mixed> $posted
     */
    #[DataProvider('unnamedLanguages')]
    public function testUnnamedLanguageRequirementUsesEffectiveLaunchOptions(array $presetOptions, array $posted, bool $allowed): void
    {
        $key = TaskKeys::of(EmbedSubtitles::class);
        $definition = (new TaskRegistry())->get($key);
        self::assertNotNull($definition);
        $preset = new TaskPreset(1, 'Preset', $key, null, $presetOptions, '', '', null, null);
        $resolved = TaskLaunchOptions::resolve($definition, [$preset], $posted);
        self::assertSame($allowed ? null : NameMark::fromStars('*Set Language* requires exactly one *Language to Set*.'), $resolved->refusal);
        self::assertSame(array_merge($presetOptions, $posted), $resolved->options);
    }
}
