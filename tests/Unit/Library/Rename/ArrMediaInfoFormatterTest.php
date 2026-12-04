<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\ArrMediaInfoFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArrMediaInfoFormatterTest extends TestCase
{
    public function testVideoCodecMapsAvcToX264(): void
    {
        self::assertSame('x264', ArrMediaInfoFormatter::videoCodec('AVC', 'avc1', 'x264', 'Show.mkv'));
        self::assertSame('x265', ArrMediaInfoFormatter::videoCodec('HEVC', 'hev1', 'x265', 'Show.mkv'));
        self::assertSame('h264', ArrMediaInfoFormatter::videoCodec('AVC', 'avc1', null, 'Show.h264.mkv'));
        self::assertSame('AV1', ArrMediaInfoFormatter::videoCodec('AV1', null, null, 'Show.mkv'));
    }

    public function testAudioCodecMapsEac3AndAtmos(): void
    {
        self::assertSame('EAC3', ArrMediaInfoFormatter::audioCodec('E-AC-3', null, 'ec-3', null, null));
        self::assertSame('EAC3 Atmos', ArrMediaInfoFormatter::audioCodec('E-AC-3', null, 'ec+3', 'JOC', null));
        self::assertSame('TrueHD', ArrMediaInfoFormatter::audioCodec('MLP FBA', null, null, null, null));
        self::assertSame('DTS-HD MA', ArrMediaInfoFormatter::audioCodec('DTS', 'DTS-HD MA', null, null, null));
        self::assertSame('AC3', ArrMediaInfoFormatter::audioCodec('AC-3', null, null, null, null));
    }

    /** DTS profiles keep the filename labels Sonarr and Radarr use. */
    #[DataProvider('dtsProfiles')]
    public function testDtsProfiles(string $profile, string $expected): void
    {
        self::assertSame($expected, ArrMediaInfoFormatter::audioCodec('DTS', $profile, null, null, null));
        self::assertSame($expected, ArrMediaInfoFormatter::audioCodec('dts', strtolower($profile), null, null, null));
        self::assertSame($expected, ArrMediaInfoFormatter::audioCodec('DTS', null, null, $profile, null));
        self::assertSame($expected, ArrMediaInfoFormatter::audioCodec('DTS', null, null, null, $profile));
    }

    /** @return array<string, array{string, string}> */
    public static function dtsProfiles(): array
    {
        return [
            'express probe' => ['Express', 'DTS Express'],
            'express' => ['DTS Express', 'DTS Express'],
            'x' => ['DTS:X', 'DTS-X'],
            'master audio' => ['DTS-HD MA', 'DTS-HD MA'],
            'high resolution' => ['DTS-HD HRA', 'DTS-HD HRA'],
            'extended surround' => ['DTS-ES', 'DTS-ES'],
            '96/24' => ['DTS 96/24', 'DTS 96/24'],
            'core' => ['DTS', 'DTS'],
            'master audio core' => ['MA / Core', 'DTS-HD MA'],
            'high resolution core' => ['HRA / Core', 'DTS-HD HRA'],
            'extended surround core' => ['ES / Core', 'DTS-ES'],
            'express core' => ['Express / Core', 'DTS Express'],
            '96/24 core' => ['96/24 / Core', 'DTS 96/24'],
        ];
    }

    public function testAudioChannelsFormatsLayout(): void
    {
        self::assertSame('5.1', ArrMediaInfoFormatter::audioChannels(6, null));
        self::assertSame('7.1', ArrMediaInfoFormatter::audioChannels(8, null));
        self::assertSame('5.1', ArrMediaInfoFormatter::audioChannels(6, '5.1(side)'));
        self::assertSame('', ArrMediaInfoFormatter::audioChannels(null, null));
    }

    public function testHdrTypePrefersDolbyVisionCombinations(): void
    {
        self::assertSame('DV HDR10Plus', ArrMediaInfoFormatter::videoDynamicRangeType('Dolby Vision / HDR10+'));
        self::assertSame('DV HDR10', ArrMediaInfoFormatter::videoDynamicRangeType('Dolby Vision / HDR10'));
        self::assertSame('HDR10', ArrMediaInfoFormatter::videoDynamicRangeType('HDR10'));
        self::assertSame('HDR', ArrMediaInfoFormatter::videoDynamicRange('HDR10'));
        self::assertSame('', ArrMediaInfoFormatter::videoDynamicRangeType(null));
    }

    public function testLanguageTokenSkipsEnglishOnlyUnlessAll(): void
    {
        self::assertSame('', ArrMediaInfoFormatter::languageToken(['EN'], true, true));
        self::assertSame('[EN]', ArrMediaInfoFormatter::languageToken(['EN'], false, true));
        self::assertSame('[EN+JA]', ArrMediaInfoFormatter::languageToken(['en', 'JA', 'und'], false, true));
    }

    /** Pins encoder precedence, scene spellings and missing video formats. */
    #[DataProvider('videoShapes')]
    public function testVideoShapes(?string $format, ?string $codec, ?string $library, string $scene, string $expected): void
    {
        self::assertSame($expected, ArrMediaInfoFormatter::videoCodec($format, $codec, $library, $scene));
    }

    /** @return array<string, array{?string, ?string, ?string, string, string}> */
    public static function videoShapes(): array
    {
        return [
            'missing' => [null, 'x264', 'x264', 'Film.AVC.mkv', ''],
            'blank' => [' ', null, null, 'Film.mkv', ''],
            'avc default' => ['AVC', 'V_MPEG4/ISO/AVC', null, 'Film.mkv', 'x264'],
            'avc scene' => ['AVC', null, null, 'Film.AVC.mkv', 'AVC'],
            'avc encoder precedence' => ['AVC', null, ' X264 core ', 'Film.AVC.mkv', 'x264'],
            'avc codec id' => ['unknown', 'X264', null, 'Film.h264.mkv', 'h264'],
            'avc scene x264' => ['AVC', null, null, 'Film.x264.mkv', 'x264'],
            'avc embedded format' => ['MPEG-4 AVC', null, null, 'Film.mkv', 'x264'],
            'hevc default' => ['HEVC', 'V_MPEGH/ISO/HEVC', null, 'Film.mkv', 'x265'],
            'hevc scene' => ['HEVC', null, null, 'Film.HEVC.mkv', 'HEVC'],
            'hevc h265' => ['HEVC', null, null, 'Film.h265.mkv', 'h265'],
            'hevc x265' => ['HEVC', null, null, 'Film.x265.mkv', 'x265'],
            'hevc encoder precedence' => ['HEVC', null, ' X265 core ', 'Film.HEVC.mkv', 'x265'],
            'hevc codec id' => ['unknown', 'X265', null, 'Film.mkv', 'x265'],
            'hevc embedded format' => ['MPEG-H HEVC', null, null, 'Film.mkv', 'x265'],
            'av1' => ['av1', null, null, 'Film.mkv', 'AV1'],
            'vc dash' => ['VC-1', null, null, 'Film.mkv', 'VC1'],
            'vc bare' => ['vc1', null, null, 'Film.mkv', 'VC1'],
            'mpeg2' => ['MPEG-2 Video', null, null, 'Film.mkv', 'MPEG2'],
            'mpeg video' => ['MPEG Video', null, null, 'Film.mkv', 'MPEG2'],
            'vp7' => ['vp7', null, null, 'Film.mkv', 'VP7'],
            'vp8' => ['vp8', null, null, 'Film.mkv', 'VP8'],
            'vp9' => ['vp9', null, null, 'Film.mkv', 'VP9'],
            'wmv' => ['WMV3', null, null, 'Film.mkv', 'WMV'],
            'unknown' => [' CineForm ', null, null, 'Film.mkv', 'CineForm'],
        ];
    }

    /** Pins audio family aliases, extension flags and absent metadata. */
    #[DataProvider('audioShapes')]
    public function testAudioShapes(?string $format, ?string $profile, ?string $codec, ?string $extra, ?string $commercial, string $expected): void
    {
        self::assertSame($expected, ArrMediaInfoFormatter::audioCodec($format, $profile, $codec, $extra, $commercial));
    }

    /** @return array<string, array{?string, ?string, ?string, ?string, ?string, string}> */
    public static function audioShapes(): array
    {
        return [
            'missing' => [null, null, null, null, null, ''],
            'blank' => [' ', null, 'thd+', 'Atmos', null, ''],
            'truehd codec' => ['TrueHD', null, 'THD+', null, null, 'TrueHD Atmos'],
            'mlp atmos' => ['MLP FBA', null, null, 'Atmos', null, 'TrueHD Atmos'],
            'truehd commercial' => ['TrueHD', null, null, null, 'Dolby Atmos', 'TrueHD Atmos'],
            'truehd plain' => ['TrueHD', null, null, null, null, 'TrueHD'],
            'mlp plain' => ['MLP FBA', null, null, null, null, 'TrueHD'],
            'eac3 codec' => ['EAC3', null, 'EC+3', null, null, 'EAC3 Atmos'],
            'eac3 joc' => ['E-AC-3', null, null, 'JOC', null, 'EAC3 Atmos'],
            'eac3 profile' => ['EAC3', 'Atmos', null, null, null, 'EAC3 Atmos'],
            'eac3 plain' => ['EAC3', null, null, null, null, 'EAC3'],
            'eac3 embedded' => ['Dolby E-AC-3', null, null, null, null, 'EAC3'],
            'ac3 dash' => ['AC-3', null, null, null, null, 'AC3'],
            'ac3 bare' => ['AC3', null, null, null, null, 'AC3'],
            'dts x colon' => ['DTS', 'DTS:X MA', null, null, null, 'DTS-X'],
            'dts x dash' => ['DTS', null, null, 'DTS-X', null, 'DTS-X'],
            'dts x bare' => ['DTS', null, null, null, 'DTSX', 'DTS-X'],
            'dts master' => ['DTS', 'Master Audio', null, null, null, 'DTS-HD MA'],
            'dts ma' => ['DTS', 'MA', null, null, null, 'DTS-HD MA'],
            'dts hra' => ['DTS', 'HRA', null, null, null, 'DTS-HD HRA'],
            'dts high resolution' => ['DTS', null, null, 'High Resolution', null, 'DTS-HD HRA'],
            'dts es' => ['DTS', 'ES', null, null, null, 'DTS-ES'],
            'dts core' => ['DTS', null, null, null, null, 'DTS'],
            'flac' => ['flac', null, null, null, null, 'FLAC'],
            'aac' => ['aac', null, null, null, null, 'AAC'],
            'aac sbr' => ['AAC', null, 'A_AAC/MPEG4/LC/SBR', null, null, 'HE-AAC'],
            'mp3' => ['MPEG Audio', 'Layer 3', null, null, null, 'MP3'],
            'mp2' => ['MPEG Audio', null, null, null, null, 'MP2'],
            'opus' => ['OPUS', null, null, null, null, 'Opus'],
            'pcm' => ['LPCM', null, null, null, null, 'PCM'],
            'vorbis' => ['vorbis', null, null, null, null, 'Vorbis'],
            'unknown' => [' WMA ', null, null, null, null, 'WMA'],
        ];
    }

    /** Pins explicit positions before channel counts and empty count defaults. */
    #[DataProvider('channelShapes')]
    public function testChannelShapes(?int $channels, ?string $positions, string $expected): void
    {
        self::assertSame($expected, ArrMediaInfoFormatter::audioChannels($channels, $positions));
    }

    /** @return array<string, array{?int, ?string, string}> */
    public static function channelShapes(): array
    {
        return [
            'missing' => [null, null, ''], 'zero' => [0, null, ''], 'negative' => [-1, null, ''],
            'mono' => [1, null, '1.0'], 'stereo' => [2, null, '2.0'], '2.1' => [3, null, '2.1'],
            'quad' => [4, null, '4.0'], 'five' => [5, null, '5.0'], '5.1' => [6, null, '5.1'],
            '6.1' => [7, null, '6.1'], '7.1' => [8, null, '7.1'], 'ten' => [10, null, '10.0'],
            'positions without count' => [null, '7.1(wide)', '7.1'],
            'positions override' => [8, '5.1(side)', '5.1'],
            'nondecimal positions' => [2, 'Front: L R', '2.0'],
        ];
    }

    /** Pins HDR combinations, SDR and missing HDR fields. */
    #[DataProvider('hdrShapes')]
    public function testHdrShapes(?string $format, string $expected): void
    {
        self::assertSame([$expected, $expected === '' ? '' : 'HDR'], [
            ArrMediaInfoFormatter::videoDynamicRangeType($format), ArrMediaInfoFormatter::videoDynamicRange($format),
        ]);
    }

    /** @return array<string, array{?string, string}> */
    public static function hdrShapes(): array
    {
        return [
            'missing' => [null, ''], 'empty' => ['', ''], 'sdr' => ['SDR', ''],
            'dv hdr10plus' => ['Dolby Vision / HDR10+', 'DV HDR10Plus'],
            'dv hdr10' => ['Dolby Vision / HDR10', 'DV HDR10'],
            'dv hlg' => ['Dolby Vision / HLG', 'DV HLG'], 'dv' => ['DV', 'DV'],
            'dolby vision' => ['Dolby Vision', 'DV'], 'hdr10plus' => ['HDR10Plus', 'HDR10Plus'],
            'hdr10+' => ['HDR10+', 'HDR10Plus'], 'hdr10' => ['HDR10', 'HDR10'],
            'hlg' => ['HLG', 'HLG'], 'pq' => ['PQ', 'PQ'], 'generic hdr' => ['HDR', 'HDR'],
        ];
    }

    /** Pins the eight bit default for missing or unusable bit depths. */
    #[DataProvider('bitDepths')]
    public function testBitDepths(?int $depth, string $expected): void
    {
        self::assertSame($expected, ArrMediaInfoFormatter::videoBitDepth($depth));
    }

    /** @return array<string, array{?int, string}> */
    public static function bitDepths(): array
    {
        return ['missing' => [null, '8'], 'zero' => [0, '8'], 'negative' => [-1, '8'], 'ten' => [10, '10'], 'twelve' => [12, '12']];
    }
    /** Language tokens retain distinct known codes and omit an empty list. */
    public function testLanguageTokensTrimDeduplicateAndDropUnknownCodes(): void
    {
        self::assertSame('[EN+JA]', ArrMediaInfoFormatter::languageToken([' en ', 'EN', ' ja ', '', 'UN', 'UND'], false, true));
        self::assertSame('EN+JA', ArrMediaInfoFormatter::languageToken(['EN', 'JA'], false, false));
        self::assertSame('', ArrMediaInfoFormatter::languageToken(['', 'UN', 'UND', ' '], false, true));
        self::assertSame('', ArrMediaInfoFormatter::languageToken([], false, false));
        self::assertSame('', ArrMediaInfoFormatter::languageToken([' en ', 'EN'], true, false));
    }

    /** Codec aliases accept lowercase formats without changing channel layout precedence. */
    public function testCodecFamiliesIgnoreFormatCase(): void
    {
        self::assertSame('x264', ArrMediaInfoFormatter::videoCodec('avc', null, null, 'Film.mkv'));
        self::assertSame('x265', ArrMediaInfoFormatter::videoCodec('hevc', null, null, 'Film.mkv'));
        self::assertSame('EAC3', ArrMediaInfoFormatter::audioCodec('e-ac-3', null, null, null, null));
        self::assertSame('AC3', ArrMediaInfoFormatter::audioCodec('ac3', null, null, null, null));
        self::assertSame('2.0', ArrMediaInfoFormatter::audioChannels(2, 'Speakers: 5.1'));
    }

}
