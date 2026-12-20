<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Triggers;

use App\Core\Utils\NameMark;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackSelection\TrackTaskOption;
use App\Tasks\Triggers\TriggerTaskRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A trigger of a task that no longer exists says so on its row and when a request arrives,
 * rather than failing at the launch, and a trigger of a task that runs says nothing.
 *
 * A trigger also refuses the presets that pick a track by its position alone, because another
 * app calls a trigger again for the same video, at an upgrade, a rename, or each subtitle
 * Bazarr saves, and each call would remove the track that moved into the position. The proof,
 * three calls that took three audio tracks from one video, is in the private notes,
 * verify/fable-files-and-tasks-2026-12-01.
 */
final class TriggerTaskRefusalTest extends TestCase
{
    public function testATriggerOfARemovedTaskSaysTheTaskIsGoneAndStaysOff(): void
    {
        self::assertSame(
            'Find Multiple Audio Tracks is no longer a task. The trigger stays off, and you can change its task or delete it.',
            TriggerTaskRefusal::forTask(new TaskRegistry(), '8b06341c'),
        );
    }

    public function testATriggerOfATaskThatRunsHasNoReason(): void
    {
        self::assertSame('', TriggerTaskRefusal::forTask(new TaskRegistry(), 'f85b4440'));
    }

    public function testAKeyNoTaskEverHadIsLeftToTheLaunch(): void
    {
        self::assertSame('', TriggerTaskRefusal::forTask(new TaskRegistry(), 'ffffffff'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function presetsThatPickATrackByPositionAlone(): iterable
    {
        yield 'Remove Audio Tracks by position alone' => ['57ce6efd', [TrackTaskOption::POSITIONS => ['2']], NameMark::fromStars('*Remove Audio Tracks* cannot be started by a trigger with *Audio Positions to Remove* as its only rule, because another app calls a trigger again for the same video, and each call removes the audio track that moved into that position.')];
        yield 'Remove Subtitle Tracks by position alone' => ['8ee24614', [TrackTaskOption::POSITIONS => ['last']], NameMark::fromStars('*Remove Subtitle Tracks* cannot be started by a trigger with *Subtitle Positions to Remove* as its only rule, because another app calls a trigger again for the same video, and each call removes the subtitle track that moved into that position.')];
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function presetsThatConvertTheSameVideoAtEachCall(): iterable
    {
        yield 'Convert to MKV over MKV files' => ['4c0462e8', ['include_extensions' => ['@video', '.MKV']], 'Convert to MKV cannot be started by a trigger with mkv in Required Extensions, because another app calls a trigger again for the same video, and each call converts the MKV file to MKV again and puts the file it replaces in the trash.'];
        yield 'Convert to MP4 over MP4 files' => ['e40c0c9c', ['include_extensions' => ['mp4']], 'Convert to MP4 cannot be started by a trigger with mp4 in Required Extensions, because another app calls a trigger again for the same video, and each call converts the MP4 file to MP4 again and puts the file it replaces in the trash.'];
    }

    /**
     * Sonarr and Radarr call a trigger at an import, an upgrade, and a rename of one video, and a
     * conversion of a file into its own container writes the same tracks into a new file at each
     * call and puts a whole copy of the video in the trash, so a trigger refuses it as a schedule does.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('presetsThatConvertTheSameVideoAtEachCall')]
    public function testATriggerRefusesAConversionOfAFileIntoItsOwnContainer(string $taskKey, array $options, string $refusal): void
    {
        self::assertTrue(TriggerTaskRefusal::guardsOptions($this->definition($taskKey)));
        self::assertSame($refusal, TriggerTaskRefusal::ofOptions($this->definition($taskKey), [$this->preset($taskKey, $options)]));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function presetsThatAddToTheVideoAtEachCall(): iterable
    {
        yield 'Add Blank Forced Subtitle Tracks over a forced track' => ['e14e526a', ['skip_existing_forced' => false], NameMark::fromStars('*Add Blank Forced Subtitle Tracks* cannot be started by a trigger with *Skip Already Forced Files* off, because another app calls a trigger again for the same video, and each call adds another blank forced track to it.')];
        yield 'Embed Subtitles keeping the files' => ['22da6dcb', ['keep_subtitle_files' => true], 'Embed Subtitles cannot be started by a trigger with Keep Embedded Subtitle Files on, unless Keep Existing Subtitle Tracks and Convert Video to MKV are on too, because another app calls a trigger again for the same video, and each call embeds the kept subtitle files in it again.'];
        yield 'Embed Subtitles keeping the files and replacing the tracks' => ['22da6dcb', ['keep_subtitle_files' => true, 'keep_existing_subtitles' => false, 'convert_to_mkv' => true], 'Embed Subtitles cannot be started by a trigger with Keep Embedded Subtitle Files on, unless Keep Existing Subtitle Tracks and Convert Video to MKV are on too, because another app calls a trigger again for the same video, and each call embeds the kept subtitle files in it again.'];
    }

    /**
     * Sonarr, Radarr, and Bazarr call a trigger again for the same video, so an option that adds
     * the same thing to the video at each run is refused on a trigger as it is on a schedule.
     *
     * @param array<string, mixed> $options
     */
    #[DataProvider('presetsThatAddToTheVideoAtEachCall')]
    public function testATriggerRefusesAPresetThatAddsTheSameThingAtEachCall(string $taskKey, array $options, string $refusal): void
    {
        self::assertTrue(TriggerTaskRefusal::guardsOptions($this->definition($taskKey)));
        self::assertSame($refusal, TriggerTaskRefusal::ofOptions($this->definition($taskKey), [$this->preset($taskKey, $options)]));
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('presetsThatPickATrackByPositionAlone')]
    public function testATriggerRefusesAPresetThatPicksATrackByItsPositionAlone(string $taskKey, array $options, string $refusal): void
    {
        self::assertSame($refusal, TriggerTaskRefusal::ofOptions($this->definition($taskKey), [$this->preset($taskKey, $options)]));
    }

    /**
     * The preset of the lab proof on guest 694, where three Sonarr calls removed Spanish, then
     * English, then French, because each run marked the first track left as the default and
     * the next call removed the track marked Default. A trigger allows it, because the launch of
     * a call looks one run ahead, so the first call marks the first track and the next calls skip
     * the video, which TrackEditRepeatGuardTest holds for every such preset.
     */
    public function testATriggerAllowsARuleThatRemovesTheTrackMarkedDefaultWhileThePresetMovesTheMark(): void
    {
        $recipe = ['version' => 2, 'audio' => ['default' => ['mode' => 'position', 'position' => 1]], 'custom_rules' => [[
            'id' => '5b0c7a1e-2f3d-4c6b-9a8e-1d2c3b4a5f60',
            'enabled' => true,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [
                ['kind' => 'condition', 'field' => 'stream_kind', 'operator' => 'equals', 'value' => 'audio'],
                ['kind' => 'condition', 'field' => 'default', 'operator' => 'is_true', 'value' => null],
            ]],
            'edits' => ['disposition' => 'remove', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
        ]]];

        self::assertSame('', TriggerTaskRefusal::ofOptions($this->definition('c89a360c'), [$this->preset('c89a360c', ['track_recipe' => $recipe])]));
    }

    /**
     * A rule that removes a track by its position is allowed in any preset of a chain, because a
     * call that would change the video again at every call changes it once and the next call skips
     * it, which TrackEditLaunchPlannerTest holds.
     */
    public function testThePositionRuleInTheSecondPresetOfAChainIsAllowed(): void
    {
        $presets = [
            $this->preset('c89a360c', ['track_recipe' => ['version' => 2, 'custom_rules' => []]]),
            $this->preset('c89a360c', ['track_recipe' => self::recipeRemovingByPosition()]),
        ];

        self::assertSame('', TriggerTaskRefusal::ofOptions($this->definition('c89a360c'), $presets));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function presetsATriggerMayRun(): iterable
    {
        yield 'Remove Audio Tracks by position and language' => ['57ce6efd', [TrackTaskOption::POSITIONS => ['2'], 'languages_to_remove' => ['fr']]];
        yield 'Remove Audio Tracks by language' => ['57ce6efd', ['languages_to_keep' => ['en']]];
        yield 'Remove Subtitle Tracks by format' => ['8ee24614', ['formats_to_remove' => ['pgs']]];
        yield 'Edit Tracks with no custom rule' => ['c89a360c', ['track_recipe' => ['version' => 2, 'custom_rules' => []]]];
        yield 'Edit Tracks with a rule that removes by position' => ['c89a360c', ['track_recipe' => self::recipeRemovingByPosition()]];
        yield 'a task that refuses no option' => ['f85b4440', []];
        yield 'Add Blank Forced Subtitle Tracks skipping forced files' => ['e14e526a', ['skip_existing_forced' => true]];
        yield 'Embed Subtitles moving the files to the trash' => ['22da6dcb', ['keep_subtitle_files' => false]];
        yield 'Embed Subtitles keeping files and tracks into MKV' => ['22da6dcb', ['keep_subtitle_files' => true, 'keep_existing_subtitles' => true, 'convert_to_mkv' => true]];
        // These two only write their own files again at a second call and leave the video as it
        // is, so a trigger runs them, though a schedule refuses the same options.
        yield 'Extract Subtitles replacing its files' => ['df956d14', ['overwrite_existing' => true]];
        yield 'Write Artwork Files replacing its files' => ['bb911f39', ['existing_files' => 'replace']];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('presetsATriggerMayRun')]
    public function testATriggerRunsEveryOtherPreset(string $taskKey, array $options): void
    {
        self::assertSame('', TriggerTaskRefusal::ofOptions($this->definition($taskKey), [$this->preset($taskKey, $options)]));
    }

    private function definition(string $taskKey): TaskDefinition
    {
        $definition = (new TaskRegistry())->get($taskKey);
        self::assertNotNull($definition, $taskKey);

        return $definition;
    }

    /** @return array<string, mixed> A recipe whose one custom rule removes the second track of its type. */
    private static function recipeRemovingByPosition(): array
    {
        return ['version' => 2, 'custom_rules' => [[
            'id' => '6f1c2b9e-3d4a-4b5c-8d6e-7f8091a2b3c4',
            'enabled' => true,
            'timing' => 'before',
            'match' => ['kind' => 'group', 'combinator' => 'all', 'negated' => false, 'children' => [['kind' => 'condition', 'field' => 'stream_kind_order', 'operator' => 'equals', 'value' => 1]]],
            'edits' => ['disposition' => 'remove', 'language' => ['operation' => 'leave'], 'base_title' => ['operation' => 'leave'], 'title_transforms' => [], 'flags' => []],
        ]]];
    }

    /** @param array<string, mixed> $options */
    private function preset(string $taskKey, array $options): TaskPreset
    {
        return new TaskPreset(1, 'On import', $taskKey, null, $options, '2026-12-01 00:00:00', '2026-12-01 00:00:00', null, null);
    }
}
