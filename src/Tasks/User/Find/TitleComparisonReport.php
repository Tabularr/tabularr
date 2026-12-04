<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Core\Utils\BitrateFormatter;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PlaybackClock;
use App\Tasks\Batch\Results\FileReport;

/** Words the measurements and reference sets used by title and season finders. */
final class TitleComparisonReport
{
    /**
     * Says how far an abnormal episode sits from its season's average, or names both when
     * the season has no average to measure against.
     *
     * @param 'bitrate'|'filesize'|'duration' $metric
     */
    public static function deviation(string $metric, float $value, float $reference): FileReport
    {
        $label = match ($metric) {
            'bitrate' => 'Bitrate',
            'filesize' => 'Size',
            'duration' => 'Duration',
        };
        $prefix = $label . ' ' . self::measurement($metric, $value) . ', ';
        $season = "the season's " . self::measurement($metric, $reference);
        if ($reference <= 0) {
            return FileReport::summary($prefix . 'compared with ' . $season);
        }
        $deviation = self::percent(abs($value - $reference) / $reference * 100);

        return FileReport::summary($prefix . $deviation . '% ' . ($value < $reference ? 'under' : 'over') . ' ' . $season);
    }

    /**
     * A measurement as the reports show it, such as "4.2 Mb/s", "1.4 GB" or "0:42:10".
     *
     * @param 'bitrate'|'filesize'|'duration' $metric
     */
    public static function measurement(string $metric, float $value): string
    {
        return match ($metric) {
            'bitrate' => BitrateFormatter::format((int) $value),
            'filesize' => (new ByteFormatter())->format((int) $value),
            'duration' => PlaybackClock::format($value),
        };
    }

    /** A percentage with no trailing zeros, such as "12.5". */
    public static function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.');
    }

    /**
     * Names the ordered language layout without collapsing repeated tracks.
     *
     * @param list<string> $codes
     */
    public static function layout(LanguageUtils $languages, array $codes): string
    {
        $names = array_map(static fn(string $code): string => $languages->displayName($code) ?: 'Undetermined', $codes);
        if ($names === []) {
            return 'No audio';
        }
        $last = array_pop($names);
        return $names === [] ? $last : implode(', ', $names) . (count($names) > 1 ? ',' : '') . ' and ' . $last;
    }

    /**
     * Makes one tag per value in the reference set.
     *
     * @param list<string> $labels
     * @return list<array{text: string}>
     */
    public static function tags(array $labels): array
    {
        return array_map(static fn(string $label): array => ['text' => $label], $labels);
    }
}
