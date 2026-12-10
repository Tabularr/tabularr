<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;

/**
 * The single authority that names a picture's resolution from its width and height, as Tabularr
 * shows it everywhere: in the Resolution column and its filters and styles, in track titles, and as
 * the bare resolution tag Rename from MediaInfo writes into a name. Nothing else turns a size into a
 * label, which `ResolutionLabelsComeFromTheAuthorityTest` guards. A quality name that Sonarr or
 * Radarr reads is the one exception, and {@see ServarrQuality} translates it by their own rule.
 *
 * A picture is judged by its lines: its shorter side, or its longer side scaled to 16:9 when that
 * is more, so a 1920x804 crop counts the 1080 lines of the frame it was cut from, a 1440x1080
 * pillarboxed picture its 1080 lines, and a portrait 1080x1920 picture the same as a landscape one.
 * The label is the tier nearest those lines, measured as a ratio, so 1916x1076 is 1080p and 800x450
 * is 480p. The boundary between two tiers is their geometric mean.
 *
 * A picture no wider than a DVD's 720 columns with more lines than 480 and fewer than 576 was scaled
 * from a DVD, such as a 720x540 or 704x528 square-pixel encode, and its lines say nothing of its
 * source. Its frame rate does: 25 or 50 frames a second is PAL, which has 576 lines, and any other
 * rate is NTSC, which has 480. A picture of fewer lines than the lowest tier is SD.
 *
 * {@see label()} and {@see labelSql()} are one rule in two forms, which
 * `VideoResolutionTest::testTheSqlFormGivesThePhpFormsLabelOverAGridOfSizes()` proves equal.
 */
final class VideoResolution
{
    /**
     * Each tier's label by its lines, highest first.
     *
     * @var array<string, int>
     */
    private const array TIERS = [
        '8K'    => 4320,
        '5K'    => 2880,
        '4K'    => 2160,
        '1440p' => 1440,
        '1080p' => 1080,
        '900p'  => 900,
        '720p'  => 720,
        '576p'  => 576,
        '540p'  => 540,
        '480p'  => 480,
        '360p'  => 360,
        '240p'  => 240,
        '144p'  => 144,
    ];

    /** The label of a picture of fewer lines than the lowest tier. */
    public const string BELOW_EVERY_TIER = 'SD';

    /**
     * Every label, highest first, with the catch-all last.
     *
     * @var list<string>
     */
    public const array LABELS = ['8K', '5K', '4K', '1440p', '1080p', '900p', '720p', '576p', '540p', '480p', '360p', '240p', '144p', self::BELOW_EVERY_TIER];

    /**
     * The longest side the rule reads, far past the largest picture, so a damaged file that reports
     * a side near the largest whole number is the highest tier rather than a sum too large to hold.
     */
    private const int LONGEST_SIDE = 1 << 32;

    /** The widest a DVD's picture is stored. */
    private const int DVD_COLUMNS = 720;

    /** The lines of an NTSC picture. */
    private const int NTSC_LINES = 480;

    /** The lines of a PAL picture. */
    private const int PAL_LINES = 576;

    /**
     * The frame rates of PAL, rounded to whole frames.
     *
     * @var list<int>
     */
    private const array PAL_FRAME_RATES = [25, 50];

    /**
     * The label of a picture of `$width` by `$height` at `$frameRate` frames a second, or null when
     * it has neither a width nor a height. One side alone is judged by itself.
     */
    public static function label(?int $width, ?int $height, ?float $frameRate = null): ?string
    {
        $width = min(max(0, $width ?? 0), self::LONGEST_SIDE);
        $height = min(max(0, $height ?? 0), self::LONGEST_SIDE);
        if ($width === 0 && $height === 0) {
            return null;
        }
        $lines = self::sixteenthLines($width, $height);
        if (max($width, $height) <= self::DVD_COLUMNS && $lines > 16 * self::NTSC_LINES && $lines < 16 * self::PAL_LINES) {
            return $frameRate !== null && in_array((int) round($frameRate), self::PAL_FRAME_RATES, true) ? '576p' : '480p';
        }
        foreach (self::lowestSixteenths() as $label => $lowest) {
            if ($lines >= $lowest) {
                return $label;
            }
        }

        return self::BELOW_EVERY_TIER;
    }

    /** The label of one video track. */
    public static function ofTrack(MediaInfoVideo $track): ?string
    {
        return self::label($track->width, $track->height, $track->frameRate);
    }

    /** The label of a file's main video stream, {@see MainVideoStream::of()}, or null when it has none. */
    public static function ofRecord(MediaInfoRecord $record): ?string
    {
        $track = MainVideoStream::of($record);

        return $track === null ? null : self::ofTrack($track);
    }

    /**
     * The SQL form of {@see label()} over the expressions that give a track's width, height, and
     * frame rate, NULL for a track with neither a width nor a height.
     */
    public static function labelSql(string $width, string $height, string $frameRate): string
    {
        $w = "MAX(COALESCE({$width}, 0), 0)";
        $h = "MAX(COALESCE({$height}, 0), 0)";
        $lines = "(CASE WHEN {$w} = 0 THEN 16 * {$h} WHEN {$h} = 0 THEN 9 * {$w} ELSE MAX(16 * MIN({$w}, {$h}), 9 * MAX({$w}, {$h})) END)";
        $palRates = implode(', ', self::PAL_FRAME_RATES);
        $parts = [
            "WHEN {$w} = 0 AND {$h} = 0 THEN NULL",
            'WHEN MAX(' . $w . ', ' . $h . ') <= ' . self::DVD_COLUMNS . " AND {$lines} > " . (16 * self::NTSC_LINES) . " AND {$lines} < " . (16 * self::PAL_LINES)
                . " THEN CASE WHEN ROUND({$frameRate}) IN ({$palRates}) THEN '576p' ELSE '480p' END",
        ];
        foreach (self::lowestSixteenths() as $label => $lowest) {
            // Every label is a TIERS key, digits and ASCII letters, so it goes into the literal as it stands.
            $parts[] = "WHEN {$lines} >= {$lowest} THEN '{$label}'";
        }

        return 'CASE ' . implode(' ', $parts) . " ELSE '" . self::BELOW_EVERY_TIER . "' END";
    }

    /**
     * The form a label takes as a resolution tag in a file name, such as 2160p for 4K, or null for
     * the catch-all and for a text that is no label.
     */
    public static function nameTag(string $label): ?string
    {
        $lines = self::lines($label);

        return $lines === null ? null : $lines . 'p';
    }

    /** The lines of a label's tier, such as 2160 for 4K, or null for the catch-all and for a text that is no label. */
    public static function lines(string $label): ?int
    {
        return self::TIERS[$label] ?? null;
    }

    /**
     * Every resolution tag a file name can carry, highest first.
     *
     * @return list<string>
     */
    public static function nameTags(): array
    {
        return array_map(static fn(int $lines): string => $lines . 'p', array_values(self::TIERS));
    }

    /**
     * The lines at each boundary the rule draws, between two tiers and at each edge of the DVD band,
     * for a test to probe either side of.
     *
     * @return list<int>
     */
    public static function boundaryLines(): array
    {
        $lines = [self::NTSC_LINES, self::PAL_LINES];
        foreach (self::lowestSixteenths() as $lowest) {
            $lines[] = intdiv($lowest, 16);
        }

        return $lines;
    }

    /** The picture's lines in sixteenths, so a width scaled to 16:9 stays a whole number. */
    private static function sixteenthLines(int $width, int $height): int
    {
        if ($width === 0) {
            return 16 * $height;
        }
        if ($height === 0) {
            return 9 * $width;
        }

        return max(16 * min($width, $height), 9 * max($width, $height));
    }

    /**
     * The fewest lines, in sixteenths, each tier takes, highest tier first: the geometric mean of
     * its lines and the next tier's, rounded up, and the lowest tier's own lines.
     *
     * @return array<string, int>
     */
    private static function lowestSixteenths(): array
    {
        /** @var array<string, int>|null $lowest */
        static $lowest = null;
        if ($lowest !== null) {
            return $lowest;
        }
        $labels = array_keys(self::TIERS);
        $lowest = [];
        foreach ($labels as $i => $label) {
            $below = $labels[$i + 1] ?? null;
            $lowest[$label] = $below === null
                ? 16 * self::TIERS[$label]
                : (int) ceil(16 * sqrt(self::TIERS[$label] * self::TIERS[$below]));
        }

        return $lowest;
    }
}
