<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Dvd;

use App\Core\Process\WindowsLongPath;

/**
 * Finds the languages and the colors of a VOB file's VobSub tracks in the IFO file of its title set
 * beside it, as in a DVD folder copied whole, where `VTS_01_0.IFO` belongs to `VTS_01_1.VOB` and the
 * VOB files after it.
 *
 * The IFO belongs to the VOB when every unit of video at the start of the VOB says it lies where the
 * IFO's own map lists one, so a VOB of another disc, or one written again since, is never read with
 * the wrong colors.
 *
 * The class is not final so a test of a task can answer for a VOB it does not make.
 */
class DvdFolder
{
    private const string KEPT_IN = 'A DVD keeps the language and the colors of its subtitles in ';

    /** Whether the file is a VOB file, the only kind an IFO file describes. */
    public static function isVob(string $extension): bool
    {
        return strtolower($extension) === 'vob';
    }

    /**
     * The VobSub tracks a VOB file holds, each with its language and colors, or the sentence that
     * says why they are not known. The VOB is read up to the first picture of every track the IFO
     * lists for it, and to its end where it holds none of one of them.
     */
    public function subtitlesOf(string $vobPath): DvdSubtitles
    {
        $name = basename($vobPath);
        if (preg_match('/^(?:VTS_\d{2}_0|VIDEO_TS)\.VOB$/i', $name) === 1) {
            return new DvdSubtitles([], 'This VOB file holds the menus of a DVD, so its pictures are marks on the menus\' buttons and not subtitles.');
        }
        if (preg_match('/^(VTS_\d{2})_[1-9]\.VOB$/i', $name, $match) !== 1) {
            return new DvdSubtitles([], self::KEPT_IN . 'an IFO file beside the VOB file, such as VTS_01_0.IFO for VTS_01_1.VOB, and no such file is beside this one.');
        }
        $ifoName = strtoupper($match[1]) . '_0.IFO';
        $ifoPath = self::beside($vobPath, $match[1]);
        if ($ifoPath === null) {
            return new DvdSubtitles([], self::KEPT_IN . 'its IFO file, and ' . $ifoName . ' is not beside the VOB file.');
        }
        $bytes = @file_get_contents(WindowsLongPath::forPhp($ifoPath), length: DvdTitleSetInfo::LARGEST_FILE + 1);
        $info = $bytes === false ? null : DvdTitleSetInfo::of($bytes);
        if ($info === null) {
            return new DvdSubtitles([], self::KEPT_IN . 'its IFO file, but ' . $ifoName . ' beside the VOB file is damaged or cannot be read.');
        }
        $vob = @fopen(WindowsLongPath::forPhp($vobPath), 'rb');
        if ($vob === false) {
            return new DvdSubtitles([], 'Tabularr could not open the VOB file.');
        }
        try {
            return self::read($vob, $info, $ifoName);
        } finally {
            fclose($vob);
        }
    }

    /** @param resource $vob */
    private static function read($vob, DvdTitleSetInfo $info, string $ifoName): DvdSubtitles
    {
        $first = null;
        foreach (DvdVobPacks::openingUnits($vob) as $place => $sector) {
            $first ??= $sector - $place;
            if ($sector - $place !== $first || $first < 0 || !$info->hasUnitAt($sector)) {
                $first = null;
                break;
            }
        }
        if ($first === null) {
            return new DvdSubtitles([], self::KEPT_IN . 'its IFO file, but ' . $ifoName . ' beside the VOB file belongs to another VOB file.');
        }
        $sectors = intdiv((int) (fstat($vob)['size'] ?? 0), DvdVobPacks::PACK_BYTES);
        $listed = $info->subtitlesOf($first, $first + $sectors - 1);
        if ($listed === []) {
            return new DvdSubtitles([], self::KEPT_IN . 'its IFO file, but ' . $ifoName . ' lists no subtitles for this VOB file.');
        }
        $held = [];
        foreach (DvdVobPacks::subtitles($vob, array_keys($listed)) as [$substream, , $time]) {
            if ($time !== null) {
                $held[$substream] = true;
                if (count($held) === count($listed)) {
                    break;
                }
            }
        }

        return new DvdSubtitles(array_values(array_intersect_key($listed, $held)));
    }

    /** The path of the title set's IFO file, in whichever case its name is written, or null when none is beside the VOB. */
    private static function beside(string $vobPath, string $titleSet): ?string
    {
        foreach (array_unique([$titleSet, strtoupper($titleSet), strtolower($titleSet)]) as $stem) {
            foreach (['_0.IFO', '_0.ifo'] as $end) {
                $path = dirname($vobPath) . '/' . $stem . $end;
                if (is_file(WindowsLongPath::forPhp($path))) {
                    return $path;
                }
            }
        }

        return null;
    }
}
