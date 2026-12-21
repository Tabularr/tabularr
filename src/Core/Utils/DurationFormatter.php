<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\ScriptTaskApi;

/**
 * The text of a span of time a person reads, in one named style for each kind of span, beside
 * {@see DateFormatter}, which writes the instants. JavaScript writes the same text through
 * `app/count-formatter`, and both test suites read `tests/Fixtures/duration-formats.json`.
 *
 * - {@see elapsed()} is how long a run or a stage took, as "45s", "3m 7s", or "1h 05m".
 * - {@see remaining()} is the rough time a run has left, as "~3m left".
 * - {@see runtime()} is the length of a movie or an episode, as "57m", "2h", or "1h 02m".
 * - {@see exact()} is a file's length to the second, as the file's details show it, "1h 02m 3s".
 * - {@see position()} is a place in a media file as a player shows it, as "22:31" or "1:02:03".
 * - {@see styled()} is a media table column's own style for a span, such as the Duration column's
 *   HH:MM:SS, "01:02:03", or its minutes, "62.05 min".
 * - {@see alertLabel()} is a span in an alert label of New Subtitles, as "41 s", "4 min 4 s", or
 *   "41 min", short enough for the 20 characters CODING_STANDARDS "Alert labels" gives a label,
 *   and {@see alertLabelCoarse()} its whole-minute form.
 * - {@see words()} is a duration in a sentence or a log line, as "1 minute 10 seconds", the one
 *   form every duration a scan shows or logs takes, so a person never reads "70 s" in one line
 *   and "2 min" in the next. {@see measuredWords()} and {@see waitingWords()} are its forms for a
 *   measured time and a wait, and {@see offsetWords()} its form for how far a subtitle's lines
 *   are off or moved.
 *
 * `PlaybackClock`, which script tasks call, writes its positions through this class.
 *
 * The minutes after an hour always have two digits, because a span that long stands in rows a
 * person compares, and "1h 4m" next to "1h 12m" misreads at a glance. A time a file format
 * dictates, such as a subtitle cue's `00:01:02,345` or a chapter's `00:01:02.000000000`, is that
 * format's own and is written where the format is, which `DurationTextMustUseFormatterRule`
 * names.
 */
#[ScriptTaskApi('The one way Tabularr words a span of time.')]
final class DurationFormatter
{
    /** How long something took, from whole seconds: "0s", "45s", "3m 7s", "1h 05m". */
    public static function elapsed(int $seconds): string
    {
        $seconds = max(0, $seconds);
        if ($seconds < 60) {
            return $seconds . 's';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . 'm ' . ($seconds % 60) . 's';
        }

        return intdiv($seconds, 3600) . 'h ' . self::twoDigits(intdiv($seconds, 60) % 60) . 'm';
    }

    /** A file's exact length to the second, "45s", "31m 2s", or "1h 02m 3s", or an empty string for an unknown length or one under half a second. */
    public static function exact(?float $seconds): string
    {
        $total = (int) round((float) $seconds);
        if ($total <= 0) {
            return '';
        }
        if ($total < 3600) {
            return self::elapsed($total);
        }

        return intdiv($total, 3600) . 'h ' . self::twoDigits(intdiv($total, 60) % 60) . 'm ' . ($total % 60) . 's';
    }

    /** {@see elapsed()} from milliseconds, where a span under a second reads "<1s" rather than "0s". */
    public static function elapsedMs(int $milliseconds): string
    {
        return $milliseconds < 1000 ? '<1s' : self::elapsed(intdiv($milliseconds, 1000));
    }

    /** The rough time left, in its largest unit: "~45s left", "~3m left", "~2h left". */
    public static function remaining(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return '~' . match (true) {
            $seconds < 60 => $seconds . 's',
            $seconds < 3600 => intdiv($seconds, 60) . 'm',
            default => intdiv($seconds, 3600) . 'h',
        } . ' left';
    }

    /**
     * The length of a movie or an episode, rounded to the minute: "57m", "2h", "1h 02m", or an empty
     * string for an unknown length or one under half a minute.
     */
    public static function runtime(?float $seconds): string
    {
        if ($seconds === null || $seconds <= 0) {
            return '';
        }
        $minutes = (int) round($seconds / 60);
        if ($minutes <= 0) {
            return '';
        }
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return match (true) {
            $hours === 0 => $rest . 'm',
            $rest === 0 => $hours . 'h',
            default => $hours . 'h ' . self::twoDigits($rest) . 'm',
        };
    }

    /**
     * A position in a media file as a player shows it: "0:00", "22:31", "1:02:03". Seconds are
     * floored, because a cut at 22:31.9 is still inside 22:31 on a player's scrubber.
     */
    public static function position(float $seconds): string
    {
        $total = max(0, (int) floor($seconds));
        $hours = intdiv($total, 3600);
        $minutes = intdiv($total % 3600, 60);
        $seconds = self::twoDigits($total % 60);

        return $hours > 0 ? $hours . ':' . self::twoDigits($minutes) . ':' . $seconds : $minutes . ':' . $seconds;
    }

    /**
     * {@see position()} to the tenth of a second, "1:09.4", for two times a whole-second clock would
     * show a misleading distance apart. The tenth is floored, with a hair of slack, so a stored
     * 69.4 that reads as 69.39999 still shows 1:09.4.
     */
    public static function positionTenths(float $seconds): string
    {
        $tenths = max(0, (int) floor($seconds * 10 + 1e-6));

        return self::position(intdiv($tenths, 10)) . '.' . ($tenths % 10);
    }

    /**
     * A split's cut as {@see position()} writes it, after the cut is rounded to the hundredth as
     * the Adjust Cuts dialog shows it. A cut is sent a millisecond before the keyframe its part
     * starts on, so a cut set to 5:10.00 arrives as 309.999 s and reads 5:10, while a runtime or a
     * cue time keeps the player's floor.
     */
    public static function cut(float $seconds): string
    {
        return self::position(round($seconds, 2));
    }

    /** {@see cut()} to the tenth of a second, "5:10.0", as {@see positionTenths()} writes it. */
    public static function cutTenths(float $seconds): string
    {
        return self::positionTenths(round($seconds, 2));
    }

    /**
     * A media table column's own style for a span `$value` holds in `$unit`, `seconds`, `minutes`
     * or `hours`: `hms` for HH:MM:SS, `ms`, `seconds`, `minutes` or `hours` for the span in that
     * unit with its symbol, and any other style for the span in its own unit. A column that
     * measures a span in a unit shows it as a measurement, with two decimals, rather than as a
     * clock, which only `hms` asks for.
     */
    public static function styled(float $value, string $unit, string $style): string
    {
        $seconds = match ($unit) {
            'minutes' => $value * 60,
            'hours' => $value * 3600,
            default => $value,
        };
        // A span in seconds keeps the whole seconds it holds, and a span in a larger unit rounds
        // to the second, so 59.999 minutes is 01:00:00 rather than 00:59:00.
        $whole = $unit === 'seconds' ? (int) $seconds : (int) round($seconds);
        $style = $style === $unit ? 'own' : $style;

        return match ($style) {
            'hms' => self::columnClock($whole),
            'ms' => number_format($seconds * 1000, 0) . ' ms',
            'seconds' => number_format($seconds, 2) . ' s',
            'minutes' => number_format($seconds / 60, 2) . ' min',
            'hours' => number_format($seconds / 3600, 2) . ' hr',
            default => match ($unit) {
                'minutes' => number_format($value, 0) . ' min',
                'hours' => number_format($value, 2) . ' hr',
                default => number_format($value, 2) . ' s',
            },
        };
    }

    /** The Duration column's HH:MM:SS style, from whole seconds, with two digits for the hours too. */
    public static function columnClock(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return self::twoDigits(intdiv($seconds, 3600)) . ':' . self::twoDigits(intdiv($seconds, 60) % 60) . ':' . self::twoDigits($seconds % 60);
    }

    /**
     * A span as an alert label writes it, from milliseconds of either sign.
     *
     * @param bool $tenths whether a span under a minute keeps a tenth of a second, as an offset between two subtitles does
     */
    public static function alertLabel(int $ms, bool $tenths = false): string
    {
        $ms = abs($ms);
        if ($tenths && $ms < 59_950) {
            $value = (int) round($ms / 100);

            return ($value % 10 === 0 ? (string) intdiv($value, 10) : number_format($value / 10, 1)) . ' s';
        }
        $seconds = (int) round($ms / 1000);
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        if ($seconds >= 600) {
            return (int) round($seconds / 60) . ' min';
        }

        return intdiv($seconds, 60) . ' min' . ($seconds % 60 === 0 ? '' : ' ' . ($seconds % 60) . ' s');
    }

    /**
     * {@see alertLabel()} in whole minutes from one minute up, for a label that has no room for the
     * seconds, and in hours to a tenth from 99.5 minutes, as "1.7 h".
     */
    public static function alertLabelCoarse(int $ms, bool $tenths = false): string
    {
        $ms = abs($ms);
        if ($ms < ($tenths ? 59_950 : 59_500)) {
            return self::alertLabel($ms, $tenths);
        }
        if ($ms < 99 * 60_000 + 30_000) {
            return max(1, (int) round($ms / 60_000)) . ' min';
        }
        $tenthsOfAnHour = (int) round($ms / 360_000);

        return ($tenthsOfAnHour % 10 === 0 ? (string) intdiv($tenthsOfAnHour, 10) : number_format($tenthsOfAnHour / 10, 1)) . ' h';
    }

    /** A measured span in seconds to `$decimals` places, as "0.123 s", for a figure a failure reports exactly. */
    public static function preciseSeconds(float $seconds, int $decimals = 3): string
    {
        return round($seconds, $decimals) . ' s';
    }

    /** A duration in whole words: "0 seconds", "1 minute 10 seconds", "1 hour 1 second". */
    public static function words(int $seconds): string
    {
        $parts = [];
        foreach ([[3600, 'hour', 'hours'], [60, 'minute', 'minutes'], [1, 'second', 'seconds']] as [$size, $singular, $plural]) {
            $count = intdiv(max(0, $seconds), $size);
            $seconds %= $size;
            if ($count > 0) {
                $parts[] = CountFormatter::withNoun($count, $singular, $plural);
            }
        }

        return $parts === [] ? '0 seconds' : implode(' ', $parts);
    }

    /**
     * {@see words()} for a measured time, which keeps a tenth of a second under 10 seconds, because a
     * step that took 0.4 seconds would otherwise read as having taken none.
     */
    public static function measuredWords(float $seconds): string
    {
        $tenths = round(max(0.0, $seconds), 1);
        if ($tenths >= 10.0 || $tenths === floor($tenths)) {
            return self::words((int) round($seconds));
        }

        return number_format($tenths, 1) . ' seconds';
    }

    /**
     * {@see words()} for a wait that a line shows while it lasts: in seconds for its first minute and
     * in whole minutes after, so the line reads differently once a minute rather than at every check.
     */
    public static function waitingWords(float $seconds): string
    {
        $whole = max(0, (int) $seconds);

        return self::words($whole < 60 ? $whole : $whole - $whole % 60);
    }

    /**
     * {@see words()} for how far a subtitle's lines are off or moved, whichever way: to a tenth of a
     * second under a minute, as "1.4 seconds", because a sync that moves the lines by 1.4 seconds
     * would otherwise read as 1, and in whole words from a minute on.
     */
    public static function offsetWords(int $ms): string
    {
        $tenths = (int) round(abs($ms) / 100);
        if ($tenths >= 600) {
            return self::words((int) round($tenths / 10));
        }
        if ($tenths === 10) {
            return '1 second';
        }

        return ($tenths % 10 === 0 ? (string) intdiv($tenths, 10) : number_format($tenths / 10, 1)) . ' seconds';
    }

    private static function twoDigits(int $value): string
    {
        return str_pad((string) $value, 2, '0', STR_PAD_LEFT);
    }
}
