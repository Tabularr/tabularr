<?php

declare(strict_types=1);

namespace FeedbackSite\Store;

/**
 * Which version of the tables this code needs.
 *
 * `feedback/database/` holds one file of SQL for each version. The operator runs a new one by hand
 * before the code that needs it goes up, with a user that may change tables. The website's own user
 * may not.
 */
final class Schema
{
    public const int VERSION = 1;

    /** What the website's own user may do, and nothing else. */
    public const array PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    /**
     * What changes no table, beside those. A user with nothing has USAGE. Hostinger's read and write grant
     * adds DELETE HISTORY, which deletes only the history of a system-versioned table, and the website has none, and
     * SHOW CREATE ROUTINE, which reads a routine's text, and hPanel offers no way to take either away.
     */
    private const array HARMLESS = ['USAGE', 'LOCK TABLES', 'DELETE HISTORY', 'SHOW CREATE ROUTINE'];

    /** The version the database holds, or 0 when it holds none of the website's tables. */
    public static function version(Database $database): int
    {
        $found = $database->number('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', ['schema_versions']);

        return $found === 0 ? 0 : $database->number('SELECT COALESCE(MAX(version), 0) FROM schema_versions');
    }

    /**
     * What the website's user may do and should not.
     *
     * @return list<string>
     */
    public static function needless(Database $database): array
    {
        $needless = [];
        foreach ($database->rows('SHOW GRANTS') as $row) {
            array_push($needless, ...self::needlessIn((string) (array_values($row)[0] ?? '')));
        }

        return array_values(array_unique($needless));
    }

    /**
     * What the website's user needs and may not do on the website's own database.
     *
     * @return list<string>
     */
    public static function missing(Database $database): array
    {
        $grants = array_map(static fn(array $row): string => (string) (array_values($row)[0] ?? ''), $database->rows('SHOW GRANTS'));

        return self::missingIn($grants, (string) ($database->row('SELECT DATABASE() AS name')['name'] ?? ''));
    }

    /**
     * Of `PRIVILEGES`, those that no grant gives on every table of the database.
     *
     * @param list<string> $grants The lines of `SHOW GRANTS`.
     * @return list<string>
     */
    public static function missingIn(array $grants, string $database): array
    {
        $granted = [];
        foreach ($grants as $grant) {
            if (preg_match('/^GRANT (.+?) ON (\*\.\*|`(?:[^`]|``)+`\.(?:\*|`(?:[^`]|``)+`)) TO /', $grant, $match) === 1 && self::coversAll($match[2], $database)) {
                array_push($granted, ...array_map(trim(...), explode(',', $match[1])));
            }
        }

        return in_array('ALL PRIVILEGES', $granted, true) ? [] : array_values(array_diff(self::PRIVILEGES, $granted));
    }

    /**
     * Whether a grant's scope, such as `*.*` or `` `name`.* ``, holds every table of the database. A
     * name may be a pattern, where `%` and `_` stand for any text and any character unless escaped.
     */
    private static function coversAll(string $scope, string $database): bool
    {
        if ($scope === '*.*') {
            return true;
        }
        if (!str_ends_with($scope, '`.*')) {
            return false;
        }
        $name    = str_replace('``', '`', substr($scope, 1, -3));
        $pattern = '';
        $escaped = false;
        foreach (mb_str_split($name) as $character) {
            $pattern .= match (true) {
                $escaped           => preg_quote($character, '/'),
                $character === '\\' => '',
                $character === '%' => '.*',
                $character === '_' => '.',
                default            => preg_quote($character, '/'),
            };
            $escaped = !$escaped && $character === '\\';
        }

        return preg_match('/^' . $pattern . '$/Dsu', $database) === 1;
    }

    /**
     * @return list<string>
     */
    public static function needlessIn(string $grant): array
    {
        if (preg_match('/^GRANT (.+?) ON .+? TO /', $grant, $match) !== 1) {
            return ['a role'];
        }
        $named = array_diff(array_map(trim(...), explode(',', $match[1])), self::PRIVILEGES, self::HARMLESS);

        return [...array_values($named), ...(str_contains($grant, 'WITH GRANT OPTION') ? ['GRANT OPTION'] : [])];
    }
}
