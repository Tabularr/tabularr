<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe;

use App\Tasks\TrackEdit\Recipe\TrackRecipeRemoval;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TrackRecipes;

/**
 * The Removes Tracks badge agrees with the compiler. A recipe without it removes no track of any
 * file, and one with it removes a track of some file.
 */
final class TrackRecipeRemovalTest extends TestCase
{
    /** @return array<string, array{0: bool, 1: array<string, mixed>}> */
    public static function recipes(): array
    {
        $audio = static fn(array $keep): array => ['version' => 2, 'audio' => ['keep' => $keep]];
        $text = static fn(array $keep): array => ['version' => 2, 'text' => ['keep' => $keep]];

        return [
            'an empty recipe' => [false, ['version' => 2]],
            'every other setting' => [false, ['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'language', 'values' => ['en']]]], 'default' => ['mode' => 'none'], 'names' => ['mode' => 'clear'], 'missing_language' => ['mode' => 'original_language']], 'text' => ['forced' => ['mode' => 'clear'], 'sdh' => ['mode' => 'clear']], 'video' => ['names' => ['mode' => 'clear']]]],
            'leave with a list' => [false, $audio(['mode' => 'leave', 'languages' => ['en'], 'remove_commentary' => true])],
            'only a list' => [true, $audio(['mode' => 'only', 'languages' => ['en']])],
            'only an empty list' => [false, $audio(['mode' => 'only', 'languages' => [], 'remove_commentary' => true, 'one_per_language' => true])],
            'only an empty list of forced subtitles' => [true, $text(['mode' => 'only', 'languages' => [], 'keep_forced' => true])],
            'except a list' => [true, $text(['mode' => 'except', 'languages' => ['en']])],
            'except nothing' => [false, $text(['mode' => 'except', 'languages' => [], 'keep_forced' => true])],
            'commentary' => [true, $audio(['mode' => 'except', 'languages' => [], 'remove_commentary' => true])],
            'SDH' => [true, $text(['mode' => 'except', 'languages' => [], 'remove_sdh' => true])],
            'no language' => [true, $text(['mode' => 'except', 'languages' => [], 'remove_no_language' => true])],
            'extra tracks' => [true, $audio(['mode' => 'except', 'languages' => [], 'one_per_language' => true])],
            'no subtitles' => [true, $text(['mode' => 'none'])],
            'a rule that removes' => [true, self::rule('remove')],
            'a rule that keeps' => [false, self::rule('keep')],
            'a rule that changes' => [false, self::rule('leave')],
            'a rule that is off' => [false, self::rule('remove', ['enabled' => false])],
            'a rule with no enabled state' => [true, self::rule('remove', [], ['enabled'])],
            'a rule with no timing' => [true, self::rule('remove', [], ['timing'])],
        ];
    }

    /** @param array<string, mixed> $recipe */
    #[DataProvider('recipes')]
    public function testTheBadgeAgreesWithTheCompiler(bool $removes, array $recipe): void
    {
        $recipes = new TrackRecipes();
        $file = TrackRecipes::file([
            ['audio', 'ja', '', ['default']],
            ['audio', 'en', 'Commentary'],
            ['audio', 'en', ''],
            ['audio', 'en', ''],
            ['audio', 'und', ''],
            ['text', 'en', '', ['default']],
            ['text', 'en', 'SDH'],
            ['text', 'en', 'Signs'],
            ['text', 'es', ''],
            ['text', 'und', ''],
        ]);
        $removed = array_filter($recipes->compile($file, $recipe)->tracks, static fn($track): bool => $track->removed);

        self::assertSame($removes, $removed !== []);
        self::assertSame($removes, TrackRecipeRemoval::removesTracks($recipe));
        $parsed = $recipes->parser()->parse($recipe);
        self::assertTrue($parsed->isSuccess());
        self::assertSame($removes, TrackRecipeRemoval::removesTracks($parsed->getValue()->toArray()), 'The stored form reads the same.');
    }

    /** No recipe without the badge removes a track, over many recipes and files. */
    public function testARecipeWithoutTheBadgeRemovesNoTrack(): void
    {
        $recipes = new TrackRecipes();
        mt_srand(20261124);
        $badged = 0;
        $removing = 0;
        for ($run = 0; $run < 600; $run++) {
            $recipe = self::randomRecipe();
            $removes = TrackRecipeRemoval::removesTracks($recipe);
            $badged += $removes ? 1 : 0;
            $tracks = $recipes->compile(self::randomFile(), $recipe)->tracks;
            $removed = array_filter($tracks, static fn($track): bool => $track->removed) !== [];
            $removing += $removed ? 1 : 0;
            self::assertFalse($removed && !$removes, 'A recipe without the badge removed a track: ' . json_encode($recipe));
        }
        self::assertGreaterThan(100, $removing);
        self::assertLessThan(600, $badged);
    }

    public function testABrokenRecipeRemovesNothing(): void
    {
        foreach ([null, 'text', [], ['audio' => 'x'], ['audio' => ['keep' => ['mode' => 'bogus']]], ['custom_rules' => 'x'], ['custom_rules' => ['x']]] as $recipe) {
            self::assertFalse(TrackRecipeRemoval::removesTracks($recipe));
        }
    }

    /**
     * @param array<string, mixed> $over
     * @param list<string> $without
     * @return array<string, mixed>
     */
    private static function rule(string $disposition, array $over = [], array $without = []): array
    {
        $rule = $over + [
            'id' => '6f3b2a1c-4d5e-4f60-8a7b-9c0d1e2f3a4b',
            'enabled' => true,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text']]],
            'edits' => ['disposition' => $disposition, 'language' => ['operation' => 'leave'], 'base_title' => $disposition === 'leave' ? ['operation' => 'set', 'value' => 'A'] : ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
        ];

        return ['version' => 2, 'custom_rules' => [array_diff_key($rule, array_flip($without))]];
    }

    /** @return array<string, mixed> */
    private static function randomRecipe(): array
    {
        $bool = static fn(): bool => mt_rand(0, 2) === 0;
        $languages = static fn(): array => array_values(array_filter(['en', 'ja', 'original', 'es'], static fn(): bool => mt_rand(0, 3) === 0));
        $recipe = ['version' => 2];
        if ($bool()) {
            $recipe['audio'] = ['keep' => ['mode' => ['leave', 'only', 'except'][mt_rand(0, 2)], 'languages' => $languages(), 'remove_commentary' => $bool(), 'remove_no_language' => $bool(), 'one_per_language' => $bool(), 'if_none_match' => ['keep_all', 'skip_file'][mt_rand(0, 1)]]];
        }
        if ($bool()) {
            $recipe['text'] = ['keep' => ['mode' => ['leave', 'only', 'except', 'none'][mt_rand(0, 3)], 'languages' => $languages(), 'keep_forced' => $bool(), 'remove_sdh' => $bool(), 'remove_no_language' => $bool(), 'one_per_language' => $bool(), 'if_none_match' => ['keep_all', 'skip_file', 'remove'][mt_rand(0, 2)]]];
        }
        if ($bool()) {
            $recipe += ['custom_rules' => self::rule(['remove', 'keep', 'leave'][mt_rand(0, 2)], ['enabled' => mt_rand(0, 1) === 1])['custom_rules']];
        }

        return $recipe;
    }

    private static function randomFile(): \App\Tasks\TrackEdit\TrackFileSnapshot
    {
        $tracks = [];
        for ($i = mt_rand(1, 4); $i > 0; $i--) {
            $tracks[] = ['audio', ['en', 'ja', 'es', 'und'][mt_rand(0, 3)], ['', 'Commentary'][mt_rand(0, 1)]];
        }
        for ($i = mt_rand(0, 5); $i > 0; $i--) {
            $tracks[] = ['text', ['en', 'ja', 'es', 'und'][mt_rand(0, 3)], ['', 'SDH', 'Signs'][mt_rand(0, 2)]];
        }

        return TrackRecipes::file($tracks, ['ja', 'en', 'und'][mt_rand(0, 2)]);
    }
}
