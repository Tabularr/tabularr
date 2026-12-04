<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagNameSmartCaseConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Cleanup options combine without changing a name when they are off. */
final class TagNameSmartCaseConverterTest extends TestCase
{
    /** @return array<string, array{string, bool, bool, bool, string}> */
    public static function cases(): array
    {
        return [
            'all off' => ['dont-dl-x265', false, false, true, 'dont-dl-x265'],
            'separators only' => ['dont-dl-x265', true, false, true, 'dont dl x265'],
            'smart case only' => ['dont-dl-x265', false, true, false, 'Dont-DL-x265'],
            'short words uppercase' => ['dont-dl-x265', false, true, true, 'Dont-DL-x265'],
            'combined' => ['dont-dl-x265', true, true, true, 'Dont DL x265'],
            'underscore combined' => ['upgradinatorr_upgrade', true, true, true, 'Upgradinatorr Upgrade'],
            'two letters kept uppercase' => ['nf', false, true, true, 'NF'],
            'known abbreviation without short option' => ['nf', false, true, false, 'NF'],
            'three letters kept uppercase' => ['added_by_pmm', true, true, true, 'Added By PMM'],
            'known abbreviations with vowels' => ['hdr_api', true, true, true, 'HDR API'],
            'four letters keep smart case' => ['psst', false, true, true, 'Psst'],
            'y counts as a vowel' => ['no-dual-audio-by-yh', true, true, true, 'No Dual Audio By Yh'],
            'vowel-free words among words' => ['do_upgrade-hq-tv', true, true, true, 'Do Upgrade HQ TV'],
            'separator run' => ['--huntarr__missing-', true, true, true, 'Huntarr Missing'],
            'contraction' => ["don't_encode", true, true, true, "Don't Encode"],
            'unicode' => ['été_élan', true, true, false, 'Été Élan'],
            'cyrillic' => ['ПРИВЕТ_МИР', true, true, false, 'Привет Мир'],
            'brands disabled' => ['IPHONE_hbo_X265', false, false, true, 'IPHONE_hbo_X265'],
            'brands disabled with separator cleanup' => ['IPHONE_hbo_X265', true, false, true, 'IPHONE hbo X265'],
            'unknown short abbreviation off' => ['pmm', false, true, false, 'Pmm'],
            'unknown short abbreviation on' => ['pmm', false, true, true, 'PMM'],
            'whole tokens only' => ['iphonecase_hbomaximum_macbookcase', true, true, false, 'Iphonecase Hbomaximum Macbookcase'],
            'ordinary prefix words' => ['machine_macaroni_mackerel_macrophage', true, true, false, 'Machine Macaroni Mackerel Macrophage'],
            'ordinary acronym substrings' => ['maximum_dtsound_dvdish', true, true, false, 'Maximum Dtsound Dvdish'],
            'ordinary network substrings' => ['abcde_absolute_nbcnews_mgmish', true, true, false, 'Abcde Absolute Nbcnews Mgmish'],
            'network separators retained' => ['abc_abs-cbn_bbc_mgm_a24', false, true, false, 'ABC_ABS-CBN_BBC_MGM_A24'],
            'network separators cleaned' => ['abc_abs-cbn_bbc_mgm_a24', true, true, false, 'ABC ABS CBN BBC MGM A24'],
            'network case disabled' => ['abc_ABS-cbn_MGM', false, false, true, 'abc_ABS-cbn_MGM'],
            'network case disabled with cleanup' => ['abc_ABS-cbn_MGM', true, false, true, 'abc ABS cbn MGM'],
            'straight possessives' => ["MCDONALD'S_IPHONE'S", true, true, false, "McDonald's iPhone's"],
            'curly possessives' => ['MCDONALD’S_YOUTUBE’S', true, true, false, 'McDonald’s YouTube’s'],
            'punctuation retained' => ['(youtube),[hbo]+iphone/dvd', false, true, false, '(YouTube),[HBO]+iPhone/DVD'],
            'release details' => ['amzn.web-dl.ddp5.1.x265.2160p.hdr10+', false, true, false, 'AMZN.WEB-DL.DDP5.1.x265.2160p.HDR10+'],
            'resolutions and channels' => ['720P_1080I_2160P_4k_8K_AAC2.0_DTS5.1', true, true, false, '720p 1080i 2160p 4K 8K AAC2.0 DTS5.1'],
        ];
    }

    #[DataProvider('cases')]
    public function testOptions(
        string $name,
        bool $separators,
        bool $smartCase,
        bool $keepShortUpper,
        string $expected,
    ): void {
        self::assertSame($expected, (new TagNameSmartCaseConverter())->convert($name, $separators, $smartCase, $keepShortUpper));
    }

    /** @return iterable<string, array{string, string}> */
    public static function knownNames(): iterable
    {
        $names = [
            'IMDb', 'iPhone', 'iPad', 'iOS', 'iMac', 'eBay', 'eBook', 'easyJet',
            'YouTube', 'LinkedIn', 'PayPal', 'MasterCard', 'PowerPoint', 'FedEx',
            'PlayStation', 'WordPerfect', 'PostScript', 'DreamWorks', 'TikTok',
            'AirDrop', 'OneDrive', 'GitHub', 'JavaScript', 'McDonald', 'MacBook', 'McAfee',
            'AMZN', 'HBO', 'DSNY', 'DSNP', 'DVD', 'HULU', 'DTS', 'HMAX', 'IQIYI', 'MAX', 'PCOK',
            'ATVP', 'PMTP', 'NF', 'HBOM', 'HDTV', 'UHD', 'HDR', 'SDR', 'DV', 'HEVC', 'AVC',
            'AAC', 'AC3', 'EAC3', 'DDP', 'FLAC', 'TrueHD', 'BluRay', 'REMUX', 'WEB', 'DL',
            'WEBRip', 'DVDRip', 'BDRip', 'BDRemux', 'HDRip', 'x264', 'x265',
            'ABC', 'ABS', 'ABSCBN', 'AMC', 'BBC', 'BET', 'CBC', 'CBN', 'CBS', 'CNBC',
            'CNN', 'CTV', 'CW', 'ESPN', 'ESPN2', 'FOX', 'FX', 'FXX', 'GMA', 'GTV',
            'HGTV', 'HLN', 'ITV', 'JTBC', 'KBS', 'MBC', 'MSNBC', 'MTV', 'NATGEO', 'NBC',
            'NGC', 'NHK', 'PBS', 'SBS', 'SYFY', 'TBS', 'TCM', 'TLC', 'TNT', 'TV5', 'TVB', 'VH1',
            'A24', 'IFC', 'MAPPA', 'MGM', 'RKO', 'STX', 'TMS', 'UCP', 'UGC', 'WB', 'WBD',
        ];
        foreach ($names as $name) {
            yield $name . ' lower' => [strtolower($name), $name];
            yield $name . ' upper' => [strtoupper($name), $name];
            yield $name . ' canonical' => [$name, $name];
        }
    }

    #[DataProvider('knownNames')]
    public function testKnownSpellingsOverrideInputCaseAndTheShortWordOption(string $input, string $expected): void
    {
        $converter = new TagNameSmartCaseConverter();
        self::assertSame($expected, $converter->convert($input, false, true, false));
        self::assertSame($expected, $converter->convert($input, false, true, true));
    }

    public function testSmartCaseIsIdempotent(): void
    {
        $converter = new TagNameSmartCaseConverter();
        $converted = $converter->convert('iphone_amzn_MCDONALD’S_4k_web-dl_x265_PMM', true, true, true);
        self::assertSame('iPhone AMZN McDonald’s 4K WEB DL x265 PMM', $converted);
        self::assertSame($converted, $converter->convert($converted, true, true, true));
    }
}
