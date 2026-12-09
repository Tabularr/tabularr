<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Release;

use App\Library\Release\ReleaseFacts;
use App\Library\Release\ReleaseFactsParser;
use App\MediaInfo\ServarrQuality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReleaseFactsParserTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function fixtureCases(): iterable
    {
        $json = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/release-facts-parser.json');
        self::assertIsString($json);
        $cases = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($cases);

        foreach ($cases as $fixture) {
            $case = self::stringKeyedArray($fixture);
            $filename = $case['filename'] ?? null;
            self::assertIsString($filename);
            yield $filename => [$filename, $case];
        }
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('fixtureCases')]
    public function testFixture(string $filename, array $expected): void
    {
        $facts = (new ReleaseFactsParser())->parse($filename);

        self::assertSame($expected['source'], $facts->source);
        self::assertSame($expected['resolution'], $facts->resolution);
        self::assertSame($expected['quality_name'], $facts->qualityName);
        self::assertSame($expected['streaming_service'], $facts->streamingService);
        self::assertSame($expected['release_group'], $facts->releaseGroup);
        self::assertSame($expected['edition'], $facts->edition);
        self::assertSame($expected['proper'], $facts->proper);
        self::assertSame($expected['repack'], $facts->repack);
        self::assertSame($expected['version'], $facts->version);
    }

    /** @return iterable<string, array{string, array<string, list<string>>}> */
    public static function retiredReadings(): iterable
    {
        yield 'an episode title after a tag block' => ['Show - S01E04 - [HDTV-1080p][x265] - Reunion.mkv', ['release_group' => ['Reunion']]];
        yield 'a dotted episode title' => ['Show - S01E04 - [HDTV-1080p][x265] - Reunion.Part.mkv', ['release_group' => ['Reunion']]];
        yield 'no source or resolution, so it never was a group' => ['Show - S01E04 - [x265] - Reunion.mkv', []];
        yield 'a spaced group with no tag block is still one' => ['Show S01E01 1080p WEBDL - LAZY.mkv', []];
        yield 'the last part of a hyphenated group' => ['Show - S01E04 - [Bluray-1080p] - Crisis -Team-subs.mkv', ['release_group' => ['subs']]];
        yield 'a bracketed group, whose episode number versions 1 to 5 read as the group' => ['[Team-subs] Show - 04 [1080p].mkv', ['release_group' => ['04']]];
        yield 'a group after a codec, which version 1 read as the present one does' => ['Film [DVD][x265] -x265-THC.mkv', []];
        yield 'a group beside an audio codec, which no version cut wrongly' => ['Film [DVD] -DTS-THC.mkv', []];
        yield '4K as a group' => ['Film WEB-DL-4K.mkv', ['release_group' => ['4K'], 'quality_name' => ['WEBDL']]];
        yield 'a source with 4K' => ['Film [Bluray] [UHD] Remux-LAZY.mkv', ['quality_name' => ['Bluray']]];
        yield 'a source with a p form' => ['Film.2160p.UHD.BluRay-LAZY.mkv', []];
        yield 'a DVD, whose quality name is the source alone' => ['Film [DVD]-LAZY.mkv', []];
        yield 'an episode title before the quality tag of a Sonarr name' => ['Show (2019) - S02E04 - Return [HDTV-1080p].mkv', ['release_group' => ['Return']]];
        yield 'a dotted episode title before the quality tag' => ['Show (2019) - S02E05 - Part.Two [WEBDL-1080p].mkv', ['release_group' => ['Part']]];
        yield 'a group after the quality tag stays' => ['Show (2019) - S02E04 - Return [HDTV-1080p]-LAZY.mkv', []];
    }

    /** @param array<string, list<string>> $expected */
    #[DataProvider('retiredReadings')]
    public function testItKnowsWhatEarlierVersionsReadWrongly(string $filename, array $expected): void
    {
        self::assertSame($expected, (new ReleaseFactsParser())->retiredReadings($filename));
    }

    /** A value the present parser reads from a name is not one it retired there. */
    public function testNoPresentReadingIsARetiredOne(): void
    {
        $parser = new ReleaseFactsParser();
        foreach (self::fixtureCases() as [$filename]) {
            foreach ($parser->retiredReadings($filename) as $field => $values) {
                self::assertNotContains($parser->parse($filename)->value($field), $values, $filename . ' ' . $field);
            }
        }
        self::assertSame(7, ReleaseFactsParser::VERSION, 'A raise adds what the new version stops reading to retiredReadings(), and its cases to this test.');
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function groupsAfterACodec(): iterable
    {
        yield 'x265' => ['Film (2003) [DVD][AC3 2.0][8bit][x265] -x265-THC.mkv', 'THC'];
        yield 'a bit depth' => ['Film (2016) [Bluray-1080p][10bit][x265] -10bit-HDS.mkv', 'HDS'];
        yield 'an episode' => ['Show (2010) - S00E01 - [HDTV-720p][x265] - Breakdown -x265-BMF.mkv', 'BMF'];
        yield 'a scene name' => ['Show.S01E01.1080p.WEB-DL.H264-x265-BMF.mkv', 'BMF'];
        yield 'a codec and nothing after it' => ['Film [DVD] -x265.mkv', null];
        yield 'two codecs' => ['Film [DVD] -x265-10bit.mkv', null];
        yield 'a hyphenated group after a codec' => ['Film [DVD] -x265-Team-subs.mkv', null];
        yield 'an audio codec' => ['Film [DVD] -DTS-THC.mkv', null];
        yield 'a source' => ['Film [1080p] -WEB-THC.mkv', null];
        yield 'a group that starts like a codec' => ['Film [DVD] -x265GROUP.mkv', 'x265GROUP'];
        yield 'a hyphenated group' => ['Film [DVD] -Team-subs.mkv', 'Team-subs'];
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function sonarrNames(): iterable
    {
        yield 'an episode title before the quality tag' => ['Show (2019) - S02E04 - Return [HDTV-1080p].mkv', null];
        yield 'a dotted episode title before the quality tag' => ['Show (2019) - S02E05 - Part.Two [WEBDL-1080p].mkv', null];
        yield 'a group joined after the quality tag' => ['Show (2019) - S02E04 - Return [HDTV-1080p]-LAZY.mkv', 'LAZY'];
        yield 'a bracketed group' => ['Show (2019) - S02E04 - Return [HDTV-1080p][LAZY].mkv', 'LAZY'];
        yield 'a spaced group after the quality' => ['Show S01E01 1080p WEBDL - LAZY.mkv', 'LAZY'];
        yield 'a bracketed group before an episode number' => ['[Team-subs] Show - 04 [1080p].mkv', 'Team-subs'];
    }

    /**
     * Sonarr's default naming puts the episode title before the quality tag, so the spaced
     * `- Title` form is read as a group only after a source or a resolution, and a group comes
     * from a trailing `-GROUP` or a bracketed tag, never from the title part of the name.
     */
    #[DataProvider('sonarrNames')]
    public function testAnEpisodeTitleOfASonarrNameIsNoGroup(string $filename, ?string $group): void
    {
        self::assertSame($group, (new ReleaseFactsParser())->parse($filename)->releaseGroup);
    }

    #[DataProvider('groupsAfterACodec')]
    public function testAGroupAfterACodecIsTheGroupAlone(string $filename, ?string $group): void
    {
        self::assertSame($group, (new ReleaseFactsParser())->parse($filename)->releaseGroup);
    }


    /** A song is named after its track, so nothing of its name is a release fact. */
    /**
     * A repack or rerip is read the way Sonarr's and Radarr's quality parsers read one, with or
     * without a single digit after it, and a proper only as the whole word, because their parsers
     * read `PROPER2` as no proper.
     *
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function revisions(): iterable
    {
        yield 'REPACK' => ['Show.S01E01.REPACK.1080p.WEB-DL-GRP.mkv', true, false];
        yield 'REPACK2' => ['Show.S01E01.REPACK2.1080p.WEB-DL-GRP.mkv', true, false];
        yield 'Repack3 in brackets' => ['Show - S01E01 - Title [Repack3][WEBDL-1080p].mkv', true, false];
        yield 'repack9 with spaces' => ['Film 2001 repack9 1080p BluRay-GRP.mkv', true, false];
        yield 'RERIP' => ['Show.S01E01.RERIP.720p.HDTV-GRP.mkv', true, false];
        yield 'RERIP2 between underscores' => ['Show_S01E01_RERIP2_720p_HDTV-GRP.mkv', true, false];
        yield 'PROPER' => ['Show.S01E01.PROPER.720p.HDTV-GRP.mkv', false, true];
        yield 'PROPER2 is no proper to Sonarr or Radarr' => ['Show.S01E01.PROPER2.720p.HDTV-GRP.mkv', false, false];
        yield 'REPACK10 is no repack, because the digit is one' => ['Show.S01E01.REPACK10.720p.HDTV-GRP.mkv', false, false];
        yield 'a word that starts with repack' => ['Show.S01E01.Repacked.Goods.720p.HDTV-GRP.mkv', false, false];
    }

    #[DataProvider('revisions')]
    public function testARepackAndAProperAreReadAsSonarrAndRadarrReadThem(string $filename, bool $repack, bool $proper): void
    {
        $facts = (new ReleaseFactsParser())->parse($filename);

        self::assertSame([$repack, $proper], [$facts->repack, $facts->proper]);
    }

    public function testAMusicFilesNameIsNoReleaseName(): void
    {
        $parser = new ReleaseFactsParser();
        foreach (['Merry-Go-Round.mp3', '07 - Proper Heartbreak.FLAC', '01 - Love Is Not Enough (Hybrid Minds remix).m4a', '05 - DVD.opus', '03 - 6IE.CR.mp3', '405 - Afx237 V7.mp3'] as $name) {
            self::assertEquals(ReleaseFacts::empty(), $parser->parse($name), $name);
        }
        self::assertSame('NTb', $parser->parse('Show.S01E01.1080p.WEB-DL-NTb.mkv')->releaseGroup);
    }

    public function testPerRunStreamingServiceListCanNarrowTheParser(): void
    {
        $parser = new ReleaseFactsParser();

        self::assertSame('nf', $parser->parse('Show.NF.WEBDL-1080p.mkv', ['nf'])->streamingService);
        self::assertNull($parser->parse('Show.NF.WEBDL-1080p.mkv', ['dsnp'])->streamingService);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function wordCodeNames(): iterable
    {
        yield 'a word code among tags in brackets' => ['Show (2023) - S01E01 - [CMv2 MAX][WEBDL-1080p][AAC 2.0][x265] - Pilot -NTb.mkv', 'max'];
        yield 'a word code alone in brackets' => ['Show (2025) - S01E01 - [IP][WEBDL-1080p][AAC 2.0][x265] - The Attack -RAWR.mkv', 'ip'];
        yield 'a word code with a version in brackets' => ['Show (2020) - S01E02 - [MAX v2][WEBDL-1080p][x265].mkv', 'max'];
        yield 'a word code before the WEB source' => ['Show.S01E01.1080p.NOW.WEB-DL.DDP5.1.H.264-GROUP.mkv', 'now'];
        yield 'a word code before WEBDL in a spaced name' => ['Show - S01E01 - iT WEBDL-1080p.mkv', 'it'];
        yield 'a word in an episode title' => ['The Banker (2019) - S01E07 - [WEBDL-1080p][AAC 2.0][x265] - IT officer Young Joon -HoneyG.mkv', null];
        yield 'a word in a shouted episode title' => ['Invincible (2021) - S03E01 - [WEBDL-1080p][EAC3 5.1][x265] - YOURE NOT LAUGHING NOW -FLUX.mkv', null];
        yield 'a title that is the word' => ['Max (2023) - S01E01 - [WEBDL-1080p][x265] - Pilot.mkv', null];
        yield 'a language code joined by plus signs' => ['Show (2020) - S01E01 - [CMv1][HDTV-1080p][x265][EN+ES+IT+PT] - Pilot.mkv', null];
        yield 'a scene name with the word in its title' => ['Red.Notice.2021.1080p.BluRay.x264-GROUP.mkv', null];
        yield 'a code that is no word reads anywhere' => ['Show (2023) - S01E01 - [WEBDL-1080p] - Pilot TVING -GRP.mkv', 'tving'];
    }

    /**
     * A code that is also a word or a language code is read only where it stands as a tag, so an
     * episode title or a list of audio languages gives no streaming service.
     */
    #[DataProvider('wordCodeNames')]
    public function testAWordCodeIsReadOnlyWhereItStandsAsATag(string $filename, ?string $service): void
    {
        self::assertSame($service, (new ReleaseFactsParser())->parse($filename)->streamingService);
    }

    /** Every code added on 2026-11-30 that Tabularr did not know before is read from a name. */
    public function testTheAddedPlatformsAreRead(): void
    {
        $parser = new ReleaseFactsParser();
        foreach (['DMM-TV' => 'dmm-tv', 'U-NEXT' => 'u-next', 'B-Global' => 'b-global', 'friDay' => 'friday', 'MyCANAL' => 'mycanal', 'SALTO' => 'salto', '4OD' => '4od', 'HIDIVE' => 'hidive', 'Wavve' => 'wavve'] as $tag => $code) {
            self::assertSame($code, $parser->parse('Show (2024) - S01E01 - [CMv2 ' . $tag . '][WEBDL-1080p][x265] - Pilot -GRP.mkv')->streamingService, $tag);
        }
    }

    /** @return array<string, mixed> */
    private static function stringKeyedArray(mixed $value): array
    {
        self::assertIsArray($value);

        $row = [];
        foreach ($value as $key => $item) {
            self::assertIsString($key);
            $row[$key] = $item;
        }

        return $row;
    }

    /** @return iterable<string, array{?int, ?int, ?int}> */
    public static function pictureSizes(): iterable
    {
        yield 'nothing known' => [null, null, null];
        yield 'zero size' => [0, 0, null];
        yield 'UHD' => [3840, 2160, 2160];
        yield 'cropped UHD' => [3840, 1600, 2160];
        yield 'full HD' => [1920, 1080, 1080];
        yield 'cropped full HD' => [1920, 800, 1080];
        yield 'slightly short full HD' => [1916, 1076, 1080];
        yield '4:3 HD' => [1440, 1080, 1080];
        yield 'height alone' => [null, 1080, 1080];
        yield 'HD' => [1280, 720, 720];
        yield 'PAL' => [720, 576, 576];
        yield 'NTSC' => [720, 480, 480];
        yield 'small' => [640, 360, 480];
    }

    #[DataProvider('pictureSizes')]
    public function testAPictureSizeIsRatedAtTheResolutionAQualityNameUses(?int $width, ?int $height, ?int $expected): void
    {
        self::assertSame($expected, ServarrQuality::resolution($width, $height));
    }

    public function testAPictureResolutionFillsInOnlyForASourceWithoutOne(): void
    {
        $parser = new ReleaseFactsParser();

        self::assertSame('Bluray-1080p Remux', $parser->parse('Film BluRay REMUX.mkv', [], 1080)->qualityName);
        self::assertSame('WEBRip-2160p', $parser->parse('Show S01E01 WEBRip.mkv', [], 2160)->qualityName);
        self::assertSame('HDTV-720p', $parser->parse('Show S01E01 HDTV-720p.mkv', [], 1080)->qualityName);
        self::assertNull($parser->parse('Show S01E01.mkv', [], 1080)->resolution);
    }
}
