<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Joining;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Joining\PartDifference;
use App\MediaProcessing\Joining\PartDifferenceKind;
use App\MediaProcessing\Joining\PartTrack;
use App\MediaProcessing\Joining\PartTrackComparison;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The check names the first track that differs, before mkvmerge runs. */
final class PartTrackComparisonTest extends TestCase
{
    /**
     * @param array<string, mixed> $video Properties of part 2's video track.
     * @param array<string, mixed> $audio Properties of part 2's second audio track.
     * @param array<int, array<string, mixed>> $tracks Codec and type overrides by position.
     */
    #[DataProvider('differences')]
    public function testTheFirstDifferenceIsNamed(array $video, array $audio, array $tracks, ?PartDifference $expected): void
    {
        $first = self::part();
        $second = self::part($video, $audio, $tracks);

        self::assertEquals($expected, PartTrackComparison::difference([1 => $first, 2 => $first, 3 => $second]));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<int, array<string, mixed>>, ?PartDifference}> */
    public static function differences(): iterable
    {
        yield 'the same' => [[], [], [], null];
        yield 'codec' => [[], [], ['2' => ['codec' => 'AC-3']], new PartDifference(PartDifferenceKind::Codec, 3, 'Audio track 2', 'AAC', 'AC-3')];
        yield 'codec id under one codec name' => [[], ['codec_id' => 'A_AAC/MPEG4'], [], new PartDifference(PartDifferenceKind::Codec, 3, 'Audio track 2', 'A_AAC', 'A_AAC/MPEG4')];
        yield 'a codec id only one part states' => [[], ['codec_id' => null], [], null];
        yield 'dimensions' => [['pixel_dimensions' => '1280x720'], [], [], new PartDifference(PartDifferenceKind::Dimensions, 3, 'Video track 1', '1920x1080', '1280x720')];
        yield 'shape' => [['display_dimensions' => '1440x1080'], [], [], new PartDifference(PartDifferenceKind::Dimensions, 3, 'Video track 1', 'shown at 1920x1080', 'shown at 1440x1080')];
        yield 'one shape rounded two ways' => [['display_dimensions' => '1920x1081'], [], [], null];
        yield 'a shape one container does not state' => [['display_dimensions' => null], [], [], null];
        yield 'frame rate' => [['default_duration' => 40000000], [], [], new PartDifference(PartDifferenceKind::FrameRate, 3, 'Video track 1', '23.976', '25')];
        yield '23.976 and 24 are two rates' => [['default_duration' => 41666666], [], [], new PartDifference(PartDifferenceKind::FrameRate, 3, 'Video track 1', '23.976', '24')];
        yield 'one rate rounded two ways' => [['default_duration' => 41708375], [], [], null];
        yield 'a frame rate one container does not state' => [['default_duration' => null], [], [], null];
        yield 'channels' => [[], ['audio_channels' => 6], [], new PartDifference(PartDifferenceKind::Channels, 3, 'Audio track 2', '2', '6')];
        yield 'sample rate' => [[], ['audio_sampling_frequency' => 44100], [], new PartDifference(PartDifferenceKind::SampleRate, 3, 'Audio track 2', '48000', '44100')];
        yield 'the decoder depth of a lossy codec' => [[], ['audio_bits_per_sample' => 16], [], null];
        yield 'type' => [[], [], ['1' => ['type' => 'subtitles']], new PartDifference(PartDifferenceKind::TrackType, 3, 'Track 2', 'audio', 'subtitle')];
    }

    public function testALosslessTrackMustKeepItsDepth(): void
    {
        $first = self::part([], ['audio_bits_per_sample' => 24], ['2' => ['codec' => 'FLAC']]);
        $second = self::part([], ['audio_bits_per_sample' => 16], ['2' => ['codec' => 'FLAC']]);

        self::assertEquals(
            new PartDifference(PartDifferenceKind::BitDepth, 2, 'Audio track 2', '24', '16'),
            PartTrackComparison::difference([1 => $first, 2 => $second]),
        );
    }

    public function testAnotherTrackCountIsTheFirstDifference(): void
    {
        $first = self::part();

        self::assertEquals(
            new PartDifference(PartDifferenceKind::TrackCount, 2, '', '4', '3'),
            PartTrackComparison::difference([1 => $first, 2 => array_slice($first, 0, 3)]),
        );
    }

    /** A label that differs does not stop a join, and each one is named once. */
    public function testLabelsAreNamedAndNeverRefuse(): void
    {
        $first = self::part();
        $second = self::part([], ['language' => 'fre', 'track_name' => 'Stereo', 'default_track' => true, 'forced_track' => true]);

        self::assertNull(PartTrackComparison::difference([1 => $first, 2 => $second, 3 => $second]));
        self::assertSame(
            ['Audio track 2 language', 'Audio track 2 name', 'Audio track 2 default flag', 'Audio track 2 forced flag'],
            PartTrackComparison::labelDifferences([1 => $first, 2 => $second, 3 => $second]),
        );
        self::assertSame([], PartTrackComparison::labelDifferences([1 => $first, 2 => $first]));
    }

    /**
     * Audio and subtitles in another order, or in a language the other part lacks, are named. One
     * language spelled two ways is not.
     *
     * @param list<mixed> $first The language of each track of part 1: video, audio, audio, subtitle.
     * @param list<mixed> $second
     * @param list<string> $expected
     */
    #[DataProvider('languages')]
    public function testTheTracksWhoseLanguageDiffersAreNamed(array $first, array $second, array $expected): void
    {
        $part = static fn(array $languages): array => PartTrack::listFrom(['tracks' => array_map(static fn(string $type, mixed $language): array => [
            'type' => $type, 'codec' => 'x', 'properties' => is_array($language) ? $language : ['language' => $language],
        ], ['video', 'audio', 'audio', 'subtitles'], $languages)]);

        self::assertSame($expected, PartTrackComparison::languageDifferences([1 => $part($first), 2 => $part($first), 3 => $part($second)], new LanguageUtils()));
    }

    /** @return iterable<string, array{list<mixed>, list<mixed>, list<string>}> */
    public static function languages(): iterable
    {
        $own = ['und', 'eng', 'jpn', 'eng'];
        yield 'the same' => [$own, $own, []];
        yield 'another order' => [$own, ['und', 'jpn', 'eng', 'eng'], ['Audio track 1 is English in part 1 and Japanese in part 3', 'Audio track 2 is Japanese in part 1 and English in part 3']];
        yield 'a language the other part lacks' => [$own, ['und', 'eng', 'jpn', 'fre'], ['Subtitle track 1 is English in part 1 and French in part 3']];
        yield 'no language' => [$own, ['und', 'eng', 'und', 'eng'], ['Audio track 2 is Japanese in part 1 and Undetermined in part 3']];
        yield 'a tag that names no one language' => [$own, ['und', 'eng', 'mul', 'eng'], ['Audio track 2 is Japanese in part 1 and Multiple languages in part 3']];
        yield 'one language in two codes' => [$own, ['und', 'en', 'ja', 'en'], []];
        yield 'blank and undetermined' => [['und', '', 'jpn', 'eng'], ['und', 'und', 'jpn', 'eng'], []];
        yield 'another region' => [
            ['und', ['language' => 'por', 'language_ietf' => 'pt-BR'], 'jpn', 'eng'],
            ['und', ['language' => 'por', 'language_ietf' => 'pt-PT'], 'jpn', 'eng'],
            ['Audio track 1 is Portuguese (Brazil) in part 1 and Portuguese in part 3'],
        ];
        yield 'two regions of one name' => [
            ['und', ['language' => 'spa', 'language_ietf' => 'es-CO'], 'jpn', 'eng'],
            ['und', ['language' => 'spa', 'language_ietf' => 'es-AR'], 'jpn', 'eng'],
            ['Audio track 1 is es-CO in part 1 and es-AR in part 3'],
        ];
        yield 'a language a container states only in part' => [['und', ['language' => 'ja', 'language_ietf' => 'und'], 'jpn', 'eng'], ['und', 'jpn', 'jpn', 'eng'], []];
        yield 'the language of the video' => [$own, ['eng', 'eng', 'jpn', 'eng'], []];
    }

    /**
     * @param array<string, mixed> $video
     * @param array<string, mixed> $audio
     * @param array<int, array<string, mixed>> $overrides
     * @return list<PartTrack>
     */
    private static function part(array $video = [], array $audio = [], array $overrides = []): array
    {
        $tracks = [
            ['type' => 'video', 'codec' => 'AVC/H.264/MPEG-4p10', 'properties' => $video + ['codec_id' => 'V_MPEG4/ISO/AVC', 'pixel_dimensions' => '1920x1080', 'display_dimensions' => '1920x1080', 'default_duration' => 41708333]],
            ['type' => 'audio', 'codec' => 'AC-3', 'properties' => ['codec_id' => 'A_AC3', 'audio_channels' => 6, 'audio_sampling_frequency' => 48000]],
            ['type' => 'audio', 'codec' => 'AAC', 'properties' => $audio + ['codec_id' => 'A_AAC', 'audio_channels' => 2, 'audio_sampling_frequency' => 48000, 'audio_bits_per_sample' => 32, 'language' => 'eng']],
            ['type' => 'subtitles', 'codec' => 'SubRip/SRT', 'properties' => ['codec_id' => 'S_TEXT/UTF8']],
        ];
        foreach ($overrides as $index => $values) {
            $tracks[$index] = $values + ($tracks[$index] ?? []);
        }

        return PartTrack::listFrom(['tracks' => $tracks]);
    }
}
