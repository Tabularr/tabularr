<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\AppDataRoot;
use App\Core\Logging\LogOrigin;

/**
 * The list of the data root's names, {@see AppDataRoot::NAMES}, as the PowerShell table that
 * `deploy/windows/installer/delete-data-root.ps1` deletes by.
 *
 * The script runs when the program files are gone, so it holds the table itself, between the two
 * marker lines. `php tools/data-root-names.php` writes it there and `WindowsDataDeletionTest` holds
 * the script to it.
 */
final class DataRootNamesTable
{
    public const string SCRIPT = __DIR__ . '/../deploy/windows/installer/delete-data-root.ps1';

    public const string BEGIN = '# BEGIN the data root names, written by php tools/data-root-names.php from AppDataRoot::NAMES.';

    public const string END = '# END the data root names.';

    private function __construct() {}

    /** The table and the two names beside it, between the marker lines. */
    public static function render(): string
    {
        $lines = [self::BEGIN, '$TabularrDataKinds = @{'];
        foreach (array_keys(AppDataRoot::NAMES) as $kind) {
            $rule = AppDataRoot::kind($kind);
            $entries = [];
            $files = self::filesRegex($rule);
            if ($files !== null) {
                $entries[] = 'Files = ' . self::quote($files);
            }
            $own = [];
            $dirs = [];
            foreach ($rule['folders'] as $folder => $folderKind) {
                $folder = (string) $folder;
                if (preg_match('/[{(\[\\\\]/', $folder) === 1) {
                    $dirs[] = '@(' . self::quote(AppDataRoot::regexOf($folder)) . ', ' . self::quote($folderKind) . ')';
                } else {
                    $own[] = self::quote($folder) . ' = ' . self::quote($folderKind);
                }
            }
            if ($own !== []) {
                $entries[] = 'Own = @{ ' . implode('; ', $own) . ' }';
            }
            if ($dirs !== []) {
                $entries[] = 'Dirs = @(' . (count($dirs) === 1 ? ', ' : '') . implode(', ', $dirs) . ')';
            }
            if ($rule['logs']) {
                $entries[] = 'Log = $true';
            }
            if ($rule['alone']) {
                $entries[] = 'Alone = $true';
            }
            if ($rule['needs'] !== '') {
                $entries[] = 'Needs = ' . self::quote($rule['needs']);
            }
            if ($rule['record'] !== '') {
                $entries[] = 'Record = ' . self::quote($rule['record']);
            }
            $lines[] = '    ' . self::quote($kind) . ' = @{' . ($entries === [] ? '' : ' ' . implode('; ', $entries) . ' ') . '}';
        }
        $lines[] = '}';
        $lines[] = '$TabularrWriteProbe = ' . self::quote(AppDataRoot::regexOf(AppDataRoot::WRITE_PROBE));
        $names = array_map(static fn(string $log): string => self::quote(basename($log, '.log')), [...LogOrigin::APPLICATION_NAMES, ...AppDataRoot::RETIRED_LOGS]);
        $lines[] = '$TabularrLogNames = @(' . implode(', ', $names) . ')';
        $lines[] = self::END;

        return implode("\n", $lines) . "\n";
    }

    /** The script with its table replaced by {@see render()}, or null when its marker lines are missing. */
    public static function written(string $script): ?string
    {
        $begin = strpos($script, self::BEGIN);
        $end = strpos($script, self::END);
        if ($begin === false || $end === false || $end < $begin) {
            return null;
        }

        return substr($script, 0, $begin) . self::render() . substr($script, $end + strlen(self::END) + 1);
    }

    /**
     * The regular expression a file's whole name matches in a kind of folder, or null for a kind
     * that holds no file of its own.
     *
     * @param array{files?: list<string>, siblings?: list<string>} $rule
     */
    public static function filesRegex(array $rule): ?string
    {
        $files = $rule['files'] ?? [];
        if ($files === []) {
            return null;
        }
        $regex = '(' . implode('|', array_map(AppDataRoot::regexOf(...), $files)) . ')';
        $siblings = $rule['siblings'] ?? [];

        return $siblings === [] ? $regex : $regex . '(' . implode('|', array_map(AppDataRoot::regexOf(...), $siblings)) . ')?';
    }

    private static function quote(string $text): string
    {
        return "'" . str_replace("'", "''", $text) . "'";
    }
}

/**
 * The list of the data root's names, {@see AppDataRoot::NAMES}, as the bash table that
 * `deploy/delete-data-root.sh` deletes by, which the command a Linux package names after its
 * removal runs.
 *
 * The script runs when the program files are gone, so it holds the table itself, between the two
 * marker lines, as the Windows script does. Its patterns are POSIX extended regular expressions,
 * which bash's `=~` reads, so a literal character is quoted the way those read it and a digit is
 * `[0-9]`. `php tools/data-root-names.php` writes the table and `DataRootNamesTest` holds the
 * script to it.
 */
final class LinuxDataRootNamesTable
{
    public const string SCRIPT = __DIR__ . '/../deploy/delete-data-root.sh';

    /** The characters a POSIX extended regular expression reads as more than themselves. */
    private const string SPECIAL = '.[\\()*+?{|^$';

    private function __construct() {}

    /** The table and the two names beside it, between the marker lines. */
    public static function render(): string
    {
        $files = [];
        $own = [];
        $dirs = [];
        $logs = [];
        $records = [];
        foreach (array_keys(AppDataRoot::NAMES) as $kind) {
            $rule = AppDataRoot::kind($kind);
            $regex = self::filesRegex($rule);
            if ($regex !== null) {
                $files[] = '    ' . self::quote($kind) . ') REPLY=' . self::quote($regex) . ' ;;';
            }
            foreach ($rule['folders'] as $folder => $folderKind) {
                $folder = (string) $folder;
                if (preg_match('/[{(\[\\\\]/', $folder) === 1) {
                    $dirs[] = '    ' . self::quote($kind) . ' ' . self::quote(self::regexOf($folder)) . ' ' . self::quote($folderKind);
                } else {
                    $own[] = '    ' . self::quote($kind . '/' . $folder) . ') REPLY=' . self::quote($folderKind) . ' ;;';
                }
            }
            if ($rule['logs']) {
                $logs[] = '    ' . self::quote($kind) . ') return 0 ;;';
            }
            if ($rule['record'] !== '') {
                $records[] = '    ' . self::quote($kind) . ') REPLY=' . self::quote($rule['record']) . ' ;;';
            }
        }
        $names = array_map(static fn(string $log): string => self::quote(basename($log, '.log')), [...LogOrigin::APPLICATION_NAMES, ...AppDataRoot::RETIRED_LOGS]);
        // Each table is a function with a case statement rather than an associative array, because the
        // bash 3.2 a Mac runs the script with has no associative arrays.
        $lines = [
            DataRootNamesTable::BEGIN,
            '# The pattern the whole name of a file Tabularr stores matches, by the kind of its folder, in REPLY.',
            'kind_files() {', '    case $1 in', ...$files, '    *) REPLY= ;;', '    esac', '}',
            '# The kind of each folder whose name alone makes it Tabularr\'s, by the kind and the name, in REPLY.',
            'kind_own() {', '    case $1 in', ...$own, '    *) REPLY= ;;', '    esac', '}',
            '# The kind of each folder named by a pattern, as the kind of its folder, the pattern, and its kind.',
            'KIND_DIRS=(', ...$dirs, ')',
            '# Whether the files of a kind are logs, told from another program\'s logs by their first line.',
            'kind_logs() {', '    case $1 in', ...$logs, '    esac', '    return 1', '}',
            '# The file without which a folder of the kind is not Tabularr\'s, in REPLY.',
            'kind_record() {', '    case $1 in', ...$records, '    *) REPLY= ;;', '    esac', '}',
            'WRITE_PROBE=' . self::quote(self::regexOf(AppDataRoot::WRITE_PROBE)),
            'LOG_NAMES=(' . implode(' ', $names) . ')',
            DataRootNamesTable::END,
        ];

        return implode("\n", $lines) . "\n";
    }

    /** The script with its table replaced by {@see render()}, or null when its marker lines are missing. */
    public static function written(string $script): ?string
    {
        $begin = strpos($script, DataRootNamesTable::BEGIN);
        $end = strpos($script, DataRootNamesTable::END);
        if ($begin === false || $end === false || $end < $begin) {
            return null;
        }

        return substr($script, 0, $begin) . self::render() . substr($script, $end + strlen(DataRootNamesTable::END) + 1);
    }

    /**
     * A pattern of {@see AppDataRoot::NAMES} as a POSIX extended regular expression, read the way
     * {@see AppDataRoot::regexOf()} reads it.
     */
    public static function regexOf(string $pattern): string
    {
        $regex = '';
        $length = strlen($pattern);
        for ($at = 0; $at < $length; $at++) {
            $character = $pattern[$at];
            if ($character === '\\' && $at + 1 < $length) {
                $regex .= self::literal($pattern[++$at]);
            } elseif ($character === '{') {
                $close = (int) strpos($pattern, '}', $at);
                $inside = explode(':', substr($pattern, $at + 1, $close - $at - 1), 2);
                $regex .= self::partRegex($inside[0], $inside[1] ?? null);
                $at = $close;
            } elseif ($character === '[') {
                $regex .= '(';
            } elseif ($character === ']') {
                $regex .= ')?';
            } elseif ($character === '(' || $character === ')' || $character === '|') {
                $regex .= $character;
            } else {
                $regex .= self::literal($character);
            }
        }

        return $regex;
    }

    /**
     * The expression a file's whole name matches in a kind of folder, or null for a kind that holds
     * no file of its own.
     *
     * @param array{files?: list<string>, siblings?: list<string>} $rule
     */
    private static function filesRegex(array $rule): ?string
    {
        $files = $rule['files'] ?? [];
        if ($files === []) {
            return null;
        }
        $regex = '(' . implode('|', array_map(self::regexOf(...), $files)) . ')';
        $siblings = $rule['siblings'] ?? [];

        return $siblings === [] ? $regex : $regex . '(' . implode('|', array_map(self::regexOf(...), $siblings)) . ')?';
    }

    /** A part in braces, with `\d` as a bracket expression and a count as AppDataRoot reads one. */
    private static function partRegex(string $part, ?string $count): string
    {
        $regex = str_replace('\d', '[0-9]', AppDataRoot::PATTERN_PARTS[$part] ?? '');
        if ($regex === '' || $count === null) {
            return $regex;
        }

        return substr($regex, 0, -1) . '{' . str_replace('-', ',', $count) . '}';
    }

    private static function literal(string $character): string
    {
        return str_contains(self::SPECIAL, $character) ? '\\' . $character : $character;
    }

    private static function quote(string $text): string
    {
        return "'" . str_replace("'", "'\\''", $text) . "'";
    }
}
