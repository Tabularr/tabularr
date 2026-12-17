<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\MediaProcessing\Pipeline\Models\AddedAudioTrack;
use App\MediaProcessing\Pipeline\Processors\FfmpegProcessor;
use PHPUnit\Framework\TestCase;

/**
 * The FFmpeg arguments that add audio tracks copy every stream of the file in its own order and
 * put each new track after the file's own audio tracks, with none of its source's metadata, so a
 * new AAC track never carries the title "DTS-HD MA 5.1" or the Default flag of the track it was
 * made from.
 */
final class AddedAudioArgumentsTest extends TestCase
{
    public function testANewTrackComesAfterTheFilesOwnAudioWithOnlyWhatItIsGiven(): void
    {
        self::assertSame([
            '-map', '0:v?', '-map', '0:a?', '-map', '0:a:1',
            '-map', '0:s?', '-map', '0:d?', '-map', '0:t?', '-c', 'copy',
            '-c:a:2', 'aac', '-b:a:2', '192k', '-ac:a:2', '2',
            '-metadata:s:a:2', 'language=eng', '-metadata:s:a:2', 'title=',
            '-metadata:s:a:2', 'BPS=', '-metadata:s:a:2', 'DURATION=', '-metadata:s:a:2', 'NUMBER_OF_FRAMES=',
            '-metadata:s:a:2', 'NUMBER_OF_BYTES=', '-metadata:s:a:2', '_STATISTICS_TAGS=',
            '-metadata:s:a:2', '_STATISTICS_WRITING_APP=', '-metadata:s:a:2', '_STATISTICS_WRITING_DATE_UTC=',
            '-disposition:a:2', '0',
            '-max_muxing_queue_size', '9999',
        ], FfmpegProcessor::addedAudioArguments(2, [new AddedAudioTrack(1, 'aac', 2, 192, 'eng')]));
    }

    /**
     * A stream metadata map of its own stops FFmpeg copying the metadata of every other stream, which
     * on lab guest 1392 took the language and the title off each audio and subtitle track the file
     * already had, so the new track's own tags are said one by one instead.
     */
    public function testNoMetadataMapTakesTheTagsOffTheOtherTracks(): void
    {
        $arguments = FfmpegProcessor::addedAudioArguments(2, [new AddedAudioTrack(1, 'aac', 2, 192, 'eng')]);

        self::assertSame([], array_values(array_filter($arguments, static fn(string $argument): bool => str_starts_with($argument, '-map_metadata'))));
    }

    public function testAFilterARateAndATitleAreWrittenAndADefaultTrackTakesTheDefaultFromTheOthers(): void
    {
        $arguments = FfmpegProcessor::addedAudioArguments(2, [
            new AddedAudioTrack(0, 'ac3', 6, 640, 'deu', 'AC3 5.1', 'dialoguenhance', 48000, true),
        ]);

        self::assertSame(
            ['-disposition:a:0', '-default', '-disposition:a:1', '-default'],
            array_slice($arguments, array_search('copy', $arguments, true) + 1, 4),
            'no track of the file stays a Default track beside the new one',
        );
        foreach ([['-filter:a:2', 'dialoguenhance'], ['-ar:a:2', '48000'], ['-metadata:s:a:2', 'title=AC3 5.1'], ['-disposition:a:2', 'default']] as [$option, $value]) {
            $at = array_search($value, $arguments, true);
            self::assertIsInt($at, $value);
            self::assertSame($option, $arguments[$at - 1]);
        }
    }

    public function testATrackWithNoLanguageIsUndetermined(): void
    {
        self::assertContains('language=und', FfmpegProcessor::addedAudioArguments(1, [new AddedAudioTrack(0, 'aac', 2, 192, '')]));
    }

    public function testTwoNewTracksTakeTheNextTwoPlaces(): void
    {
        $arguments = FfmpegProcessor::addedAudioArguments(1, [new AddedAudioTrack(0, 'aac', 2, 192, 'eng'), new AddedAudioTrack(0, 'ac3', 6, 640, 'eng')]);

        self::assertContains('-c:a:1', $arguments);
        self::assertContains('-c:a:2', $arguments);
        self::assertSame('ac3', $arguments[array_search('-c:a:2', $arguments, true) + 1]);
    }
}
