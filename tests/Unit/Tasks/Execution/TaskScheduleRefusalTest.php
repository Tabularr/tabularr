<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Utils\NameMark;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskScheduleRefusal;
use App\Tasks\TrackSelection\TrackTaskOption;
use App\Tasks\Triggers\TriggerTaskRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A schedule refuses the one option of a task that makes each run change the same files again,
 * and allows the task under its defaults and under every other option of that kind.
 *
 * Each case is a preset a person can save in Run Task. The evidence for each one, such as the
 * next audio track moving into a removed track's position, is in the private notes,
 * verify/fix-schedule-tasks-2026-11-28.
 */
final class TaskScheduleRefusalTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function repeatingPresets(): iterable
    {
        yield 'Remove Audio Tracks by position alone' => ['57ce6efd', [TrackTaskOption::POSITIONS => ['2']], NameMark::fromStars('*Remove Audio Tracks* cannot run on a schedule with *Audio Positions to Remove* as its only rule, because the next audio track moves into that position and each run removes another one.')];
        yield 'Remove Subtitle Tracks by position alone' => ['8ee24614', [TrackTaskOption::POSITIONS => ['last']], NameMark::fromStars('*Remove Subtitle Tracks* cannot run on a schedule with *Subtitle Positions to Remove* as its only rule, because the next subtitle track moves into that position and each run removes another one.')];
        yield 'Add Blank Forced Subtitle Tracks over a forced track' => ['e14e526a', ['skip_existing_forced' => false], NameMark::fromStars('*Add Blank Forced Subtitle Tracks* cannot run on a schedule with *Skip Already Forced Files* off, because each run adds another blank forced track to every file.')];
        yield 'Embed Subtitles keeping the files' => ['22da6dcb', ['keep_subtitle_files' => true], NameMark::fromStars('*Embed Subtitles* cannot run on a schedule with *Keep Embedded Subtitle Files* on, unless *Keep Existing Subtitle Tracks* and *Convert Video to MKV* are on too, because each run embeds the kept files again.')];
        yield 'Embed Subtitles keeping the files and replacing the tracks' => ['22da6dcb', ['keep_subtitle_files' => true, 'keep_existing_subtitles' => false, 'convert_to_mkv' => true], NameMark::fromStars('*Embed Subtitles* cannot run on a schedule with *Keep Embedded Subtitle Files* on, unless *Keep Existing Subtitle Tracks* and *Convert Video to MKV* are on too, because each run embeds the kept files again.')];
        yield 'Extract Subtitles replacing its files' => ['df956d14', ['overwrite_existing' => true], NameMark::fromStars('*Extract Subtitles* cannot run on a schedule with *Replace Existing Output Files* on, because each run extracts every subtitle again and moves the last copy to the trash.')];
        yield 'Write Artwork Files replacing its files' => ['bb911f39', ['existing_files' => 'replace'], NameMark::fromStars('*Write Artwork Files* cannot run on a schedule with *Existing Artwork Files* set to *Replace*, because each run writes every image again and moves the last copy to the trash. *Replace When Different* can run on a schedule.')];
        yield 'Convert to MKV over MKV files' => ['4c0462e8', ['include_extensions' => ['@video', '.MKV']], NameMark::fromStars('*Convert to MKV* cannot run on a schedule with mkv in *Required Extensions*, because each run converts every MKV file to MKV again.')];
        yield 'Convert to MP4 over MP4 files' => ['e40c0c9c', ['include_extensions' => ['mp4']], NameMark::fromStars('*Convert to MP4* cannot run on a schedule with mp4 in *Required Extensions*, because each run converts every MP4 file to MP4 again.')];
    }

    /**
     * Each case is an Edit Tracks preset, or a chain of them, with a rule that removes, keeps, or
     * renames a track by its position, or by another value. A schedule allows every one, because a
     * run of a rule that would change the file again at every run changes it once and the next run
     * skips it, which TrackEditLaunchPlannerTest holds.
     *
     * @return iterable<string, array{list<array<string, mixed>>}>
     */
    public static function editTracksChains(): iterable
    {
        $byPosition = self::rule('remove', self::condition('stream_kind_order', 'equals', 1));
        $byLanguage = self::rule('remove', self::condition('language', 'equals', 'fre'));
        yield 'a rule that removes the second audio track' => [[self::recipe([$byPosition])]];
        yield 'a rule that removes a track by its position in the file' => [[self::recipe([self::rule('remove', self::condition('stream_order', 'greater_than', 2))])]];
        yield 'a position inside a group with a language' => [[self::recipe([self::rule('remove', self::condition('language', 'equals', 'fre'), self::condition('stream_kind_order', 'equals', 1))])]];
        yield 'the position rule in the second preset of a chain' => [[self::recipe([$byLanguage]), self::recipe([$byPosition])]];
        yield 'a rule that keeps a track by its position while Tracks to Keep removes others' => [[self::recipe([self::rule('keep', self::condition('stream_kind_order', 'equals', 2))], ['audio' => ['keep' => ['mode' => 'only', 'languages' => ['eng']]]])]];
        yield 'a rule that keeps a track by its position beside a rule that removes by language' => [[self::recipe([self::rule('keep', self::condition('stream_order', 'equals', 3)), $byLanguage])]];
        yield 'a rule that removes a track by its language' => [[self::recipe([$byLanguage])]];
        yield 'a rule that removes commentary tracks by their title' => [[self::recipe([self::rule('remove', self::condition('title', 'contains', 'Commentary'))])]];
        yield 'a rule that keeps a track by its position when nothing removes a track' => [[self::recipe([self::rule('keep', self::condition('stream_kind_order', 'equals', 2))])]];
        yield 'a rule that renames a track by its position' => [[self::recipe([self::rule('leave', self::condition('stream_kind_order', 'equals', 0))])]];
        yield 'a position rule that is turned off' => [[self::recipe([['enabled' => false] + $byPosition])]];
        yield 'no preset' => [[]];
    }

    /**
     * Each case is an Edit Tracks preset whose custom rule reads the Default mark. On lab guest 694
     * a rule that removes the audio track marked Default, beside Default Track set to track number
     * 1, removed one more audio track at each of three runs a person started, and a schedule allows
     * it because its launch looks one run ahead, so the first run marks the track and the next runs
     * skip the file, which TrackEditRepeatGuardTest holds for every such preset.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function defaultMarkRecipes(): iterable
    {
        $removeDefault = self::rule('remove', self::condition('stream_kind', 'equals', 'audio'), self::condition('default', 'is_true', null));
        $marksFirst = ['audio' => ['default' => ['mode' => 'position', 'position' => 1]]];
        yield 'a rule that removes the track marked Default while Default Track marks track number 1' => [self::recipe([$removeDefault], $marksFirst)];
        yield 'a rule that removes the track marked Default while Default Track marks a language' => [self::recipe([$removeDefault], ['audio' => ['default' => ['mode' => 'language', 'language' => 'en']]])];
        yield 'a rule that removes the track marked Default while the subtitles get a Default Track' => [self::recipe([$removeDefault], ['text' => ['default' => ['mode' => 'position', 'position' => 1]]])];
        $setsDefault = ['edits' => ['disposition' => 'leave', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => ['default' => 'on']]]
            + self::rule('leave', self::condition('language', 'equals', 'eng'));
        yield 'a rule that removes the track marked Default beside a rule that marks the English tracks' => [self::recipe([$removeDefault, $setsDefault])];
        $marksFirstAudio = ['edits' => ['disposition' => 'leave', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => ['default' => 'on']]]
            + self::rule('leave', self::condition('stream_kind', 'equals', 'audio'), self::condition('stream_kind_order', 'equals', 0));
        yield 'a rule that removes the track marked Default beside a rule that marks the first audio track' => [self::recipe([$removeDefault, $marksFirstAudio])];
        yield 'a rule that keeps the track marked Default while Tracks to Keep removes others and Default Track marks a language' => [self::recipe([self::rule('keep', self::condition('default', 'is_true', null))], ['audio' => ['keep' => ['mode' => 'only', 'languages' => ['eng']], 'default' => ['mode' => 'language', 'language' => 'en']]])];
        yield 'a rule that removes the track marked Default while Default Track is None' => [self::recipe([$removeDefault], ['audio' => ['default' => ['mode' => 'none']]])];
        yield 'a rule that removes the track marked Default when nothing moves the mark' => [self::recipe([$removeDefault])];
        yield 'a rule that removes the track marked Default when Default Track is Leave' => [self::recipe([$removeDefault], ['audio' => ['default' => ['mode' => 'leave']]])];
        yield 'a rule that renames the track marked Default while Default Track marks track number 1' => [self::recipe([self::rule('leave', self::condition('default', 'is_true', null))], $marksFirst)];
        yield 'a rule that removes forced subtitles while Default Track marks track number 1' => [self::recipe([self::rule('remove', self::condition('forced', 'is_true', null))], $marksFirst)];
    }

    /** @param array<string, mixed> $recipe */
    #[DataProvider('defaultMarkRecipes')]
    public function testEditTracksAllowsARuleThatFollowsADefaultMarkThePresetMoves(array $recipe): void
    {
        $presets = [$this->preset('c89a360c', ['track_recipe' => $recipe])];

        self::assertNull(TaskScheduleRefusal::of($this->definition('c89a360c'), $presets));
        self::assertSame('', TriggerTaskRefusal::ofOptions($this->definition('c89a360c'), $presets), 'a trigger allows it too');
    }

    /** @param list<array<string, mixed>> $recipes */
    #[DataProvider('editTracksChains')]
    public function testEditTracksAllowsARuleThatRemovesOrKeepsATrackByItsPosition(array $recipes): void
    {
        $presets = array_map(fn(array $recipe): TaskPreset => $this->preset('c89a360c', ['track_recipe' => $recipe]), $recipes);

        self::assertNull(TaskScheduleRefusal::of($this->definition('c89a360c'), $presets));
        self::assertSame('', TriggerTaskRefusal::ofOptions($this->definition('c89a360c'), $presets), 'a trigger allows it too');
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('repeatingPresets')]
    public function testAPresetThatRepeatsItsChangeIsRefused(string $taskKey, array $options, string $refusal): void
    {
        self::assertSame($refusal, TaskScheduleRefusal::of($this->definition($taskKey), [$this->preset($taskKey, $options)]));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function safePresets(): iterable
    {
        yield 'Remove Audio Tracks by position and language' => ['57ce6efd', [TrackTaskOption::POSITIONS => ['2'], 'languages_to_remove' => ['fr']]];
        yield 'Remove Audio Tracks by language' => ['57ce6efd', ['languages_to_keep' => ['en']]];
        yield 'Remove Subtitle Tracks by format' => ['8ee24614', ['formats_to_remove' => ['pgs']]];
        yield 'Add Blank Forced Subtitle Tracks as it ships' => ['e14e526a', []];
        yield 'Embed Subtitles as it ships' => ['22da6dcb', []];
        yield 'Embed Subtitles keeping files and tracks into MKV' => ['22da6dcb', ['keep_subtitle_files' => true, 'keep_existing_subtitles' => true, 'convert_to_mkv' => true]];
        yield 'Extract Subtitles as it ships' => ['df956d14', []];
        yield 'Write Artwork Files replacing a different image' => ['bb911f39', ['existing_files' => 'different']];
        yield 'Convert to MKV as it ships' => ['4c0462e8', []];
        yield 'Convert to MP4 over MKV files' => ['e40c0c9c', ['include_extensions' => ['mkv', 'avi']]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('safePresets')]
    public function testAPresetThatLeavesChangedFilesAloneIsAllowed(string $taskKey, array $options): void
    {
        self::assertNull(TaskScheduleRefusal::of($this->definition($taskKey), [$this->preset($taskKey, $options)]));
    }

    /**
     * A schedule holds options of its own beside its preset, which a settings import writes and
     * the launch reads over the preset, so the guard reads them over the preset too.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('repeatingPresets')]
    public function testAnOptionTheScheduleItselfHoldsIsRefusedAsAPresetOfItIs(string $taskKey, array $options, string $refusal): void
    {
        self::assertSame($refusal, TaskScheduleRefusal::ofOptions($this->definition($taskKey), [], $options));
    }

    public function testAnOptionOfTheScheduleIsReadOverItsPreset(): void
    {
        $definition = $this->definition('df956d14');

        self::assertNotNull(TaskScheduleRefusal::ofOptions($definition, [$this->preset('df956d14', ['overwrite_existing' => false])], ['overwrite_existing' => true]));
        self::assertNull(TaskScheduleRefusal::ofOptions($definition, [$this->preset('df956d14', ['overwrite_existing' => true])], ['overwrite_existing' => false]));
    }

    /**
     * The own options left out are the ones the task refuses, whichever the schedule lists
     * first, and every refused case of the table above runs once they are left out. Nothing is
     * left out when the options run, or when the preset alone is refused, because leaving the
     * schedule's own options out would not make it run.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('repeatingPresets')]
    public function testTheOwnOptionsToLeaveOutAreTheRefusedOnes(string $taskKey, array $options, string $refusal): void
    {
        $definition = $this->definition($taskKey);
        $own = ['made_up_first' => true, ...$options];

        $leaveOut = TaskScheduleRefusal::ownOptionsToLeaveOut($definition, [], $own);

        self::assertNotContains('made_up_first', $leaveOut, 'An option the task does not refuse stays.');
        self::assertNull(TaskScheduleRefusal::ofOptions($definition, [], array_diff_key($own, array_flip($leaveOut))), $refusal);
        self::assertSame([], TaskScheduleRefusal::ownOptionsToLeaveOut($definition, [$this->preset($taskKey, $options)], $own), 'The preset alone is refused.');
    }

    public function testNoOwnOptionIsLeftOutWhenTheScheduleRuns(): void
    {
        self::assertSame([], TaskScheduleRefusal::ownOptionsToLeaveOut($this->definition('df956d14'), [], ['track_numbers' => true, 'overwrite_existing' => false]));
        self::assertSame(['overwrite_existing'], TaskScheduleRefusal::ownOptionsToLeaveOut($this->definition('df956d14'), [], ['track_numbers' => true, 'overwrite_existing' => true]));
    }

    public function testATaskThatCannotBeScheduledIsRefusedWhateverItsPreset(): void
    {
        self::assertSame(
            'Remux cannot run on a schedule, because it does the same work on every file at each run, so each run would change the files the last run already changed.',
            TaskScheduleRefusal::of($this->definition('48523bc2'), []),
        );
    }

    public function testATaskWithNoGuardIsAllowedWithNoPreset(): void
    {
        self::assertNull(TaskScheduleRefusal::of($this->definition('0c099b81'), []));
    }

    private function definition(string $taskKey): TaskDefinition
    {
        $definition = (new TaskRegistry())->get($taskKey);
        self::assertNotNull($definition, $taskKey);

        return $definition;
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
     * @param array<string, mixed> ...$conditions
     * @return array<string, mixed>
     */
    private static function rule(string $disposition, array ...$conditions): array
    {
        return [
            'id' => '6f1c2b9e-3d4a-4b5c-8d6e-7f8091a2b3c4',
            'enabled' => true,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => array_values($conditions)],
            'edits' => ['disposition' => $disposition, 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
        ];
    }

    /** @return array<string, mixed> */
    private static function condition(string $field, string $operator, mixed $value): array
    {
        return ['kind' => 'condition', 'field' => $field, 'operator' => $operator, 'value' => $value];
    }

    /** @param array<string, mixed> $options */
    private function preset(string $taskKey, array $options): TaskPreset
    {
        return new TaskPreset(1, 'Nightly', $taskKey, null, $options, '2026-11-28 00:00:00', '2026-11-28 00:00:00', null, null);
    }
}
