<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MediaInfoJsonParserCoverageTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>}> */
    public static function emptyPayloads(): iterable
    {
        yield 'missing media' => [[]];
        yield 'null media' => [['media' => null]];
        yield 'invalid tracks' => [['media' => ['track' => 'broken']]];
        yield 'unknown tracks' => [['media' => ['track' => [['@type' => 'Menu'], ['@type' => 'Future'], []]]]];
    }

    /** @param array<string, mixed> $json */
    #[DataProvider('emptyPayloads')]
    public function testUnusablePayloadDescribesNoContent(array $json): void
    {
        $record = $this->parser()->parse($json, 42, 100, 200);
        self::assertSame([null, null, [], [], []], [$record->general, $record->music, $record->videoTracks, $record->audioTracks, $record->textTracks]);
    }

    public function testRecordedLargeIdentityAndLocalizedDecimalKeepTheirMeaning(): void
    {
        /** @var array{media: array{track: list<array<string, mixed>>}} $json */
        $json = json_decode((string) file_get_contents(__DIR__ . '/../../../Fixtures/MediaInfo/truncated-matroska.json'), true, 512, JSON_THROW_ON_ERROR);
        $json['media']['track'][0]['Duration'] = '12,018';
        $record = $this->parser()->parse($json, 42, 100, 200);
        self::assertSame(['192495909934631237034160732006261390238', null], [$record->general?->uniqueId, $record->general?->duration]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function opusOptions(): iterable
    {
        yield 'constrained variable' => ['--cvbr', 'VBR'];
        yield 'variable' => ['--vbr', 'VBR'];
        yield 'average' => ['--cabr', 'VBR'];
        yield 'constrained constant' => ['--ccbr', 'CBR'];
        yield 'hard constant' => ['--hard-cbr', 'CBR'];
        yield 'unrecognized' => ['--other', 'original'];
        // opusenc encodes with a variable bitrate when no mode is named, as its manual says of
        // `--vbr`: "Use variable bitrate encoding (default)".
        yield 'opusenc bitrate alone' => ['--bitrate 192', 'VBR'];
        yield 'opusenc bitrate in kilobits' => ['--bitrate 160k', 'VBR'];
        yield 'opusenc bitrate with other options' => ['--bitrate 96 --discard-comments --discard-pictures', 'VBR'];
        yield 'opusenc and an option opusenc lacks' => ['--bitrate 96 --other', 'original'];
    }

    #[DataProvider('opusOptions')]
    public function testOpusEncoderOptionsOverrideOnlyRecognizedModes(string $option, string $expected): void
    {
        $record = $this->parser()->parse(['media' => ['track' => [[
            '@type' => 'Audio', 'Format' => 'Opus', 'BitRate_Mode' => 'original',
            'extra' => ['ENCODER_OPTIONS' => $option],
        ]]]], 42, 100, 200);
        self::assertSame($expected, $record->audioTracks[0]->bitRateMode);
    }

    /**
     * An Ogg file keeps the comments opusenc writes, `ENCODER_OPTIONS` among them, on its General
     * track, as MediaInfo gave them for a file opusenc wrote with `--hard-cbr`, while Matroska keeps
     * them on the track.
     */
    #[DataProvider('opusOptions')]
    public function testTheEncoderOptionsOfAnOggOpusFileOnItsGeneralTrackGiveTheMode(string $option, string $expected): void
    {
        $record = $this->parser()->parse(['media' => ['track' => [
            ['@type' => 'General', 'Format' => 'Ogg', 'extra' => ['ENCODER_OPTIONS' => $option . ' --comp 10']],
            ['@type' => 'Audio', 'Format' => 'Opus', 'BitRate_Mode' => 'original'],
        ]]], 42, 100, 200);
        self::assertSame($expected, $record->audioTracks[0]->bitRateMode);
    }

    /** With two audio tracks the General track's options name neither, so each keeps its own mode. */
    public function testTheGeneralTracksEncoderOptionsGiveNoModeWhenTheFileHoldsTwoAudioTracks(): void
    {
        $record = $this->parser()->parse(['media' => ['track' => [
            ['@type' => 'General', 'Format' => 'Ogg', 'extra' => ['ENCODER_OPTIONS' => '--hard-cbr']],
            ['@type' => 'Audio', 'Format' => 'Opus', 'BitRate_Mode' => 'original'],
            ['@type' => 'Audio', 'Format' => 'Opus'],
        ]]], 42, 100, 200);
        self::assertSame(['original', null], [$record->audioTracks[0]->bitRateMode, $record->audioTracks[1]->bitRateMode]);
    }

    /** A track with no encoder options says nothing of how it was encoded, so it keeps what MediaInfo gave. */
    public function testAnOpusTrackWithNoEncoderOptionsKeepsTheModeMediaInfoGave(): void
    {
        $record = $this->parser()->parse(['media' => ['track' => [['@type' => 'Audio', 'Format' => 'Opus']]]], 42, 100, 200);
        self::assertNull($record->audioTracks[0]->bitRateMode);
    }

    public function testExtraMapsDiscardInvalidKeysAndReplayGainIsDerived(): void
    {
        $record = $this->parser()->parse(['media' => ['track' => [[
            '@type' => 'Audio', 'Language' => 'UND',
            'extra' => [0 => 'numeric', '' => 'empty', 'R128_TRACK_GAIN' => '0'],
        ]]]], 42, 100, 200);
        $audio = $record->audioTracks[0];
        self::assertSame([['R128_TRACK_GAIN' => '0'], true, null, null], [$audio->extra, $audio->hasReplayGain, $audio->language, $audio->languageNormalized]);
    }

    private function parser(): MediaInfoJsonParser
    {
        return new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());
    }
}
