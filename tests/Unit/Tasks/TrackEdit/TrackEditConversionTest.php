<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskLaunchOptions;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\User\Convert\EditTracks;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\TrackEditConversionFactory;

/** Which files a run of Edit Tracks may convert to MKV, and which extensions it takes to reach them. */
final class TrackEditConversionTest extends TestCase
{
    /**
     * Audio, subtitles, disc images, and the video formats mkvmerge cannot read are never converted,
     * and nothing is while the option is off.
     */
    #[TestWith(['/m/Film.mov', true])]
    #[TestWith(['/m/Film.AVI', true])]
    #[TestWith(['/m/Film.webm', true])]
    #[TestWith(['/m/Film.mp4', true])]
    #[TestWith(['/m/Film.WMV', false])]
    #[TestWith(['/m/Film.asf', false])]
    #[TestWith(['/m/Film.dv', false])]
    #[TestWith(['/m/Song.mp3', false])]
    #[TestWith(['/m/Song.flac', false])]
    #[TestWith(['/m/Song.mka', false])]
    #[TestWith(['/m/Film.en.srt', false])]
    #[TestWith(['/m/Film.iso', false])]
    public function testOnlyAVideoIsTakenAndOnlyWithTheOptionOn(string $path, bool $taken): void
    {
        $conversion = TrackEditConversionFactory::create();

        self::assertSame($taken, $conversion->takes([TrackEditConversion::OPTION => true], $path));
        self::assertFalse($conversion->takes([], $path), 'the option is off by default');
        self::assertFalse($conversion->takes([TrackEditConversion::OPTION => false], $path));
    }

    /**
     * The task's own list grows by the video extensions, in whatever order and spelling a schedule
     * saved it, and a list a person changed stays.
     *
     * @param list<string> $listed
     */
    #[TestWith([['mkv', 'mp4', 'm4v', 'mov'], true])]
    #[TestWith([['.M4V', 'mkv', 'MOV', 'mp4', 'mp4'], true])]
    #[TestWith([['mkv', 'mp4', 'm4v'], false])]
    #[TestWith([['mkv', 'mp4'], false])]
    #[TestWith([['mkv', 'mp4', 'm4v', 'mp3'], false])]
    #[TestWith([['mkv'], false])]
    public function testTheTasksOwnExtensionsGrowAndAnotherListStays(array $listed, bool $grows): void
    {
        $conversion = TrackEditConversionFactory::create();
        $taken = $conversion->extensions($listed);

        self::assertSame($grows, in_array('avi', $taken, true));
        self::assertSame($grows, $conversion->takes([TrackEditConversion::OPTION => true, 'include_extensions' => $listed], '/m/Film.avi'));
        self::assertNotContains('flac', $taken);
        if (!$grows) {
            self::assertSame($listed, $taken);
        }
    }

    /** A person who listed AVI by hand has it converted, and one who cleared the list takes every video. */
    public function testAListWithTheVideoInItTakesIt(): void
    {
        $conversion = TrackEditConversionFactory::create();

        self::assertTrue($conversion->takes([TrackEditConversion::OPTION => true, 'include_extensions' => ['avi']], '/m/Film.avi'));
        self::assertFalse($conversion->takes([TrackEditConversion::OPTION => true, 'include_extensions' => ['avi']], '/m/Film.mov'));
        self::assertTrue($conversion->takes([TrackEditConversion::OPTION => true, 'include_extensions' => []], '/m/Film.mov'));
    }

    /** A schedule and a trigger have no options but their presets', so one preset that converts decides, and a launch's own value wins. */
    public function testAPresetTurnsTheConversionOnForItsRun(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(EditTracks::class));
        self::assertNotNull($definition);
        $preset = static fn(int $id, bool $converts): TaskPreset => new TaskPreset($id, 'P' . $id, TaskKeys::of(EditTracks::class), null, ['track_recipe' => ['version' => 2], TrackEditConversion::OPTION => $converts], '', '', null, null);

        self::assertFalse(TrackEditConversion::isOn(TaskLaunchOptions::resolve($definition, [$preset(1, false)])->options));
        self::assertTrue(TrackEditConversion::isOn(TaskLaunchOptions::resolve($definition, [$preset(1, false), $preset(2, true)])->options));
        self::assertFalse(TrackEditConversion::isOn(TaskLaunchOptions::resolve($definition, [$preset(1, true)], [TrackEditConversion::OPTION => false])->options));
    }
}
