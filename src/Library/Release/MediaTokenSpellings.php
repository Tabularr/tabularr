<?php

declare(strict_types=1);

namespace App\Library\Release;

/**
 * The canonical spellings of release, codec, service and brand words in media names.
 *
 * The tag sync's smart case and the bulk rename's title case both read this list, and the
 * bulk rename dialog receives it through {@see self::vocabulary()} so the preview spells
 * words the way the worker does.
 */
final class MediaTokenSpellings
{
    /** The spelling of each known word, keyed by its lowercase form. */
    private const array SPELLINGS = [
        'a24' => 'A24',
        'aac' => 'AAC',
        'abc' => 'ABC',
        'abs' => 'ABS',
        'abscbn' => 'ABSCBN',
        'ac3' => 'AC3',
        'airdrop' => 'AirDrop',
        'amc' => 'AMC',
        'amzn' => 'AMZN',
        'api' => 'API',
        'atvp' => 'ATVP',
        'av1' => 'AV1',
        'avc' => 'AVC',
        'bbc' => 'BBC',
        'bcore' => 'BCORE',
        'bd' => 'BD',
        'bdremux' => 'BDRemux',
        'bdrip' => 'BDRip',
        'bet' => 'BET',
        'bluray' => 'BluRay',
        'bravia' => 'BRAVIA',
        'brrip' => 'BRRip',
        'cbc' => 'CBC',
        'cbn' => 'CBN',
        'cbr' => 'CBR',
        'cbs' => 'CBS',
        'cnbc' => 'CNBC',
        'cnn' => 'CNN',
        'cr' => 'CR',
        'ctv' => 'CTV',
        'cw' => 'CW',
        'dd' => 'DD',
        'ddp' => 'DDP',
        'dl' => 'DL',
        'dovi' => 'DoVi',
        'dreamworks' => 'DreamWorks',
        'dsnp' => 'DSNP',
        'dsny' => 'DSNY',
        'dts' => 'DTS',
        'dv' => 'DV',
        'dvd' => 'DVD',
        'dvdrip' => 'DVDRip',
        'eac3' => 'EAC3',
        'easyjet' => 'easyJet',
        'ebay' => 'eBay',
        'ebook' => 'eBook',
        'espn' => 'ESPN',
        'espn2' => 'ESPN2',
        'fedex' => 'FedEx',
        'flac' => 'FLAC',
        'fox' => 'FOX',
        'fps' => 'FPS',
        'fx' => 'FX',
        'fxx' => 'FXX',
        'github' => 'GitHub',
        'gma' => 'GMA',
        'gtv' => 'GTV',
        'h264' => 'H264',
        'h265' => 'H265',
        'hbo' => 'HBO',
        'hbom' => 'HBOM',
        'hd' => 'HD',
        'hdr' => 'HDR',
        'hdr10' => 'HDR10',
        'hdrip' => 'HDRip',
        'hdtv' => 'HDTV',
        'hevc' => 'HEVC',
        'hfr' => 'HFR',
        'hgtv' => 'HGTV',
        'hln' => 'HLN',
        'hmax' => 'HMAX',
        'hulu' => 'HULU',
        'ifc' => 'IFC',
        'imac' => 'iMac',
        'imdb' => 'IMDb',
        'ios' => 'iOS',
        'ipad' => 'iPad',
        'iphone' => 'iPhone',
        'iqiyi' => 'IQIYI',
        'itunes' => 'iTunes',
        'itv' => 'ITV',
        'javascript' => 'JavaScript',
        'jtbc' => 'JTBC',
        'kbs' => 'KBS',
        'linkedin' => 'LinkedIn',
        'macbook' => 'MacBook',
        'mappa' => 'MAPPA',
        'mastercard' => 'MasterCard',
        'max' => 'MAX',
        'mbc' => 'MBC',
        'mcafee' => 'McAfee',
        'mcdonald' => 'McDonald',
        'mgm' => 'MGM',
        'mp3' => 'MP3',
        'mpeg' => 'MPEG',
        'msnbc' => 'MSNBC',
        'mtv' => 'MTV',
        'natgeo' => 'NATGEO',
        'nbc' => 'NBC',
        'nf' => 'NF',
        'ngc' => 'NGC',
        'nhk' => 'NHK',
        'onedrive' => 'OneDrive',
        'paypal' => 'PayPal',
        'pbs' => 'PBS',
        'pcok' => 'PCOK',
        'playstation' => 'PlayStation',
        'pmtp' => 'PMTP',
        'postscript' => 'PostScript',
        'powerpoint' => 'PowerPoint',
        'remux' => 'REMUX',
        'rko' => 'RKO',
        'sbs' => 'SBS',
        'sd' => 'SD',
        'sdr' => 'SDR',
        'stx' => 'STX',
        'syfy' => 'SYFY',
        'tbs' => 'TBS',
        'tcm' => 'TCM',
        'tiktok' => 'TikTok',
        'tlc' => 'TLC',
        'tms' => 'TMS',
        'tnt' => 'TNT',
        'truehd' => 'TrueHD',
        'tv' => 'TV',
        'tv5' => 'TV5',
        'tvb' => 'TVB',
        'ucp' => 'UCP',
        'ugc' => 'UGC',
        'uhd' => 'UHD',
        'vbr' => 'VBR',
        'vh1' => 'VH1',
        'viki' => 'VIKI',
        'vp9' => 'VP9',
        'wb' => 'WB',
        'wbd' => 'WBD',
        'web' => 'WEB',
        'webdl' => 'WEBDL',
        'webrip' => 'WEBRip',
        'wordperfect' => 'WordPerfect',
        'x264' => 'x264',
        'x265' => 'x265',
        'youtube' => 'YouTube',
    ];

    /** Audio codecs whose spelling carries a channel count written after it, as in `DDP5`. */
    private const array AUDIO_CODECS = ['aac', 'ac3', 'eac3', 'ddp', 'dd', 'dts', 'flac', 'truehd'];

    /** The spelling of one lowercase word from the list alone, or null when it has none. */
    public static function known(string $word): ?string
    {
        return self::SPELLINGS[$word] ?? null;
    }

    /**
     * The spelling of one lowercase word, or null when no rule knows it.
     *
     * A listed word takes its spelling, an audio codec followed by digits takes the codec's
     * spelling, a resolution such as `1080p` stays lowercase and `4k` or `8k` becomes uppercase.
     */
    public static function spell(string $word): ?string
    {
        if (isset(self::SPELLINGS[$word])) {
            return self::SPELLINGS[$word];
        }
        if (preg_match('/^(' . implode('|', self::AUDIO_CODECS) . ')([0-9]+)$/', $word, $audio) === 1) {
            return self::SPELLINGS[$audio[1]] . $audio[2];
        }
        if (preg_match('/^[0-9]{3,4}[pi]$/', $word) === 1) {
            return $word;
        }
        if (preg_match('/^[48]k$/', $word) === 1) {
            return strtoupper($word);
        }
        return null;
    }

    /**
     * The list and the codec names as data for the JavaScript rename preview.
     *
     * @return array{spellings: array<string, string>, audioCodecs: list<string>}
     */
    public static function vocabulary(): array
    {
        return ['spellings' => self::SPELLINGS, 'audioCodecs' => self::AUDIO_CODECS];
    }
}
