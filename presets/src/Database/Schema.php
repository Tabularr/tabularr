<?php

declare(strict_types=1);

namespace PresetSite\Database;

/**
 * Which version of the tables this code needs.
 *
 * `presets/database/` holds one file of SQL for each version. The operator runs a new one by hand
 * before the code that needs it goes up, with a user that may change tables. The site's own user
 * may not.
 */
final class Schema
{
    public const int VERSION = 9;

    /** What the site's own user may do, and nothing else. */
    public const array PRIVILEGES = ['SELECT', 'INSERT', 'UPDATE', 'DELETE'];

    /**
     * What changes no table, beside those. A backup may lock tables, and a user with nothing has USAGE. Hostinger's read and write grant
     * adds DELETE HISTORY, which deletes only the history of a system-versioned table, and the website has none, and
     * SHOW CREATE ROUTINE, which reads a routine's text, and hPanel offers no way to take either away.
     */
    private const array HARMLESS = ['USAGE', 'LOCK TABLES', 'DELETE HISTORY', 'SHOW CREATE ROUTINE'];

    /**
     * The version the database holds: the highest whose files all ran, from the first on, or 0 when it holds none of
     * the site's tables. A file that stopped before its last statement wrote no version, and those after it do not count.
     */
    public static function version(Database $database): int
    {
        $found = $database->row('SELECT COUNT(*) AS found FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', ['schema_versions']);
        if ((int) ($found['found'] ?? 0) === 0) {
            return 0;
        }
        $version = 0;
        foreach ($database->rows('SELECT version FROM schema_versions ORDER BY version') as $row) {
            if ((int) $row['version'] !== $version + 1) {
                break;
            }
            $version++;
        }

        return $version;
    }

    /**
     * What the site's user may do and should not.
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
