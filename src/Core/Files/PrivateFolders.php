<?php

declare(strict_types=1);

namespace App\Core\Files;

/**
 * The folders that hold someone's keys, passwords or browser data, which Import Files never
 * reads from.
 *
 * They are any `.ssh` or `.gnupg` folder, `ProgramData\ssh`, `/etc`, the browser profile
 * folders, and a hidden folder or file in a home folder, which is where Linux and macOS keep
 * the rest. The home folder itself is not one, because Downloads lives there. Each path is
 * read in {@see AppFileBoundary::comparisonKey()} form. See docs/SECURITY.md "Import Files
 * reads no private folder".
 */
final class PrivateFolders
{
    /** Why a path inside one of them is refused, completing "because it is in ...". */
    public const string REASON = 'a folder that holds keys, passwords, or browser data';

    /** Folder names that hold keys wherever they are. */
    private const array KEY_FOLDERS = ['.ssh', '.gnupg'];

    /** Runs of folders that hold the system's or a browser's private data, in key form. */
    private const array FOLDER_RUNS = [
        'programdata/ssh',
        'appdata/local/google/chrome/user data',
        'appdata/local/chromium/user data',
        'appdata/local/microsoft/edge/user data',
        'appdata/local/bravesoftware/brave-browser/user data',
        'appdata/local/vivaldi/user data',
        'appdata/roaming/mozilla/firefox',
        'appdata/roaming/opera software',
        'library/application support/google/chrome',
        'library/application support/chromium',
        'library/application support/microsoft edge',
        'library/application support/bravesoftware',
        'library/application support/firefox',
        'library/safari',
        'snap/firefox',
        'snap/chromium',
    ];

    /** A hidden folder or file directly in a home folder, by the spellings homes have. */
    private const string HOME_DOT_ENTRY = '#^(?:[a-z]:)?/(?:home|users)/[^/]+/\.[^/]+|^/root/\.[^/]+#';

    private function __construct() {}

    /** Whether `$key`, a path in comparison-key form, is inside one of the folders. */
    public static function holds(string $key): bool
    {
        if ($key === '/etc' || str_starts_with($key, '/etc/')) {
            return true;
        }
        $padded = '/' . trim($key, '/') . '/';
        foreach (self::KEY_FOLDERS as $folder) {
            if (str_contains($padded, '/' . $folder . '/')) {
                return true;
            }
        }
        foreach (self::FOLDER_RUNS as $run) {
            if (str_contains($padded, '/' . $run . '/')) {
                return true;
            }
        }
        if (preg_match(self::HOME_DOT_ENTRY, $key) === 1) {
            return true;
        }
        foreach (self::homes() as $home) {
            if (str_starts_with($key, $home . '/.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * This account's home folders in key form, for a home no spelling above covers, such as
     * a profile on another drive.
     *
     * @return list<string>
     */
    private static function homes(): array
    {
        return array_values(array_unique(array_map(AppFileBoundary::comparisonKey(...), SignInFolders::homeFolders())));
    }
}
