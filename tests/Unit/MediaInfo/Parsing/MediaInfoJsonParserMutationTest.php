<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\TestCase;

/** Verifies parser provenance and retention of unrouted fields. */
final class MediaInfoJsonParserMutationTest extends TestCase
{
    public function testInvalidTrackBeforeUsefulTracksDoesNotEndParsing(): void
    {
        $record = $this->parser()->parse([
            'creatingLibrary' => ['version' => ' 26.05 '],
            'media' => ['track' => [
                false,
                ['@type' => 'General', 'Format' => 'Matroska', 'File_Modified_Date' => 'ignore',
                    'File_Modified_Date_Local' => 'ignore', 'Album' => 'A', 'Performer' => 'B',
                    'extra' => ['ACOUSTID_FINGERPRINT' => 'large', 'Lyrics' => 'words', 'Future' => 'kept']],
                ['@type' => 'Video', 'StreamOrder' => '3', 'extra' => ['Future' => 'video']],
                ['@type' => 'Audio', 'StreamOrder' => '4', 'ReplayGain_Gain' => '0',
                    'Format' => 'AAC', 'BitRate_Mode' => 'CBR', 'extra' => ['ENCODER_OPTIONS' => '--vbr']],
                ['@type' => 'Text', 'StreamOrder' => '5', 'Future' => 'text'],
            ]],
        ], 17, 100, 200);
        self::assertSame('26.05', $record->general?->mediainfoVersion);
        self::assertSame([], $record->general->misc);
        self::assertSame(['Lyrics' => 'words', 'Future' => 'kept'], $record->general->extra);
        self::assertSame(['Future' => 'video'], $record->videoTracks[0]->extra);
        self::assertSame([true, 'CBR'], [$record->audioTracks[0]->hasReplayGain, $record->audioTracks[0]->bitRateMode]);
        self::assertSame(['Future' => 'text'], $record->textTracks[0]->misc);
        self::assertSame([0, 0, 0], [
            $record->videoTracks[0]->streamKindOrder, $record->audioTracks[0]->streamKindOrder,
            $record->textTracks[0]->streamKindOrder,
        ]);
        self::assertSame('A', $record->music?->album);
    }

    public function testMusicTagsInExtraProduceASatelliteAndReplayGainAliasesAreRead(): void
    {
        $record = $this->parser()->parse(['media' => ['track' => [
            ['@type' => 'General', 'extra' => ['Album' => 'A', 'ARTIST' => 'B']],
            ['@type' => 'Audio', 'extra' => ['REPLAYGAIN_GAIN' => '0']],
        ]]], 17, 100, 200);
        self::assertSame(['A', 'B'], [$record->music?->album, $record->music?->performer]);
        self::assertTrue($record->audioTracks[0]->hasReplayGain);
    }

    private function parser(): MediaInfoJsonParser
    {
        return new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());
    }
}
