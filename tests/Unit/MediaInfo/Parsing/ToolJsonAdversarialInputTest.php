<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Parsing\FfprobeJsonParser;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AdversarialCorpus;

/**
 * What the two tool-JSON parsers do with output no healthy tool produces.
 *
 * mediainfo and ffprobe are external processes reading files this app did not write, and
 * their JSON arrives from a pipe: truncated by a killed process, empty from a refused
 * file, `"media": null` from a probe that ran and read nothing, and. The case that keeps
 * coming back. Carrying the *wrong type* in a field, because a container's tag can hold
 * anything and ffmpeg passes it through. The contract these tests hold both parsers to:
 *
 *  1. No uncaught throwable, ever. Not a `TypeError` from a bare cast, not a
 *     `ValueError`, not an "undefined array key" warning promoted by the suite's error
 *     handling. A scan that dies on one weird file stops the whole library.
 *  2. No fabricated data. A field the parser could not read is NULL. It is never a
 *     saturated `PHP_INT_MAX`, never a number derived from a value that was not a number.
 *     A null column is visibly missing; a plausible wrong one is not.
 *  3. Hostile text arrives inert and unchanged. Quotes, backticks, `%`, `!`,
 *     newlines and SQL fragments in a title are DATA. The parser neither interprets nor
 *     escapes them. Escaping belongs to whoever hands them to a shell or a statement,
 *     and a parser that "helpfully" mangles them corrupts the real titles that contain
 *     an apostrophe.
 *
 * The corpus lives in `tests/Fixtures/AdversarialParserInput/` so the shapes are readable
 * as files rather than assembled inline, and so a new one is added by dropping a file in.
 * Truncated JSON is deliberately part of it even though neither parser ever sees a string:
 * both are handed an already-decoded array, and {@see testTruncatedToolOutputNeverDecodes}
 * pins the fixture as genuinely undecodable so the guard upstream stays the thing being
 * relied on. That guard is exercised end-to-end in
 * {@see \Tests\Unit\MediaInfo\Services\FfprobeFallbackProberTest}.
 */
final class ToolJsonAdversarialInputTest extends TestCase
{
    private function mediaInfoParser(): MediaInfoJsonParser
    {
        return new MediaInfoJsonParser(
            self::createStub(LoggerInterface::class),
            new LanguageUtils(),
            new MusicTagNormalizer(),
        );
    }

    private function ffprobeParser(): FfprobeJsonParser
    {
        return new FfprobeJsonParser(
            self::createStub(LoggerInterface::class),
            new LanguageUtils(),
            new MusicTagNormalizer(),
        );
    }

    // The whole corpus, both parsers

    /** @return iterable<string, array{string}> */
    public static function mediaInfoCorpus(): iterable
    {
        foreach (AdversarialCorpus::files('mediainfo') as $name => $path) {
            yield $name => [$path];
        }
    }

    /** @return iterable<string, array{string}> */
    public static function ffprobeCorpus(): iterable
    {
        foreach (AdversarialCorpus::files('ffprobe') as $name => $path) {
            yield $name => [$path];
        }
    }

    public function testBothCorpusDirectoriesActuallyHoldFixtures(): void
    {
        // A data provider over an empty directory reports zero cases and leaves the suite
        // green while testing nothing, so the emptiness is asserted out loud.
        self::assertNotSame([], AdversarialCorpus::files('mediainfo'));
        self::assertNotSame([], AdversarialCorpus::files('ffprobe'));
    }

    #[DataProvider('mediaInfoCorpus')]
    public function testEveryMediaInfoCorpusFileParsesWithoutThrowing(string $path): void
    {
        $record = $this->mediaInfoParser()->parse(AdversarialCorpus::decode($path), 42, 111, 222);

        self::assertInstanceOf(MediaInfoRecord::class, $record);
    }

    #[DataProvider('ffprobeCorpus')]
    public function testEveryFfprobeCorpusFileParsesWithoutThrowing(string $path): void
    {
        $record = $this->ffprobeParser()->parse(AdversarialCorpus::decode($path), 42, 111, 222);

        self::assertInstanceOf(MediaInfoRecord::class, $record);
    }

    // (a) Truncated

    /** @return iterable<string, array{string}> */
    public static function truncatedFixtures(): iterable
    {
        yield 'mediainfo' => [AdversarialCorpus::path('mediainfo/truncated.json')];
        yield 'ffprobe' => [AdversarialCorpus::path('ffprobe/truncated.json')];
    }

    #[DataProvider('truncatedFixtures')]
    public function testTruncatedToolOutputNeverDecodes(string $path): void
    {
        // Corpus hygiene, not a test of json_decode: both parsers take an already-decoded
        // array, so a fixture that quietly became decodable would leave the truncation
        // case untested while still looking covered.
        $this->expectException(\JsonException::class);

        json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    }

    // (b) Empty, and the recorded failure shapes

    public function testEmptyMediaInfoJsonYieldsAnEmptyRecordRatherThanAGeneralTrack(): void
    {
        $record = $this->mediaInfoParser()->parse([], 42, 111, 222);

        self::assertNull($record->general);
        self::assertSame([], $record->videoTracks);
        self::assertSame([], $record->audioTracks);
        self::assertSame([], $record->textTracks);
    }

    public function testMediaNullIsTheRecordedFailureShapeAndDescribesNothing(): void
    {
        // `"media": null` is what mediainfo writes for a file it answered about but could
        // not read. The shape that sends MediaInfoService to the ffprobe fallback. It has
        // to reach that decision as an empty record, not as a half-built one.
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('mediainfo/media-null.json'));

        $record = $this->mediaInfoParser()->parse($json, 42, 111, 222);

        self::assertNull($record->general);
        self::assertTrue($record->describesNoContent());
    }

    public function testFfprobeWithNoFormatSectionDescribesNoContent(): void
    {
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('ffprobe/no-format.json'));

        $record = $this->ffprobeParser()->parse($json, 42, 111, 222);

        self::assertNull($record->general);
        self::assertTrue($record->describesNoContent());
    }

    public function testEmptyFfprobeObjectDescribesNoContent(): void
    {
        $record = $this->ffprobeParser()->parse([], 42, 111, 222);

        self::assertTrue($record->describesNoContent());
    }

    // (c) Wrong-typed fields

    public function testWrongTypedMediaInfoFieldsBecomeNullRatherThanCoercedNumbers(): void
    {
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('mediainfo/wrong-types.json'));

        $record = $this->mediaInfoParser()->parse($json, 42, 111, 222);

        $general = $record->general;
        self::assertNotNull($general);
        // An array where a size belongs, a sentence where a duration belongs: both NULL.
        self::assertNull($general->fileSize);
        self::assertNull($general->duration);
        self::assertNull($general->videoCount);
        self::assertNull($general->isStreamable);
        // `extra` is documented as a map; a string there is not one, and becomes empty.
        self::assertSame([], $general->extra);

        self::assertCount(1, $record->videoTracks);
        $video = $record->videoTracks[0];
        self::assertNull($video->width);
        self::assertNull($video->height);
        // An array is not a language tag, and must not be stringified into one.
        self::assertNull($video->language);
        self::assertNull($video->languageNormalized);
        self::assertNull($video->default);
    }

    public function testTrackEntriesThatAreNotArraysAreSkippedRatherThanRead(): void
    {
        // The same fixture carries a string, an int and a null among its tracks. A
        // `foreach` over them without the is_array() guard is an immediate TypeError.
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('mediainfo/wrong-types.json'));

        $record = $this->mediaInfoParser()->parse($json, 42, 111, 222);

        self::assertCount(1, $record->videoTracks);
        self::assertCount(1, $record->audioTracks);
        self::assertCount(1, $record->textTracks);
    }

    public function testWrongTypedFfprobeContainerFieldsBecomeNull(): void
    {
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('ffprobe/wrong-types.json'));

        $record = $this->ffprobeParser()->parse($json, 42, 111, 222);

        $general = $record->general;
        self::assertNotNull($general);
        self::assertNull($general->fileSize);
        self::assertNull($general->duration);
        self::assertNull($general->overallBitRate);
        // `filename` was an array, so there is no extension to lower-case.
        self::assertNull($general->fileExtension);
        // `streams`/`chapters` were strings, so nothing was counted from them.
        self::assertSame([0, 0, 0], [$general->videoCount, $general->audioCount, $general->menuCount]);
    }

    public function testWrongTypedFfprobeStreamFieldsBecomeNullAndNonArrayStreamsAreSkipped(): void
    {
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('ffprobe/wrong-typed-streams.json'));

        $record = $this->ffprobeParser()->parse($json, 42, 111, 222);

        self::assertCount(1, $record->videoTracks);
        $video = $record->videoTracks[0];
        self::assertNull($video->streamOrder);
        self::assertNull($video->width);
        self::assertNull($video->height);
        // `r_frame_rate` was an array, and `sample_aspect_ratio` was "1:0".
        self::assertNull($video->frameRate);
        self::assertNull($video->pixelAspectRatio);
        self::assertNull($video->default);
        // A tag value that is an array is not a DURATION string.
        self::assertNull($video->duration);
    }

    public function testAnAbsurdDurationDoesNotOverflowTheSamplingCount(): void
    {
        // `(int)round(1e300 * 48000)` is not representable: PHP 8.5 answers it with a
        // runtime warning and an arbitrary integer. Out of range means the duration was
        // not a duration, so the column stays NULL.
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('ffprobe/wrong-typed-streams.json'));

        $record = $this->ffprobeParser()->parse($json, 42, 111, 222);

        self::assertCount(1, $record->audioTracks);
        self::assertNull($record->audioTracks[0]->samplingCount);
    }

    public function testANegativeDurationDoesNotProduceANegativeSampleCount(): void
    {
        // The other end of the same guard: a container reporting a negative duration would
        // otherwise write a negative count of samples, which is not a thing.
        $record = $this->ffprobeParser()->parse(
            [
                'format' => ['format_name' => 'mp3'],
                'streams' => [['codec_type' => 'audio', 'duration' => '-500', 'sample_rate' => '48000']],
            ],
            42,
            111,
            222,
        );

        self::assertNull($record->audioTracks[0]->samplingCount);
    }

    public function testAZeroLengthAudioStreamCountsZeroSamplesRatherThanNone(): void
    {
        // Zero is inside the range, not outside it: the stream was read and it holds no
        // samples, which is a different fact from "the duration could not be read". The
        // lower bound is `>= 0.0` for that reason and the distinction is worth holding.
        $record = $this->ffprobeParser()->parse(
            [
                'format' => ['format_name' => 'mp3'],
                'streams' => [['codec_type' => 'audio', 'duration' => '0', 'sample_rate' => '48000']],
            ],
            42,
            111,
            222,
        );

        self::assertSame(0, $record->audioTracks[0]->samplingCount);
    }

    public function testTheSampleCountBoundIsExactRatherThanOffByOneFloat(): void
    {
        // The exact boundary, and the reason the guard reads `<` and not `<=`.
        // `(float)PHP_INT_MAX` is not PHP_INT_MAX. 2^63-1 has no double representation, so
        // the cast rounds UP to 2^63, which is itself not castable. This duration puts
        // `round($duration * 48000)` precisely on that value: under `<=` it passed the
        // guard and came back as int(-9223372036854775808), a negative sample count
        // produced by the check meant to prevent one.
        $record = $this->ffprobeParser()->parse(
            [
                'format' => ['format_name' => 'mp3'],
                'streams' => [[
                    'codec_type' => 'audio',
                    'duration' => '192153584101141.16',
                    'sample_rate' => '48000',
                ]],
            ],
            42,
            111,
            222,
        );

        self::assertNull($record->audioTracks[0]->samplingCount);
    }

    public function testASampleCountJustInsideTheBoundIsStillRead(): void
    {
        // The counter-test: `<` must be the exact bound, not a rounded-down one. Every
        // integral double strictly below 2^63 casts exactly, and this is the largest such
        // double. One ULP (2048) below 2^63.
        $duration = (9223372036854773760.0 / 48000);

        $record = $this->ffprobeParser()->parse(
            [
                'format' => ['format_name' => 'mp3'],
                'streams' => [[
                    'codec_type' => 'audio',
                    'duration' => sprintf('%.10F', $duration),
                    'sample_rate' => '48000',
                ]],
            ],
            42,
            111,
            222,
        );

        self::assertSame(9223372036854773760, $record->audioTracks[0]->samplingCount);
    }

    // (d) Absurd sizes

    public function testAHundredThousandCharacterTitleIsCarriedWholeAndNotTruncatedSilently(): void
    {
        $title = str_repeat('a', 100_000);

        $record = $this->mediaInfoParser()->parse(
            ['media' => ['track' => [['@type' => 'General', 'Title' => $title]]]],
            42,
            111,
            222,
        );

        // Not a size limit this parser enforces. The point is that it neither dies nor
        // quietly returns a shortened title that would then be stored as the real one.
        self::assertSame($title, $record->general?->title);
    }

    public function testATrackListOfTenThousandStreamsIsCountedNotAbandoned(): void
    {
        $tracks = [['@type' => 'General']];
        for ($i = 0; $i < 10_000; $i++) {
            $tracks[] = ['@type' => 'Audio', 'ID' => (string) $i];
        }

        $record = $this->mediaInfoParser()->parse(['media' => ['track' => $tracks]], 42, 111, 222);

        self::assertCount(10_000, $record->audioTracks);
        self::assertSame(9_999, $record->audioTracks[9_999]->streamKindOrder);
    }

    // (e) Invalid UTF-8

    public function testInvalidUtf8InATitleSurvivesByteForByte(): void
    {
        // JSON cannot carry these bytes, but the array reaching parse() can. A caller
        // decoding with JSON_INVALID_UTF8_SUBSTITUTE, or any other producer of this shape.
        // The parser must not run a /u regex over it and blank the field.
        $title = "Caf\xE9 na\xEFve";

        $record = $this->mediaInfoParser()->parse(
            ['media' => ['track' => [['@type' => 'General', 'Title' => $title]]]],
            42,
            111,
            222,
        );

        self::assertSame($title, $record->general?->title);
    }

    // (f) Hostile content

    public function testHostileMediaInfoMetadataArrivesInertAndUnchanged(): void
    {
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('mediainfo/hostile-metadata.json'));
        /** @var array{media: array{track: list<array<string, string>>}} $json */
        $expected = $json['media']['track'][0]['Title'];

        $record = $this->mediaInfoParser()->parse($json, 42, 111, 222);

        // Byte-identical: no escaping added (which would corrupt a real title carrying an
        // apostrophe), and no metacharacter interpreted.
        $general = $record->general;
        self::assertNotNull($general);
        self::assertSame($expected, $general->title);
        self::assertSame($expected, $record->audioTracks[0]->title);
        foreach (['"', '`', '%', '!', "\n", '$(id)', 'DROP TABLE'] as $needle) {
            self::assertStringContainsString($needle, (string) $general->title);
        }
    }

    public function testHostileFfprobeMetadataArrivesInertAndUnchanged(): void
    {
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('ffprobe/hostile-metadata.json'));
        /** @var array{format: array{tags: array<string, string>}} $json */
        $expected = $json['format']['tags']['title'];

        $record = $this->ffprobeParser()->parse($json, 42, 111, 222);

        self::assertSame($expected, $record->general?->title);
        self::assertSame($expected, $record->audioTracks[0]->title);
    }

    public function testAHostileFilenameYieldsOnlyItsExtension(): void
    {
        // `A"B`C%D!E.MP3`. The extension is what reaches `file_extension`, lower-cased,
        // and nothing from the shell-hostile stem comes with it.
        $json = AdversarialCorpus::decode(AdversarialCorpus::path('ffprobe/hostile-metadata.json'));

        $record = $this->ffprobeParser()->parse($json, 42, 111, 222);

        self::assertSame('mp3', $record->general?->fileExtension);
    }
}
