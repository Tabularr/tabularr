<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Whether a password is on the list of common passwords every package ships.
 *
 * The list is `Top304Thousand-probable-v2.txt` from Probable-Wordlists, unchanged, under
 * CC BY-SA 4.0 and credited in THIRD-PARTY-NOTICES.txt. A match is the whole line with both
 * sides in lower case, so `PASSWORD123` matches `password123`. A letter outside A to Z is
 * compared as it is. docs/SECURITY.md "Passwords" holds the rule.
 */
final readonly class CommonPasswords
{
    /** The shipped list, one password per line. */
    public const string LIST_FILE = __DIR__ . '/CommonPasswords/Top304Thousand-probable-v2.txt';

    public function __construct(
        private string $listFile = self::LIST_FILE,
    ) {}

    /**
     * Whether `$password` is a line of the list, capitals aside.
     *
     * A failure means the list could not be read, which only a damaged install shows.
     *
     * @return Result<bool>
     */
    public function contains(#[\SensitiveParameter] string $password): Result
    {
        $list = is_file($this->listFile) ? file_get_contents($this->listFile) : false;
        if ($list === false || $list === '') {
            return Result::fileSystemFailure(
                'The list of common passwords that comes with Tabularr could not be read, so no new password can be checked. Reinstall Tabularr.',
                LogLevel::Error,
            )->withCategory(LogCategory::forClass(self::class));
        }

        // A line holds no line break, and a password that holds one could otherwise match two lines.
        if ($password === '' || strpbrk($password, "\r\n") !== false) {
            return Result::successWithBool(false, logLevel: LogLevel::Debug);
        }

        // strtolower() folds only A to Z, which is all the list holds.
        $list = strtolower($list);
        $password = strtolower($password);
        $listed = $list === $password
            || str_starts_with($list, $password . "\n")
            || str_contains($list, "\n" . $password . "\n")
            || str_ends_with($list, "\n" . $password);

        return Result::successWithBool($listed, logLevel: LogLevel::Debug);
    }
}
