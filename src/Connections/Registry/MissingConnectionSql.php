<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/** SQL conditions on a `connections` row marked missing, see {@see ConnectionProperty::MissingFromConfig}. */
final class MissingConnectionSql
{
    /** The JSON path of the mark, in `properties_json`. */
    public const string PATH = '$."' . ConnectionProperty::MissingFromConfig->value . '"';

    /** Whether the row went missing from config.json and its data waits for the user's answer. */
    public static function isMissing(string $alias): string
    {
        return "({$alias}.deleted_at IS NOT NULL AND json_valid({$alias}.properties_json)"
            . " AND json_extract({$alias}.properties_json, '" . self::PATH . "') IS NOT NULL)";
    }

    /** Whether the row's data stays: the connection is live, or missing and unanswered. */
    public static function keepsData(string $alias): string
    {
        return "({$alias}.deleted_at IS NULL OR " . self::isMissing($alias) . ')';
    }
}
