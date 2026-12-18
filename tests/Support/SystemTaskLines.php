<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use PHPUnit\Framework\Assert;

/**
 * Whether a system task's line under its name repeats what its results bar says.
 *
 * The bar shows the run's {@see SystemTaskCount}, as "1 of 12 titles changed", so the line keeps
 * only what is not a count. A line repeats the bar when it holds one of the bar's numbers, as a
 * number of its own and not a part of a time, an address or a date, or a word of the bar's line,
 * as "posters" or "saved" in "2 of 6 posters saved", apart from the few words that say nothing on
 * their own, such as "of" and "no", and the words of "No changes needed", which every run that
 * changed nothing shows.
 */
final class SystemTaskLines
{
    /** The words of a bar line that say nothing on their own, which a line may use freely. */
    private const array FREE_WORDS = ['no', 'of', 'a', 'the', 'and'];

    /**
     * What the line of `$outcome` repeats of its bar, as ["32", "posters", "saved"], or [] when it
     * repeats nothing or counts nothing.
     *
     * @return list<string>
     */
    public static function repeated(SystemTaskOutcome $outcome): array
    {
        return $outcome->count === null ? [] : self::repeatedIn($outcome->message, $outcome->count);
    }

    /**
     * What `$line` repeats of the bar line of `$count`.
     *
     * @return list<string>
     */
    public static function repeatedIn(string $line, SystemTaskCount $count): array
    {
        $clauses = SystemTaskCount::clauses($count->part, $count->storedWhole(), $count->failed, $count->wording(), $count->added);
        $bar = implode(' ', $clauses);
        // "No changes needed" is how every run that changed nothing reads, so a line may still name
        // a thing such as the recent changes of a connection.
        $counted = array_diff($clauses, [SystemTaskCount::NO_CHANGES]);
        $words = array_values(array_diff(array_unique(self::words(implode(' ', $counted))), self::FREE_WORDS));
        $lineWords = self::words($line);
        $repeated = array_values(array_intersect($words, $lineWords));
        foreach (self::numbers($bar) as $number) {
            if (in_array($number, self::numbers($line), true)) {
                $repeated[] = $number;
            }
        }

        return array_values(array_unique($repeated));
    }

    /** Fails when the line of `$outcome` repeats what its results bar says. */
    public static function assertLeavesTheCountToTheBar(SystemTaskOutcome $outcome): void
    {
        $repeated = self::repeated($outcome);
        Assert::assertSame([], $repeated, sprintf(
            'The line "%s" repeats %s of its results bar, "%s".',
            $outcome->message,
            implode(', ', $repeated),
            $outcome->count?->sentence() ?? '',
        ));
    }

    /** @return list<string> the lowercase words of `$text` */
    private static function words(string $text): array
    {
        preg_match_all('/\p{L}[\p{L}\']*/u', mb_strtolower($text), $matches);

        return $matches[0];
    }

    /**
     * The numbers of `$text` that stand on their own, as "1,250" in "1,250 posters", and not the
     * parts of a time, an address, a date, or a version.
     *
     * @return list<string>
     */
    private static function numbers(string $text): array
    {
        preg_match_all('/(?<![\d.:\-‑\/])\d{1,3}(?:,\d{3})*(?![\d.:\-‑\/]\d)(?!\d)/u', $text, $matches);

        return $matches[0];
    }
}
