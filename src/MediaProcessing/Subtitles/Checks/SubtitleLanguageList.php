<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Database\SqlFragment;
use App\Core\Utils\Json;

/**
 * The languages of one row of New Subtitles as its `language` column holds them: one uppercase
 * two-letter code, the codes of a VobSub file with several languages joined by commas, such as
 * `EN,FR`, or null for a subtitle that names none.
 */
final class SubtitleLanguageList
{
    /**
     * The condition that a row's languages hold one of `$codes`, bound under `$parameter`. Only a
     * row with several languages is looked through, so any other costs one comparison.
     *
     * @param list<string> $codes
     */
    public static function holdsOneOf(string $column, string $parameter, array $codes): SqlFragment
    {
        $bindings = [$parameter => [Json::encodeValue($codes) ?? '[]', SQLITE3_TEXT]];
        $oneOfSeveral = [];
        foreach ($codes as $index => $code) {
            $bindings[$parameter . '_' . $index] = [',' . $code . ',', SQLITE3_TEXT];
            $oneOfSeveral[] = "instr(',' || {$column} || ',', {$parameter}_{$index}) > 0";
        }
        $several = $oneOfSeveral === [] ? '' : " OR (instr({$column}, ',') > 0 AND (" . implode(' OR ', $oneOfSeveral) . '))';

        return new SqlFragment("({$column} IN (SELECT value FROM json_each({$parameter})){$several})", $bindings);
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
