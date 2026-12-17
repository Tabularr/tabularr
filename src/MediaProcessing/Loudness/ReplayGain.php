<?php

declare(strict_types=1);

namespace App\MediaProcessing\Loudness;

/**
 * ReplayGain 2.0 from loudness blocks: the gated loudness of ITU-R BS.1770, the gain that brings it
 * to the target, and the text each tag holds.
 *
 * A block's energy is 10 to the power of its loudness plus 0.691, over 10. The gate drops every
 * block quieter than -70 LUFS, then every block more than 10 LU quieter than the mean of the rest,
 * and the loudness is the mean energy of the blocks left, as a loudness again. An album pools the
 * blocks of all its files, so a long track weighs more than a short one, as rsgain and foobar2000
 * measure an album.
 */
final class ReplayGain
{
    /** The loudness ReplayGain 2.0 brings a track to, in LUFS. */
    public const float REFERENCE_LOUDNESS = -18.0;

    /** How far the R128 reference of Opus, -23 LUFS, lies below the ReplayGain reference. */
    public const float R128_OFFSET = 5.0;

    private const float ABSOLUTE_GATE = -70.0;

    private const float RELATIVE_GATE = 10.0;

    /**
     * The gated loudness of these blocks in LUFS, or null when no block passes the absolute gate,
     * as for a file of silence or one shorter than a block.
     *
     * @param list<float> $blocks
     */
    public static function gatedLoudness(array $blocks): ?float
    {
        $energies = [];
        foreach ($blocks as $block) {
            if ($block >= self::ABSOLUTE_GATE) {
                $energies[] = [$block, self::energy($block)];
            }
        }
        if ($energies === []) {
            return null;
        }
        $relative = self::loudnessOf(array_sum(array_column($energies, 1)) / count($energies)) - self::RELATIVE_GATE;
        $kept = array_column(array_filter($energies, static fn(array $pair): bool => $pair[0] >= $relative), 1);

        return $kept === [] ? null : self::loudnessOf(array_sum($kept) / count($kept));
    }

    /** The gain in dB that brings a loudness to the target. */
    public static function gain(float $loudness, float $target = self::REFERENCE_LOUDNESS): float
    {
        return $target - $loudness;
    }

    /** A gain as its tag holds it, such as `-6.20 dB`, with two decimals and no plus sign. */
    public static function gainText(float $gain): string
    {
        $rounded = round($gain, 2);

        return sprintf('%.2f dB', $rounded == 0.0 ? 0.0 : $rounded);
    }

    /** A peak as its tag holds it, a fraction of full scale with six decimals, such as `0.988556`. */
    public static function peakText(float $peak): string
    {
        return sprintf('%.6f', $peak);
    }

    /**
     * A gain as an Opus R128 tag holds it: a whole number of 256ths of a dB, measured from the R128
     * reference of -23 LUFS, which lies 5 dB below the ReplayGain reference, within the 16 bits the
     * tag takes.
     */
    public static function r128Text(float $gain): string
    {
        $q78 = (int) round(($gain - self::R128_OFFSET) * 256);

        return (string) max(-32768, min(32767, $q78));
    }

    private static function energy(float $loudness): float
    {
        return 10 ** (($loudness + 0.691) / 10);
    }

    private static function loudnessOf(float $energy): float
    {
        return -0.691 + 10 * log10($energy);
    }
}
