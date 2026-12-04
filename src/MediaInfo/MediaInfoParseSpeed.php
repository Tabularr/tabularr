<?php

declare(strict_types=1);

namespace App\MediaInfo;

/**
 * How much of each file mediainfo reads, the stored values of
 * `mediainfo_general_tracks.parse_speed`.
 *
 * Each case is a value of mediainfo's own `ParseSpeed` option, and `Standard` is mediainfo's
 * default. {@see DetailedMediaInfoMode} decides which level a read uses, and
 * docs/MEDIAINFO_PARSE_SPEED.md records what each level reads and why only these two are used.
 */
enum MediaInfoParseSpeed: string
{
    /**
     * The stored fields `Fast` reads differently from `Standard`, from the lab library's 3,092
     * Matroska files read by mediainfo 26.01 on 2026-11-17, most often first. The share of those
     * files is for docs/MEDIAINFO_PARSE_SPEED.md only, because it depends on the library, and
     * the settings page shows the rest. Other formats read the same at both speeds, apart from
     * an MP3's Encoded Library, which `Fast` often reads more completely.
     *
     * @var list<array{track: string, field: string, fast: string, share: string}>
     */
    public const array FAST_DIFFERENCES = [
        ['track' => 'Audio', 'field' => 'Video Delay', 'fast' => 'Empty', 'share' => '10%'],
        ['track' => 'Video', 'field' => 'Frame Rate Mode', 'fast' => 'CFR read as VFR, or VFR as CFR', 'share' => '9%'],
        ['track' => 'Video', 'field' => 'Delay and Delay Source', 'fast' => 'Empty', 'share' => '9%'],
        ['track' => 'Video', 'field' => 'Frame Rate Num and Den', 'fast' => 'Empty, or filled where a detailed read leaves them empty', 'share' => '5.5%'],
        ['track' => 'Audio', 'field' => 'Delay and Delay Source', 'fast' => 'Empty', 'share' => '1.6%'],
        ['track' => 'Audio', 'field' => 'Format Commercial If Any', 'fast' => 'Empty, such as no Dolby Digital or DTS-HD Master Audio', 'share' => '1.3%'],
        ['track' => 'Audio', 'field' => 'Channel Layout and Channel Positions', 'fast' => 'Empty', 'share' => '1%'],
        ['track' => 'Audio', 'field' => 'Service Kind', 'fast' => 'Empty, so a commentary track is not marked as one', 'share' => '0.7%'],
        ['track' => 'Audio', 'field' => 'Compression Mode', 'fast' => 'Empty, or Lossy for a lossless track', 'share' => '0.6%'],
        ['track' => 'Audio', 'field' => 'Format Additional Features', 'fast' => 'Empty, so DTS-HD MA reads as DTS', 'share' => '0.6%'],
        ['track' => 'Video', 'field' => 'Frame Rate and Frame Count', 'fast' => 'Empty, on the track and the file', 'share' => '0.5%'],
        ['track' => 'Audio', 'field' => 'Bit Rate', 'fast' => 'The DTS core\'s rate instead of the whole track\'s', 'share' => '0.4%'],
        ['track' => 'Video', 'field' => 'HDR Format', 'fast' => 'Dolby Vision without its HDR10 fallback', 'share' => '0.2%'],
        ['track' => 'Audio', 'field' => 'Format', 'fast' => 'TrueHD for TrueHD Atmos', 'share' => '0.2%'],
    ];

    /** Container headers only, about 166 KB per mkv against 5.2 MB at `Standard`. */
    case Fast = '0';

    case Standard = '0.5';

    /**
     * The level that reads a file's Detailed MediaInfo. docs/MEDIAINFO_PARSE_SPEED.md "The
     * level of the detailed read" records why no lower level stands in for it.
     */
    public static function detailed(): self
    {
        return self::Standard;
    }

    /** The stored value as a case, or `Standard` for a value no case spells. */
    public static function fromStored(string $value): self
    {
        return self::tryFrom(trim($value)) ?? self::Standard;
    }

    /**
     * The arguments that select this speed. `Standard` adds none, so the default command
     * stays the one mediainfo has always been given.
     *
     * @return list<string>
     */
    public function arguments(): array
    {
        return $this === self::Standard ? [] : ['--ParseSpeed=' . $this->value];
    }
}
