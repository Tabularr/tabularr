<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\LateClockLength;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaInfo/LateClockLength.php
 *
 * 694 3 THE-LENGTH-OF-AN-MKV-WHOSE-CLOCK-STARTS-LATE: the same two minutes of film, read by
 * MediaInfo 24.01 on lab guest 1374 (2026-12-16) in each shape. ffmpeg's MKV on a clock that starts
 * at 10:00 says 12:00 and its subtitle track 11:44, and keeps 2:00 and 1:44 once read. mkvmerge's MKV
 * of the same film says 2:00 and keeps it, as do the transport stream and the MKV whose clock starts
 * at 0.
 *
 * 700 1 THE-LENGTH-OF-AN-MP4-WHOSE-EDIT-LIST-STARTS-LATE: MediaInfo gives the MP4 whose edit list
 * starts at 10:00 its length and its tracks' lengths as 12:00 with no delay, and its start and its
 * tracks' own lengths only as Source_Delay and Source_Duration, so a read takes those and keeps 2:00.
 */
final class LateClockLengthTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../Fixtures/MediaInfo/LateClock/';

    /** @return iterable<string, array{string, float, list<float>, float}> */
    public static function shapes(): iterable
    {
        yield 'ffmpeg MKV at 10:00' => ['ffmpeg-mkv-at-10-minutes.json', 120.021, [104.021], 119.995];
        yield 'mkvmerge MKV at 10:00' => ['mkvmerge-mkv-at-10-minutes.json', 120.021, [101.0], 119.995];
        yield 'transport stream at 10:00' => ['ts-at-10-minutes.json', 119.953166667, [], 119.974];
        yield 'MKV from 0' => ['mkv-from-0.json', 120.021, [104.021], 119.995];
        yield 'MP4 with an edit list at 10:00' => ['mp4-edit-list-at-10-minutes.json', 120.022, [], 119.995];
    }

    /** @param list<float> $textLengths */
    #[DataProvider('shapes')]
    public function testAReadKeepsTheLengthTheFilePlaysFor(string $fixture, float $length, array $textLengths, float $videoLength): void
    {
        $record = self::read($fixture);

        self::assertNotNull($record->general);
        self::assertEqualsWithDelta($length, $record->general->duration, 0.0005);
        self::assertEqualsWithDelta($textLengths, array_map(static fn($track): ?float => $track->duration, $record->textTracks), 0.0005);
        self::assertEqualsWithDelta($videoLength, $record->videoTracks[0]->duration ?? null, 0.0005, 'The video track keeps its own length.');
    }

    /**
     * MediaInfo gives a file's bit rate as its size over its length, so a length that loses the
     * start of its clock keeps the bit rate of the length it keeps: 1,581,251 bytes over 120.022
     * seconds rather than over 720, and a file whose length is kept keeps its bit rate.
     */
    public function testAFileThatLosesTheStartKeepsTheBitRateOfTheLengthItKeeps(): void
    {
        self::assertSame(105397, self::read('mp4-edit-list-at-10-minutes.json')->general?->overallBitRate);
        self::assertSame(105321, self::read('ffmpeg-mkv-at-10-minutes.json')->general?->overallBitRate);
        self::assertSame(105316, self::read('mkv-from-0.json')->general?->overallBitRate, 'A file whose length is kept keeps the bit rate MediaInfo gave.');
    }

    public function testAnMp4WhoseEditListStartsLateStartsWhereItsTracksStart(): void
    {
        $record = self::read('mp4-edit-list-at-10-minutes.json');

        self::assertEqualsWithDelta(600.0, $record->videoTracks[0]->delay ?? null, 0.0005);
        self::assertSame('Container', $record->videoTracks[0]->delaySource ?? null);
        self::assertEqualsWithDelta(599.978, $record->audioTracks[0]->delay ?? null, 0.0005);
        self::assertEqualsWithDelta(120.021, $record->audioTracks[0]->duration ?? null, 0.0005);
    }

    /**
     * 701 3 MP4-FRAME-COUNT-OF-ITS-OWN-LENGTH: MediaInfo gives the video and the file of an MP4 whose
     * edit list starts at 10:00 the frames of 12:00, 17,263, for the 2,877 frames the file holds,
     * which the video's own length at its frame rate gives, 119.995 s at 23.976.
     */
    public function testAnMp4WhoseEditListStartsLateKeepsTheFramesOfItsOwnLength(): void
    {
        $record = self::read('mp4-edit-list-at-10-minutes.json');

        self::assertSame(2877, $record->videoTracks[0]->frameCount ?? null);
        self::assertSame(2877, $record->general?->frameCount, 'The file counts the frames of its video.');
    }

    /**
     * A variable frame rate MP4 with the same edit list, as a lab guest's MediaInfo 24.01 read it on
     * 2026-12-17: 2,400 frames, which MediaInfo already counts, over a source of 120 s at an average
     * of 20 frames a second, so its frame count stays 2,400.
     */
    public function testAVariableFrameRateMp4KeepsTheFramesItHolds(): void
    {
        $json = self::withTracks(self::json('mp4-edit-list-at-10-minutes.json'), static function (array $track): array {
            if (in_array($track['@type'] ?? null, ['General', 'Video'], true)) {
                $track['FrameCount'] = '2400';
                $track['FrameRate'] = '20.000';
            }
            if (($track['@type'] ?? null) === 'Video') {
                $track['FrameRate_Mode'] = 'VFR';
                $track['Source_Duration'] = '120.000';
            }

            return $track;
        });
        $record = (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))->parse($json, 1, 0, 0);

        self::assertSame(2400, $record->videoTracks[0]->frameCount ?? null);
        self::assertSame(2400, $record->general?->frameCount);
    }

    /**
     * A long variable frame rate MP4 keeps the frames MediaInfo counted, because its frame rate is
     * that count over the track's own length rounded to three decimals: two hours of 172,805 frames
     * read 24.001 frames a second, whose product with 7,200 s is 172,807.
     */
    public function testALongVariableFrameRateMp4KeepsTheFramesMediaInfoCounted(): void
    {
        $json = self::withTracks(self::json('mp4-edit-list-at-10-minutes.json'), static function (array $track): array {
            if (in_array($track['@type'] ?? null, ['General', 'Video'], true)) {
                $track['FrameCount'] = '172805';
                $track['FrameRate'] = '24.001';
            }
            if (($track['@type'] ?? null) === 'Video') {
                $track['FrameRate_Mode'] = 'VFR';
                $track['Source_Duration'] = '7200.000';
            }

            return $track;
        });
        $record = (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))->parse($json, 1, 0, 0);

        self::assertSame(172805, $record->videoTracks[0]->frameCount ?? null);
        self::assertSame(172805, $record->general?->frameCount);
    }

    /** A track that gives its delay keeps it and its length, whatever it gives as its source's. */
    public function testATrackThatGivesItsDelayKeepsItsOwnTimes(): void
    {
        $json = self::withTracks(self::json('mp4-edit-list-at-10-minutes.json'), static fn(array $track): array => ($track['@type'] ?? null) === 'Video' ? ['Delay' => '0.000'] + $track : $track);
        $record = (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))->parse($json, 1, 0, 0);

        self::assertEqualsWithDelta(0.0, $record->videoTracks[0]->delay ?? null, 0.0005);
        self::assertEqualsWithDelta(719.995, $record->videoTracks[0]->duration ?? null, 0.0005);
        self::assertEqualsWithDelta(720.0, $record->general?->duration, 0.0005, 'A clock that starts at 0 keeps the file\'s length.');
    }

    /** A source delay that is no number says nothing, and a track without a source length keeps its own. */
    public function testSourceTimesThatAreNoNumbersSayNothing(): void
    {
        $json = self::withTracks(self::json('mp4-edit-list-at-10-minutes.json'), static function (array $track): array {
            if (($track['@type'] ?? null) === 'Video') {
                $track['extra'] = ['Source_Delay' => 'none'];
            }
            if (($track['@type'] ?? null) === 'Audio') {
                unset($track['Source_Duration']);
            }

            return $track;
        });
        $record = (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))->parse($json, 1, 0, 0);

        self::assertNull($record->videoTracks[0]->delay ?? null);
        self::assertEqualsWithDelta(599.978, $record->audioTracks[0]->delay ?? null, 0.0005);
        self::assertEqualsWithDelta(720.0, $record->audioTracks[0]->duration ?? null, 0.0005);
    }

    public function testALengthThatCountsFromTheStartNeverLosesTheStart(): void
    {
        $json = self::json('mkvmerge-mkv-at-10-minutes.json');
        // A length that holds every track and nothing more, at every start from the line on.
        foreach ([0.5, 1.0, 600.0, 36000.0] as $start) {
            $shifted = self::withStart($json, $start);
            $record = (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))->parse($shifted, 1, 0, 0);
            self::assertEqualsWithDelta(120.021, $record->general?->duration, 0.0005, 'start ' . $start);
        }
    }

    public function testAStartBelowTheLineKeepsTheLength(): void
    {
        $json = self::json('ffmpeg-mkv-at-10-minutes.json');
        $shifted = self::withLength(self::withStart($json, 0.4), '120.421');
        $record = (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))->parse($shifted, 1, 0, 0);

        self::assertEqualsWithDelta(120.421, $record->general?->duration, 0.0005);
    }

    /** A length that falls short of the start and the longest track by more than the margin counts from the start. */
    public function testALengthShortOfTheStartAndTheLongestTrackByMoreThanTheMarginIsKept(): void
    {
        $json = self::json('ffmpeg-mkv-at-10-minutes.json');
        $json = self::withLength($json, sprintf('%.3F', 599.979 + 120.021 - LateClockLength::SPAN_MARGIN_SECONDS - 0.01));
        $record = (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))->parse($json, 1, 0, 0);

        self::assertEqualsWithDelta(719.74, $record->general?->duration, 0.0005);
    }

    private static function read(string $fixture): MediaInfoRecord
    {
        return (new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer()))
            ->parse(self::json($fixture), 1, 0, 0);
    }

    /** @return array<string, mixed> */
    private static function json(string $fixture): array
    {
        $json = Json::decodeValue((string) file_get_contents(self::FIXTURES . $fixture), $error, true);
        self::assertIsArray($json, $fixture);

        /** @var array<string, mixed> $json */
        return $json;
    }

    /**
     * $json with every video and audio track starting at $start, as the earliest one did.
     *
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     */
    private static function withStart(array $json, float $start): array
    {
        return self::withTracks($json, static fn(array $track): array => in_array($track['@type'] ?? null, ['Video', 'Audio'], true) ? ['Delay' => sprintf('%.3F', $start)] + $track : $track);
    }

    /**
     * $json with the file's length $length.
     *
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     */
    private static function withLength(array $json, string $length): array
    {
        return self::withTracks($json, static fn(array $track): array => ($track['@type'] ?? null) === 'General' ? ['Duration' => $length] + $track : $track);
    }

    /**
     * $json with each track changed by $change.
     *
     * @param array<string, mixed> $json
     * @param \Closure(array<mixed>): array<mixed> $change
     * @return array<string, mixed>
     */
    private static function withTracks(array $json, \Closure $change): array
    {
        $media = is_array($json['media'] ?? null) ? $json['media'] : [];
        $tracks = is_array($media['track'] ?? null) ? $media['track'] : [];
        $media['track'] = array_map(static fn(mixed $track): mixed => is_array($track) ? $change($track) : $track, $tracks);
        $json['media'] = $media;

        return $json;
    }
}
