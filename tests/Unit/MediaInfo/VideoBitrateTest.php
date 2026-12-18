<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\VideoBitrate;
use App\MediaInfo\VideoBitrateSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaInfo/VideoBitrate.php
 *
 * 742 1 STATISTICS-WRITER-KEPT: a Matroska file not muxed by mkvmerge whose tracks hold a stream size
 * kept another file's statistics tags only when the program that wrote them is neither mkvpropedit
 * nor the program that wrote the file, because mkvpropedit refreshes a file's own tags in place and a
 * muxer that writes its own tags, as mkvmerge and MakeMKV do, names itself in them. The figures are
 * those MediaInfo 24.01 gave the files of 735's item 5 on lab guest 1433, where `pe-of-ff` is an FFmpeg
 * encode whose tags mkvpropedit refreshed and read 2,118 kbps for a 1,984 kbps stream.
 */
final class VideoBitrateTest extends TestCase
{
    private const string MKVMERGE = "mkvmerge v82.0 ('I'm The President') 64-bit";

    private const string MKVPROPEDIT = "mkvpropedit v82.0 ('I'm The President') 64-bit";

    /** @return iterable<string, array{string, ?string, ?string}> the muxer, the tags' writer, and the source the figure then has */
    public static function writers(): iterable
    {
        yield 'tags mkvpropedit refreshed on an FFmpeg encode are its own' => ['Lavf60.16.100', self::MKVPROPEDIT, null];
        yield 'tags mkvpropedit refreshed on a HandBrake encode are its own' => ['HandBrake 1.9.2 2025012100', self::MKVPROPEDIT, null];
        yield 'tags a muxer wrote of its own streams are its own' => ['MakeMKV v1.17.5 win(x64-release)', 'MakeMKV v1.17.5 win(x64-release)', null];
        yield 'tags of mkvmerge in an FFmpeg encode were copied' => ['Lavf60.16.100', self::MKVMERGE, VideoBitrateSource::FileWithCopiedStatistics->value];
        yield 'tags with no writer named were copied' => ['Lavf60.16.100', '', VideoBitrateSource::FileWithCopiedStatistics->value];
        yield 'tags whose writer was never read are taken as copied' => ['Lavf60.16.100', null, VideoBitrateSource::FileWithCopiedStatistics->value];
        yield 'a writer is matched by its program, not by a word inside it' => ['Lavf60.16.100', 'tdarr-mkvpropedit 2.0', VideoBitrateSource::FileWithCopiedStatistics->value];
    }

    #[DataProvider('writers')]
    public function testTheWriterOfTheStatisticsTagsSaysWhetherTheyAreTheFilesOwn(string $muxer, ?string $writer, ?string $source): void
    {
        $record = self::encode($muxer, $writer);

        $figure = VideoBitrate::of($record->videoTracks[0], $record);

        self::assertSame($source, $figure->source?->value);
        // Copied tags leave the AAC track's bitrate unknown, so the file's whole figure stands in.
        self::assertSame($source === null ? 1_985_571 : 2_117_488, $figure->stored());
        self::assertSame($source !== null, VideoBitrate::keepsCopiedStatistics($record));
    }

    public function testAFileWhoseTagsAreItsOwnCountsItsAudioAtItsOwnBitrate(): void
    {
        // A Lavf file whose own figure is far from the file's still takes the file's, less the audio the
        // tags give, because the tags are its own.
        $record = self::encode('Lavf60.16.100', self::MKVPROPEDIT, videoBitRate: 3_000_000);

        $figure = VideoBitrate::of($record->videoTracks[0], $record);

        self::assertSame(VideoBitrateSource::FileFarFromTrack, $figure->source);
        self::assertSame(2_117_488 - 129_170, $figure->stored());
    }

    public function testOnlyAFileOfTheShapeOfKeptTagsWithNoWriterReadNeedsItsWriterRead(): void
    {
        self::assertTrue(VideoBitrate::needsStatisticsWriter(self::encode('Lavf60.16.100', null)));
        self::assertFalse(VideoBitrate::needsStatisticsWriter(self::encode('Lavf60.16.100', '')), 'a read that found no writer is an answer');
        self::assertFalse(VideoBitrate::needsStatisticsWriter(self::encode('Lavf60.16.100', self::MKVMERGE)));
        self::assertFalse(VideoBitrate::needsStatisticsWriter(self::encode(self::MKVMERGE, null)), 'mkvmerge writes the tags of its own streams');
        self::assertFalse(VideoBitrate::needsStatisticsWriter(self::encode('Lavf60.16.100', null, streamSizes: false)), 'a file whose tracks hold no stream size kept no tags');
        self::assertFalse(VideoBitrate::needsStatisticsWriter(self::encode('Lavf60.16.100', null, format: 'MPEG-4')));
    }

    public function testTheWriterOfAFileIsThatOfItsVideoTracks(): void
    {
        $record = self::encode('Lavf60.16.100', null)->withStatisticsWriter(self::MKVPROPEDIT);

        self::assertSame(self::MKVPROPEDIT, $record->videoTracks[0]->statisticsWriter);
        self::assertSame(self::MKVPROPEDIT, VideoBitrate::statisticsWriterOf($record));
        self::assertFalse(VideoBitrate::keepsCopiedStatistics($record));
        self::assertNotSame(self::encode('Lavf60.16.100', null)->computeHash(), $record->computeHash(), 'a read that learns the writer stores it');
    }

    /**
     * A task's read works the record out when MediaInfo gives it, before ffprobe names the writer of
     * its statistics tags, and the writer then works the bitrate figure and the mark of a file that
     * waits for its writer out again, because both read it. Before, a file that Rebuild Track Size
     * Metadata rewrote stored the figure of tags kept from another file, and waited for a writer it had.
     */
    public function testAReadThatLearnsTheWriterWorksTheFigureAndTheMarkOutAgain(): void
    {
        $parsed = MediaInfoDerivation::derive(self::encode('Lavf60.16.100', null, videoBitRate: 3_000_000));
        self::assertNotNull($parsed->general);
        self::assertTrue($parsed->general->waitsForRead);
        self::assertSame(VideoBitrateSource::FileWithCopiedStatistics->value, $parsed->videoTracks[0]->bitRateFigureSource);

        $read = $parsed->withStatisticsWriter(self::MKVPROPEDIT);

        self::assertNotNull($read->general);
        self::assertFalse($read->general->waitsForRead, 'the writer is read');
        self::assertSame(VideoBitrateSource::FileFarFromTrack->value, $read->videoTracks[0]->bitRateFigureSource);
        self::assertSame(2_117_488 - 129_170, $read->videoTracks[0]->bitRateFigure);
        self::assertSame(MediaInfoDerivation::VERSION, $read->general->derivationVersion);
    }

    /** `pe-of-ff` of 735's item 5, with `$writer` as the writer of its statistics tags. */
    private static function encode(string $muxer, ?string $writer, int $videoBitRate = 1_985_571, bool $streamSizes = true, string $format = 'Matroska'): MediaInfoRecord
    {
        return new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 1, format: $format, overallBitRate: 2_117_488, encodedApplication: $muxer),
            videoTracks: [new MediaInfoVideo(mediaFileId: 1, format: 'AVC', bitRate: $videoBitRate, width: 1920, height: 1080, streamSize: $streamSizes ? 14_906_431 : null, statisticsWriter: $writer)],
            audioTracks: [new MediaInfoAudio(mediaFileId: 1, format: 'AAC', bitRate: 129_170, streamSize: $streamSizes ? 969_975 : null)],
        );
    }
}
