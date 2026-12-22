<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Formats;

use App\MediaProcessing\Formats\VideoContainers;
use App\Tasks\Contracts\Task;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\User\Audio\RemoveAudioTracks;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Convert\RemoveImageTracks;
use App\Tasks\User\Subtitles\AddBlankForcedSubtitleTracks;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Tasks\User\Subtitles\RemoveSubtitleTracks;
use App\Web\Services\SubtitleManager\SubtitleActionRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The lists of {@see VideoContainers} and the text a person reads about them agree, so a refusal
 * names exactly the containers its feature takes.
 */
final class VideoContainersTest extends TestCase
{
    public function testHasReadsAnExtensionInAnySpelling(): void
    {
        self::assertTrue(VideoContainers::has(VideoContainers::EDIT_TRACKS, '.MKV'));
        self::assertTrue(VideoContainers::has(VideoContainers::REWRITE_TRACKS, 'mov'));
        self::assertTrue(VideoContainers::has(VideoContainers::EDIT_TRACKS, 'MOV'));
        self::assertFalse(VideoContainers::has(VideoContainers::EMBED_INTO, 'mov'));
        self::assertFalse(VideoContainers::has(VideoContainers::PREVIEW, ''));
    }

    public function testEachRefusalNamesItsList(): void
    {
        self::assertSame('MKV, MP4, M4V, and MOV', VideoContainers::named(VideoContainers::EDIT_TRACKS));
        self::assertStringContainsString(VideoContainers::named(VideoContainers::EDIT_TRACKS), SubtitleApplyGates::TRACK_EDIT_CONTAINER);
        self::assertStringContainsString(str_replace(', and ', ', or ', VideoContainers::named(VideoContainers::REWRITE_TRACKS)), SubtitleActionRules::CONTAINER_NOT_REWRITABLE);
        self::assertStringContainsString(str_replace(' and ', ' or ', VideoContainers::named(VideoContainers::EMBED_INTO)), SubtitleActionRules::EMBED_CONTAINER);
    }

    /**
     * Each task that names the containers it takes in its description names its list, so the Run Task
     * picker never tells a person a container the task refuses, or leaves out one it takes.
     *
     * @return iterable<string, array{class-string, list<string>}>
     */
    public static function describedTasks(): iterable
    {
        yield 'Edit Tracks' => [EditTracks::class, VideoContainers::EDIT_TRACKS];
        yield 'Remove Audio Tracks' => [RemoveAudioTracks::class, VideoContainers::REWRITE_TRACKS];
        yield 'Remove Audio in Other Languages' => [RemoveNonEnglishAudio::class, VideoContainers::REWRITE_TRACKS];
        yield 'Remove Image Tracks' => [RemoveImageTracks::class, VideoContainers::REWRITE_TRACKS];
        yield 'Remove Subtitles in Other Languages' => [RemoveNonEnglishSubtitles::class, VideoContainers::REWRITE_TRACKS];
        yield 'Remove Subtitle Tracks' => [RemoveSubtitleTracks::class, VideoContainers::REWRITE_TRACKS];
        yield 'Add Blank Forced Subtitle Tracks' => [AddBlankForcedSubtitleTracks::class, VideoContainers::BLANK_FORCED_INTO];
    }

    /**
     * @param class-string $task
     * @param list<string> $containers
     */
    #[DataProvider('describedTasks')]
    public function testEachTaskDescriptionNamesItsList(string $task, array $containers): void
    {
        $attributes = (new ReflectionClass($task))->getAttributes(Task::class);
        self::assertCount(1, $attributes);
        $description = $attributes[0]->newInstance()->description;

        self::assertStringContainsString(VideoContainers::named($containers) . ' files', $description);
    }

    /**
     * Embed Subtitles takes an M4V, checked with FFmpeg and read back with MediaInfo on a lab guest. A
     * MOV stays out of Embed Subtitles, because FFmpeg warns that QuickTime may not play a MOV with an
     * embedded subtitle. Edit Tracks takes a MOV, whose muxer keeps the languages of QuickTime's own
     * table and none of four flags, which MovTrackLimits says, and is one of the MP4 family.
     */
    public function testEmbedTakesAnM4vAndEditTracksTakesAMov(): void
    {
        self::assertTrue(VideoContainers::has(VideoContainers::EMBED_INTO, 'm4v'));
        self::assertFalse(VideoContainers::has(VideoContainers::EMBED_INTO, 'mov'));
        self::assertTrue(VideoContainers::has(VideoContainers::EDIT_TRACKS, 'mov'));
        self::assertSame(['mp4', 'm4v', 'mov'], VideoContainers::editedByFfmpeg());
        self::assertSame([], array_diff(VideoContainers::QUICKTIME_LANGUAGES, VideoContainers::MP4_FAMILY), 'A container that keeps QuickTime\'s languages is one of the MP4 family.');
        self::assertSame([], array_diff(VideoContainers::EDIT_TRACKS, ['mkv', ...VideoContainers::MP4_FAMILY]), 'Edit Tracks writes a container mkvpropedit or the MP4 family muxers write.');
        self::assertSame([], array_diff(VideoContainers::EMBED_INTO, ['mkv', ...VideoContainers::MP4_FAMILY]), 'Embed Subtitles writes a container mkvmerge or the MP4 family muxers write.');
    }

    /** The browser's Edit Tracks reads the containers it writes with ffmpeg from the page, and the JavaScript tests run on them. */
    public function testTheBrowserReadsTheContainersEditedByFfmpegFromThePage(): void
    {
        $root = dirname(__DIR__, 4);
        $fixture = (string) file_get_contents($root . '/tests/Fixtures/edited-by-ffmpeg.json');
        self::assertSame(VideoContainers::editedByFfmpeg(), json_decode($fixture, true));
        self::assertStringContainsString('VideoContainers::editedByFfmpeg()', (string) file_get_contents($root . '/src/Web/Views/layout.php'));
        foreach (['track-editor.js', 'track-editor-modified.js'] as $module) {
            $source = (string) file_get_contents($root . '/web/assets/js/app/' . $module);
            self::assertStringContainsString('appState.editedByFfmpeg', $source, $module);
            self::assertSame(0, preg_match('/\["mp4", "m4v"/', $source), $module . ' lists the MP4 family itself.');
        }
    }

    /** Each list holds only what a feature checked on the tools does, and never two of one container. */
    public function testEachListIsDistinctAndLowercase(): void
    {
        foreach ([VideoContainers::EDIT_TRACKS, VideoContainers::REWRITE_TRACKS, VideoContainers::EMBED_INTO, VideoContainers::BLANK_FORCED_INTO, VideoContainers::EXTRACT_FROM, VideoContainers::PREVIEW, VideoContainers::MP4_FAMILY, VideoContainers::MATROSKA_FAMILY] as $list) {
            self::assertSame(array_values(array_unique($list)), $list);
            self::assertSame(array_map(strtolower(...), $list), $list);
        }
        self::assertSame([], array_diff(VideoContainers::EDIT_TRACKS, VideoContainers::REWRITE_TRACKS), 'A container whose tracks can be edited can be rewritten.');
    }
}
