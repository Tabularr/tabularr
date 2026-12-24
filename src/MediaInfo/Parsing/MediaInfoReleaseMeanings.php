<?php

declare(strict_types=1);

namespace App\MediaInfo\Parsing;

/**
 * Gives a track of a MediaInfo answer the meanings Tabularr stores, whichever release read the file.
 *
 * MediaInfo 26.12 changed what two groups of fields say, and a library holds rows that older releases
 * read beside rows that 26.12 reads, because a file is read again only when it changes. A filter or a
 * file name template would then treat two files of one kind differently, so an answer of 26.12 is
 * turned back into what every release before it gave:
 *
 * - The General Format of an MP4 family file is the name of its brand, such as `MP4` or `QuickTime`,
 *   where it was `MPEG-4`, and a MOV file no longer says QuickTime in Format_Profile.
 * - The width and the height of a video turned by a quarter are swapped, with every size beside them,
 *   and its aspect ratios are inverted, so they describe the picture as a player shows it. They
 *   described the picture as the file stores it, as ffprobe does, whose answer stands in for
 *   MediaInfo's where MediaInfo reads nothing.
 * - The Rotation of a picture turned counterclockwise is negative, where it was counted clockwise from
 *   0 to 360.
 *
 * Measured on Windows with 26.10 and 26.12 on files FFmpeg 9.1 and mkvmerge 104.0 wrote.
 */
final class MediaInfoReleaseMeanings
{
    /** The first release that gives a picture's size as a player shows it. */
    private const string SIZES_AS_SHOWN_SINCE = '26.12';

    /** The Format of an MP4 family file in every release before 26.12, which FfprobeVocabulary gives too. */
    private const string MP4_FAMILY = 'MPEG-4';

    /** The brand names 26.12 gives as the Format of an MP4 family file. */
    private const array MP4_BRANDS = ['MP4', 'QuickTime', 'HEIF', 'Motion JPEG 2000'];

    /** The brand every release before 26.12 named in Format_Profile. */
    private const string QUICKTIME = 'QuickTime';

    /** Each width with its height, which 26.12 swaps together. */
    private const array SIZES = [
        'Width'               => 'Height',
        'Width_Original'      => 'Height_Original',
        'Width_CleanAperture' => 'Height_CleanAperture',
        'Stored_Width'        => 'Stored_Height',
        'Sampled_Width'       => 'Sampled_Height',
        'Active_Width'        => 'Active_Height',
    ];

    /** The aspect ratios 26.12 inverts, but for the display aspect ratio, which the size gives exactly. */
    private const array RATIOS = [
        'PixelAspectRatio', 'PixelAspectRatio_Original', 'PixelAspectRatio_CleanAperture',
        'DisplayAspectRatio_Original', 'DisplayAspectRatio_CleanAperture', 'Active_DisplayAspectRatio',
    ];

    /**
     * The General track with the Format, and for a MOV file the Format_Profile, of the releases before 26.12.
     *
     * @param array<string, mixed> $track
     * @return array<string, mixed>
     */
    public static function general(array $track): array
    {
        $brand = $track['Format'] ?? null;
        if (!in_array($brand, self::MP4_BRANDS, true)) {
            return $track;
        }
        $track['Format'] = self::MP4_FAMILY;
        if ($brand === self::QUICKTIME && ($track['Format_Profile'] ?? '') === '') {
            $track['Format_Profile'] = self::QUICKTIME;
        }

        return $track;
    }

    /**
     * The video track with its sizes as the file stores them and its rotation counted clockwise from 0
     * to 360.
     *
     * @param array<string, mixed> $track
     * @param ?string $version The MediaInfoLib release that gave the answer.
     * @return array<string, mixed>
     */
    public static function video(array $track, ?string $version): array
    {
        $rotation = $track['Rotation'] ?? null;
        if (!is_numeric($rotation)) {
            return $track;
        }
        $degrees = (float) $rotation;
        if ($degrees < 0.0) {
            $track['Rotation'] = self::decimal($degrees + 360.0);
        }
        // The bounds are MediaInfo's own, so a size is turned back exactly where it was turned.
        if ($version === null || version_compare($version, self::SIZES_AS_SHOWN_SINCE, '<') || abs($degrees) < 45.0 || abs($degrees) > 135.0) {
            return $track;
        }

        return self::asStored($track);
    }

    /**
     * @param array<string, mixed> $track
     * @return array<string, mixed>
     */
    private static function asStored(array $track): array
    {
        $shown = $track;
        foreach (self::SIZES as $width => $height) {
            unset($track[$width], $track[$height]);
            if (isset($shown[$height])) {
                $track[$width] = $shown[$height];
            }
            if (isset($shown[$width])) {
                $track[$height] = $shown[$width];
            }
        }
        foreach (self::RATIOS as $ratio) {
            $track = self::inverted($track, $ratio);
        }

        $width = $track['Width'] ?? null;
        $height = $track['Height'] ?? null;
        $pixel = $track['PixelAspectRatio'] ?? '1';
        if (!isset($track['DisplayAspectRatio']) || !is_numeric($width) || !is_numeric($height) || !is_numeric($pixel) || (float) $height <= 0.0) {
            return self::inverted($track, 'DisplayAspectRatio');
        }
        $track['DisplayAspectRatio'] = self::decimal((float) $width * (float) $pixel / (float) $height);

        return $track;
    }

    /**
     * @param array<string, mixed> $track
     * @return array<string, mixed>
     */
    private static function inverted(array $track, string $ratio): array
    {
        $value = $track[$ratio] ?? null;
        if (is_numeric($value) && (float) $value > 0.0) {
            $track[$ratio] = self::decimal(1.0 / (float) $value);
        }

        return $track;
    }

    /** A number as MediaInfo writes one, with three decimals. */
    private static function decimal(float $value): string
    {
        return number_format($value, 3, '.', '');
    }
}
