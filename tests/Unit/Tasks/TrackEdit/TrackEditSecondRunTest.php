<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackEditSecondRun;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use PHPUnit\Framework\TestCase;
use Tests\Support\TrackRecipes;

/**
 * The second compile of a launch: the file a run leaves, whether a plan changes a file, and the key
 * of a file's tracks, held against the presets that never settle and against ones that settle
 * after one run.
 */
final class TrackEditSecondRunTest extends TestCase
{
    /** Default Track set to None beside a rule that marks each audio track without the Default mark as the default. */
    private const array FLIP_DEFAULT = ['version' => 2, 'audio' => ['default' => ['mode' => 'none']], 'custom_rules' => [[
        'id' => '0badc0de-0000-4000-8000-000000000002', 'enabled' => true, 'timing' => 'before',
        'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
            ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
            ['kind' => 'condition', 'field' => 'default', 'operator' => 'is_false'],
        ]],
        'edits' => ['disposition' => 'leave', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => ['default' => 'on']],
    ]]];

    /** A title change that adds an x at the end of every subtitle title, so it matches its own result. */
    private const array APPEND_X = ['version' => 2, 'custom_rules' => [[
        'id' => '0badc0de-0000-4000-8000-000000000003', 'enabled' => true, 'timing' => 'before',
        'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
            ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text'],
        ]],
        'edits' => ['disposition' => 'leave', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [['operation' => 'regex_replace', 'pattern' => '$', 'replacement' => 'x', 'flags' => '']], 'flags' => []],
    ]]];

    public function testThePresetsThatNeverSettleStillChangeTheFileAtTheSecondRun(): void
    {
        $recipes = new TrackRecipes();
        foreach (['flip default' => self::FLIP_DEFAULT, 'append x' => self::APPEND_X] as $label => $recipe) {
            $file = self::file();
            $first = $recipes->compile($file, $recipe);
            self::assertTrue(TrackEditSecondRun::changesFile($first), $label . ' changes the file at the first run');
            $after = TrackEditSecondRun::fileAfter($file, $first);
            self::assertTrue(TrackEditSecondRun::changesFile($recipes->compile($after, $recipe)), $label . ' changes the file again at the second run');
            self::assertNotSame(TrackEditSecondRun::stateKey($file), TrackEditSecondRun::stateKey($after), $label . ' leaves other tracks');
        }
    }

    public function testAPositionRuleThatSettlesFindsNothingToChangeAtTheSecondRun(): void
    {
        $recipes = new TrackRecipes();
        $recipe = ['version' => 2, 'custom_rules' => [[
            'id' => '0badc0de-0000-4000-8000-000000000004', 'enabled' => true, 'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text'],
                ['kind' => 'condition', 'field' => 'stream_kind_order', 'operator' => 'greater_or_equal', 'value' => 2],
            ]],
            'edits' => ['disposition' => 'remove', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
        ]]];
        $file = TrackRecipes::file([['audio', 'eng'], ['text', 'eng', 'A'], ['text', 'spa', 'B'], ['text', 'fre', 'C'], ['text', 'ger', 'D']], 'en');

        $first = $recipes->compile($file, $recipe);
        self::assertTrue(TrackEditSecondRun::changesFile($first), 'the first run removes the subtitles after the second');
        $after = TrackEditSecondRun::fileAfter($file, $first);
        self::assertSame(['eng A', 'spa B'], TrackRecipes::kept($recipes->compile($after, $recipe), StreamKind::Text));
        self::assertFalse(TrackEditSecondRun::changesFile($recipes->compile($after, $recipe)), 'the second run finds nothing to change');
    }

    /**
     * A rule that removes the second subtitle track takes another track at each run until one
     * subtitle track is left, so it settles only then. Its second plan still removes a track, so a
     * schedule changes the file once, and the plain runs remove a track at each of three runs.
     */
    public function testARuleThatRemovesTheSecondSubtitleTrackStillChangesTheFileAtTheSecondRun(): void
    {
        $recipes = new TrackRecipes();
        $recipe = ['version' => 2, 'custom_rules' => [[
            'id' => '0badc0de-0000-4000-8000-000000000005', 'enabled' => true, 'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'text'],
                ['kind' => 'condition', 'field' => 'stream_kind_order', 'operator' => 'equals', 'value' => 1],
            ]],
            'edits' => ['disposition' => 'remove', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
        ]]];
        $file = TrackRecipes::file([['audio', 'eng'], ['text', 'eng', 'A'], ['text', 'spa', 'B'], ['text', 'fre', 'C'], ['text', 'ger', 'D']], 'en');

        $removed = [];
        for ($run = 0; $run < 4; $run++) {
            $plan = $recipes->compile($file, $recipe);
            $removed[] = TrackEditSecondRun::changesFile($plan);
            $file = TrackEditSecondRun::fileAfter($file, $plan);
        }

        self::assertSame([true, true, true, false], $removed, 'the plain runs remove a track at each of three runs');
        self::assertSame(['eng A'], TrackRecipes::kept($recipes->compile($file, $recipe), StreamKind::Text));
    }

    public function testAPlanThatChangesNothingLeavesTheSameKey(): void
    {
        $recipes = new TrackRecipes();
        $file = self::file();
        $preview = $recipes->compile($file, ['version' => 2, 'custom_rules' => []]);

        self::assertFalse(TrackEditSecondRun::changesFile($preview));
        self::assertSame(TrackEditSecondRun::stateKey($file), TrackEditSecondRun::stateKey(TrackEditSecondRun::fileAfter($file, $preview)));
    }

    public function testTheKeyTellsTitlesFlagsAndOrderApart(): void
    {
        $base = TrackEditSecondRun::stateKey(TrackRecipes::file([['audio', 'eng', 'A', ['default']], ['audio', 'spa', 'B']]));

        self::assertSame($base, TrackEditSecondRun::stateKey(TrackRecipes::file([['audio', 'eng', 'A', ['default']], ['audio', 'spa', 'B']])), 'the same tracks give the same key');
        self::assertNotSame($base, TrackEditSecondRun::stateKey(TrackRecipes::file([['audio', 'eng', 'A', ['default']], ['audio', 'spa', 'Bx']])), 'a title');
        self::assertNotSame($base, TrackEditSecondRun::stateKey(TrackRecipes::file([['audio', 'eng', 'A'], ['audio', 'spa', 'B', ['default']]])), 'a flag');
        self::assertNotSame($base, TrackEditSecondRun::stateKey(TrackRecipes::file([['audio', 'spa', 'B'], ['audio', 'eng', 'A', ['default']]])), 'the order');
        self::assertNotSame($base, TrackEditSecondRun::stateKey(TrackRecipes::file([['audio', 'eng', 'A', ['default']], ['audio', 'spa', 'B']], 'en')), 'the original language');
    }

    /** The guest's video: two audio tracks and two subtitles, the first of each the default. */
    private static function file(): TrackFileSnapshot
    {
        return TrackRecipes::file([
            ['audio', 'eng', 'Audio eng 300 Hz', ['default', 'enabled']],
            ['audio', 'spa', 'Audio spa 500 Hz', ['enabled']],
            ['text', 'eng', 'Sub eng', ['default', 'enabled']],
            ['text', 'spa', 'Sub spa', ['enabled']],
        ], 'en');
    }
}
