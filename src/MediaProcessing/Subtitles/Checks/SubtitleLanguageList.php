<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * The languages of one row of New Subtitles as its `language` column holds them: one uppercase
 * two-letter code, the codes of a VobSub file with several languages joined by commas, such as
 * `EN,FR`, or null for a subtitle that names none.
 */
final class SubtitleLanguageList
{
    /**
     * The condition that a row's languages hold one of those the JSON list bound to `$parameter`
     * names. Only a row with several languages is looked through, so any other costs one comparison.
     */
    public static function holdsOneOf(string $column, string $parameter): string
    {
        return "({$column} IN (SELECT value FROM json_each({$parameter}))
                 OR (instr({$column}, ',') > 0 AND EXISTS (SELECT 1 FROM json_each({$parameter}) l WHERE instr(',' || {$column} || ',', ',' || l.value || ',') > 0)))";
    }

    /** @return list<string> */
    public static function codes(?string $held): array
    {
        return array_values(array_filter(explode(',', strtoupper((string) $held)), static fn(string $code): bool => $code !== ''));
    }

    /** @param list<string> $codes */
    public static function of(array $codes): ?string
    {
        return $codes === [] ? null : strtoupper(implode(',', $codes));
    }
}
