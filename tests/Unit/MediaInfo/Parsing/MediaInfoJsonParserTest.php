<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Parsing;

use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\MediaInfo\Parsing\MusicTagNormalizer;
use PHPUnit\Framework\TestCase;

final class MediaInfoJsonParserTest extends TestCase
{
    public function testParseAssignsStreamKindOrderPerStreamKind(): void
    {
        $parser = new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());

        $json = [
            'creatingLibrary' => ['version' => '24.01'],
            'media'           => [
                'track' => [
                    ['@type' => 'General', 'Format' => 'Matroska'],
                    ['@type' => 'Audio', 'ID' => '2', 'StreamOrder' => '0'],
                    ['@type' => 'Video', 'ID' => '1', 'StreamOrder' => '1'],
                    ['@type' => 'Audio', 'ID' => '3', 'StreamOrder' => '2'],
                    ['@type' => 'Text', 'ID' => '4', 'StreamOrder' => '3'],
                    ['@type' => 'Video', 'ID' => '5', 'StreamOrder' => '4'],
                    ['@type' => 'Text', 'ID' => '6', 'StreamOrder' => '5'],
                ],
            ],
        ];

        $record = $parser->parse($json, 42, 100, 200);

        self::assertSame([0, 1], array_map(static fn($track) => $track->streamKindOrder, $record->videoTracks));
        self::assertSame([0, 1], array_map(static fn($track) => $track->streamKindOrder, $record->audioTracks));
        self::assertSame([0, 1], array_map(static fn($track) => $track->streamKindOrder, $record->textTracks));
        self::assertSame([1, 5], array_map(static fn($track) => $track->trackId, $record->videoTracks));
        self::assertSame([1, 4], array_map(static fn($track) => $track->streamOrder, $record->videoTracks));
    }

    /** MediaInfo leaves out the count of a kind of track a file has none of. */
    public function testACountMediaInfoLeavesOutIsZero(): void
    {
        $parser = new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());

        $general = $parser->parse(['media' => ['track' => [['@type' => 'General', 'Format' => 'Matroska', 'VideoCount' => '1', 'AudioCount' => 'two']]]], 42, 100, 200)->general;

        self::assertNotNull($general);
        self::assertSame([1, null, 0, 0, 0, 0], [$general->videoCount, $general->audioCount, $general->textCount, $general->imageCount, $general->menuCount, $general->otherCount]);
    }

    public function testParseConvertsYesNoBooleanFlagsForEveryStreamKind(): void
    {
        $parser = new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());

        $json = [
            'media' => [
                'track' => [
                    ['@type' => 'General', 'IsStreamable' => 'Yes'],
                    ['@type' => 'Video', 'ID' => '1', 'Default' => 'Yes', 'Forced' => 'No'],
                    ['@type' => 'Audio', 'ID' => '2', 'Default' => 'Yes', 'Forced' => 'No'],
                    ['@type' => 'Text', 'ID' => '3', 'Default' => 'No', 'Forced' => 'Yes'],
                ],
            ],
        ];

        $record = $parser->parse($json, 42, 100, 200);

        self::assertTrue($record->general?->isStreamable);
        self::assertTrue($record->videoTracks[0]->default);
        self::assertFalse($record->videoTracks[0]->forced);
        self::assertTrue($record->audioTracks[0]->default);
        self::assertFalse($record->audioTracks[0]->forced);
        self::assertFalse($record->textTracks[0]->default);
        self::assertTrue($record->textTracks[0]->forced);
    }

    public function testParseLeavesBooleanFlagsNullWhenAbsent(): void
    {
        $parser = new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());

        $json = [
            'media' => [
                'track' => [
                    ['@type' => 'Audio', 'ID' => '1'],
                    ['@type' => 'Text', 'ID' => '2'],
                ],
            ],
        ];

        $record = $parser->parse($json, 42, 100, 200);

        self::assertNull($record->audioTracks[0]->default);
        self::assertNull($record->audioTracks[0]->forced);
        self::assertNull($record->textTracks[0]->default);
        self::assertNull($record->textTracks[0]->forced);
    }

    /**
     * The common video and audio keys land in typed columns and leave misc. The file system
     * dates are dropped, and Lyrics stays in misc whole.
     */
    public function testPromotedKeysLandInColumnsAndFileDatesAreDropped(): void
    {
        $parser = new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());

        $json = [
            'media' => [
                'track' => [
                    [
                        '@type' => 'General', 'Format' => 'MPEG-4', 'Lyrics' => "Line one\nLine two",
                        'File_Created_Date' => '2024-12-01 13:21:07.611 UTC', 'File_Created_Date_Local' => '2024-12-01 08:21:07.611',
                        'File_Modified_Date' => '2024-12-01 13:21:07.611 UTC', 'File_Modified_Date_Local' => '2024-12-01 08:21:07.611',
                    ],
                    [
                        '@type' => 'Video', 'ID' => '1', 'BitRate_Mode' => 'VBR', 'BitRate_Maximum' => '4499968',
                        'BitRate_Nominal' => '10000000', 'BufferSize' => '31250000', 'FrameRate_Mode_Original' => 'VFR',
                        'FrameRate_Original' => '29.970', 'Stored_Width' => '688', 'Stored_Height' => '1088',
                        'Format_Settings_GOP' => 'M=4, N=90', 'Standard' => 'NTSC',
                    ],
                    [
                        '@type' => 'Audio', 'ID' => '2', 'BitRate_Minimum' => '32000',
                        'Encoded_Library_Settings' => '-m j -V 4 -q 3 -lowpass 20.5',
                    ],
                ],
            ],
        ];

        $record = $parser->parse($json, 42, 100, 200);
        $video = $record->videoTracks[0];
        $audio = $record->audioTracks[0];

        self::assertSame('VBR', $video->bitRateMode);
        self::assertSame(4499968, $video->bitRateMaximum);
        self::assertSame(10000000, $video->bitRateNominal);
        self::assertSame(31250000, $video->bufferSize);
        self::assertSame('VFR', $video->frameRateModeOriginal);
        self::assertSame(29.97, $video->frameRateOriginal);
        self::assertSame(688, $video->storedWidth);
        self::assertSame(1088, $video->storedHeight);
        self::assertSame('M=4, N=90', $video->formatSettingsGop);
        self::assertSame(['Standard' => 'NTSC'], $video->misc);
        self::assertSame(32000, $audio->bitRateMinimum);
        self::assertSame('-m j -V 4 -q 3 -lowpass 20.5', $audio->encodedLibrarySettings);
        self::assertSame([], $audio->misc);
        self::assertSame(['Lyrics' => "Line one\nLine two"], $record->general?->misc);
    }

    /**
     * A value its column cannot hold stays in misc, as a BufferSize listing two values does on
     * an MPEG-2 track. A blank value and an undetermined language leave misc as before.
     */
    public function testAValueItsColumnCannotHoldStaysInMisc(): void
    {
        $parser = new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());

        $json = [
            'media' => [
                'track' => [
                    ['@type' => 'General', 'Format' => 'MPEG-TS'],
                    ['@type' => 'Video', 'ID' => '1', 'BufferSize' => '30000000 / 30000000', 'Stored_Height' => '1088', 'Title' => '  ', 'Language' => 'und'],
                ],
            ],
        ];

        $video = $parser->parse($json, 42, 100, 200)->videoTracks[0];

        self::assertNull($video->bufferSize);
        self::assertSame(1088, $video->storedHeight);
        self::assertNull($video->language);
        self::assertSame(['BufferSize' => '30000000 / 30000000'], $video->misc);
    }

    /**
     * A number an integer column would change keeps its reported form in misc beside the
     * column, and a whole number written with decimals lands as it is.
     */
    public function testANumberAnIntegerColumnWouldChangeStaysInMisc(): void
    {
        $parser = new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());

        $json = [
            'media' => [
                'track' => [
                    ['@type' => 'General', 'Format' => 'Matroska'],
                    [
                        '@type' => 'Video', 'ID' => '1', 'BitRate_Maximum' => '4499968.5',
                        'BitRate_Nominal' => '99999999999999999999999', 'Stored_Width' => '688.000', 'Stored_Height' => 1088.0,
                    ],
                ],
            ],
        ];

        $video = $parser->parse($json, 42, 100, 200)->videoTracks[0];

        self::assertSame(688, $video->storedWidth);
        self::assertSame(1088, $video->storedHeight);
        self::assertSame(['BitRate_Maximum' => '4499968.5', 'BitRate_Nominal' => '99999999999999999999999'], $video->misc);
    }

    /**
     * The misc popularity-radar contract: a routed tag field is excluded from
     * `misc` ONLY when it actually landed in a mediainfo_music_tags row. A video-style file
     * with a lone Composer/Genre tag has no music signal, no music row is built, so
     * those fields MUST stay in `misc` (nothing else persists them).
     */
    public function testRoutedFieldsStayInMiscWhenNoMusicRowIsBuilt(): void
    {
        $parser = new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());

        $json = [
            'media' => [
                'track' => [
                    [
                        '@type'    => 'General',
                        'Format'   => 'Matroska',
                        'Title'    => 'Some Movie',
                        'Composer' => 'John Williams',
                        'Genre'    => 'Score',
                        'Director' => 'Someone',
                    ],
                ],
            ],
        ];

        $record = $parser->parse($json, 42, 100, 200);

        self::assertNull($record->music, 'a lone Composer/Genre tag is not a music signal');
        self::assertNotNull($record->general);
        self::assertSame('John Williams', $record->general->misc['Composer'] ?? null);
        self::assertSame('Score', $record->general->misc['Genre'] ?? null);
        self::assertSame('Someone', $record->general->misc['Director'] ?? null);
    }

    /**
     * The flip side: once a mediainfo_music_tags row IS built, the routed fields are excluded
     * from `misc` (they landed in the satellite / people pipeline), but a people field
     * nothing routes yet (Director) still rides the radar, and the acoustic fingerprint
     * is dropped from the stored extra unconditionally.
     */
    public function testRoutedFieldsLeaveMiscWhenMusicRowIsBuilt(): void
    {
        $parser = new MediaInfoJsonParser(self::createStub(LoggerInterface::class), new LanguageUtils(), new MusicTagNormalizer());

        $json = [
            'media' => [
                'track' => [
                    [
                        '@type'    => 'General',
                        'Format'   => 'FLAC',
                        'Album'    => 'The Big Room',
                        'Composer' => 'Marit Larsen',
                        'Genre'    => 'Pop',
                        'Director' => 'Someone',
                        'extra'    => [
                            'ACOUSTID_FINGERPRINT' => 'AQADtEmUaEkS',
                            'LYRICS'               => 'la la la',
                        ],
                    ],
                ],
            ],
        ];

        $record = $parser->parse($json, 42, 100, 200);

        self::assertNotNull($record->music);
        self::assertSame('The Big Room', $record->music->album);
        self::assertSame('Marit Larsen', $record->music->composer);
        self::assertNotNull($record->general);
        self::assertArrayNotHasKey('Album', $record->general->misc, 'routed to mediainfo_music_tags');
        self::assertArrayNotHasKey('Composer', $record->general->misc, 'routed to the people pipeline');
        self::assertArrayNotHasKey('Genre', $record->general->misc, 'routed to mediainfo_music_tags');
        self::assertSame('Someone', $record->general->misc['Director'] ?? null, 'unrouted people field stays on the radar');
        self::assertArrayNotHasKey('ACOUSTID_FINGERPRINT', $record->general->extra, 'the one genuine drop');
        self::assertSame('la la la', $record->general->extra['LYRICS'] ?? null, 'LYRICS is retained, deliberately un-column-ized');
    }
}
