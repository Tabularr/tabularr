<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata\Analyzers;

use App\MediaProcessing\Metadata\Analyzers\LanguageTaggedStatistics;
use PHPUnit\Framework\TestCase;

/**
 * Pins which ffprobe tag shapes count as language-tagged statistics. The shapes come from
 * the library: mkvmerge 36 writes only `DURATION-eng`, mkvmerge 9 writes both forms and
 * mkvmerge 89 writes only `DURATION`. Only the first refuses ASS playback on the TV.
 */
final class LanguageTaggedStatisticsTest extends TestCase
{
    private const string V36_APP = "mkvmerge v36.0.0 ('Is That Jazz?') 64-bit";

    /** @return array<string, string> */
    private static function taggedOnly(): array
    {
        return [
            'BPS-eng' => '4428',
            'DURATION-eng' => '00:23:54.950000000',
            'NUMBER_OF_FRAMES-eng' => '3502',
            'NUMBER_OF_BYTES-eng' => '794276',
            '_STATISTICS_WRITING_APP-eng' => self::V36_APP,
            '_STATISTICS_TAGS-eng' => 'BPS DURATION NUMBER_OF_FRAMES NUMBER_OF_BYTES',
        ];
    }

    /**
     * @param array<string, string> $tags
     * @return array<string, mixed>
     */
    private static function stream(int $index, string $type, string $codec, array $tags): array
    {
        return ['index' => $index, 'codec_type' => $type, 'codec_name' => $codec, 'tags' => $tags];
    }

    public function testAnOldMkvmergeFileWithAssIsAffected(): void
    {
        $statistics = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'video', 'hevc', self::taggedOnly()),
            self::stream(1, 'audio', 'aac', ['language' => 'jpn'] + self::taggedOnly()),
            self::stream(2, 'subtitle', 'ass', ['language' => 'eng', 'title' => 'Dialogue'] + self::taggedOnly()),
            self::stream(3, 'attachment', 'ttf', ['filename' => 'Roboto-Medium.ttf']),
        ]);

        self::assertTrue($statistics->isAffected());
        self::assertTrue($statistics->hasAssSubtitle);
        self::assertSame([
            ['text' => 'Track 0 HEVC', 'title' => 'Statistics tagged eng'],
            ['text' => 'Track 1 AAC', 'title' => 'Statistics tagged eng'],
            ['text' => 'Track 2 ASS', 'title' => 'Statistics tagged eng'],
        ], $statistics->tracks);
        self::assertSame(self::V36_APP, $statistics->writingApplication);
        self::assertSame(['video:hevc', 'audio:aac', 'subtitle:ass', 'attachment:Roboto-Medium.ttf'], $statistics->layout);
    }

    /**
     * mkvmerge 103 rewrites `application/x-truetype-font` to `font/ttf`, and the server's
     * ffprobe then reports no codec. The same font must still give the same layout.
     */
    public function testAFontWhoseCodecIsLostInTheRemuxKeepsItsLayout(): void
    {
        $original = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'subtitle', 'ass', self::taggedOnly()),
            self::stream(1, 'attachment', 'ttf', ['filename' => 'bahnschrift.ttf', 'mimetype' => 'application/x-truetype-font']),
            self::stream(2, 'attachment', 'otf', ['filename' => 'AOKANESTD-EB-STR.OTF', 'mimetype' => 'application/vnd.ms-opentype']),
        ]);
        $remuxed = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'subtitle', 'ass', ['DURATION' => '00:23:54.950000000']),
            self::stream(1, 'attachment', '', ['filename' => 'bahnschrift.ttf', 'mimetype' => 'font/ttf']),
            ['index' => 2, 'codec_type' => 'attachment', 'tags' => ['filename' => 'AOKANESTD-EB-STR.OTF', 'mimetype' => 'font/otf']],
        ]);

        self::assertSame($original->layout, $remuxed->layout);
    }

    /** A missing or renamed font changes the layout, and an unnamed one falls back to its codec. */
    public function testAnAttachmentLayoutFollowsItsFileName(): void
    {
        $statistics = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'attachment', 'ttf', ['filename' => 'Roboto-Medium.ttf']),
            self::stream(1, 'attachment', 'ttf', []),
            self::stream(2, 'video', 'mjpeg', ['filename' => 'cover.jpg']),
        ]);

        self::assertSame(['attachment:Roboto-Medium.ttf', 'attachment:ttf', 'video:mjpeg'], $statistics->layout);
    }

    /** mkvmerge 8 to 20 write both forms, and those files play on the TV. */
    public function testATrackWithAPlainDurationBesideTheTaggedOneIsNotTagged(): void
    {
        $statistics = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'video', 'h264', ['BPS' => '1', 'DURATION' => '00:01:00', 'DURATION-eng' => '00:01:00', 'BPS-eng' => '1']),
            self::stream(1, 'subtitle', 'ass', ['DURATION-eng' => '00:01:00', 'DURATION' => '00:01:00']),
        ]);

        self::assertSame([], $statistics->tracks);
        self::assertFalse($statistics->isAffected());
        self::assertNull($statistics->writingApplication);
    }

    public function testCurrentMkvmergeTagsAreNotTagged(): void
    {
        $statistics = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'video', 'hevc', ['BPS' => '1', 'DURATION' => '00:01:00', '_STATISTICS_WRITING_APP' => 'mkvmerge v89.0']),
            self::stream(1, 'subtitle', 'ass', ['DURATION' => '00:01:00']),
        ]);

        self::assertFalse($statistics->isAffected());
        self::assertTrue($statistics->hasAssSubtitle);
    }

    /** The playback failure is about ASS, so a file with only SRT is left alone. */
    public function testTaggedStatisticsWithoutAnAssTrackAreNotAffected(): void
    {
        $statistics = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'video', 'hevc', self::taggedOnly()),
            self::stream(1, 'subtitle', 'subrip', self::taggedOnly()),
        ]);

        self::assertFalse($statistics->hasAssSubtitle);
        self::assertCount(2, $statistics->tracks);
        self::assertFalse($statistics->isAffected());
    }

    public function testSsaCountsAsAssAndTheCodecNameIsCaseInsensitive(): void
    {
        self::assertTrue(LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'subtitle', 'SSA', self::taggedOnly()),
        ])->isAffected());
    }

    /** A subtitle codec named ass on a non-subtitle stream does not count as a subtitle. */
    public function testOnlyASubtitleStreamCountsAsAnAssTrack(): void
    {
        self::assertFalse(LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'attachment', 'ass', self::taggedOnly()),
        ])->hasAssSubtitle);
    }

    public function testATrackWithNoStatisticsIsNotTagged(): void
    {
        $statistics = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'subtitle', 'ass', ['language' => 'eng']),
            ['index' => 1, 'codec_type' => 'video', 'codec_name' => 'hevc'],
        ]);

        self::assertSame([], $statistics->tracks);
        self::assertSame(['subtitle:ass', 'video:hevc'], $statistics->layout);
    }

    /** The first tagged track that names its writing application supplies it. */
    public function testTheWritingApplicationComesFromATaggedTrack(): void
    {
        $statistics = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'video', 'hevc', ['DURATION' => '1', '_STATISTICS_WRITING_APP' => 'plain writer']),
            self::stream(1, 'subtitle', 'ass', ['DURATION-jpn' => '1', '_STATISTICS_WRITING_APP-jpn' => ' mkvmerge v40.0.0 ']),
            self::stream(2, 'audio', 'aac', ['DURATION-eng' => '1', '_STATISTICS_WRITING_APP-eng' => 'later writer']),
        ]);

        self::assertSame('mkvmerge v40.0.0', $statistics->writingApplication);
        self::assertSame('Statistics tagged jpn', $statistics->tracks[0]['title']);
    }

    public function testABlankWritingApplicationIsNull(): void
    {
        $statistics = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'subtitle', 'ass', ['DURATION-eng' => '1', '_STATISTICS_WRITING_APP-eng' => '  ']),
        ]);

        self::assertNull($statistics->writingApplication);
    }

    /** A key that only starts with DURATION is not the statistics tag. */
    public function testOnlyTheDurationTagItselfDecides(): void
    {
        $statistics = LanguageTaggedStatistics::fromFfprobeStreams([
            self::stream(0, 'subtitle', 'ass', ['DURATION_EXTRA-eng' => '1', 'duration-eng' => '00:01:00']),
        ]);

        self::assertSame([['text' => 'Track 0 ASS', 'title' => 'Statistics tagged eng']], $statistics->tracks);
    }
}
