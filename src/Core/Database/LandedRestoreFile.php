<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Applies a file a landed restore left beside the database, once, while every other boot waits,
 * as {@see LandedRestoreTurn} says.
 */
final class LandedRestoreFile
{
    private function __construct() {}

    /**
     * Hands the contents of `$path` to `$apply` and removes the file, when it is there.
     *
     * @param \Closure(string): Result<bool> $apply Given '' for a file that cannot be read.
     * @return Result<bool>|null Null when there is nothing to apply, which is the normal boot.
     */
    public static function apply(string $dbPath, string $path, \Closure $apply): ?Result
    {
        $turn = LandedRestoreTurn::take(
            $dbPath,
            basename($path),
            static function () use ($path): ?string {
                clearstatcache(true, $path);

                return is_file($path) ? (string) @file_get_contents($path) : null;
            },
            static fn(): bool => @unlink($path),
            $apply,
        );
        if ($turn === null) {
            return null;
        }
        if (!$turn['removed']) {
            return Result::successWithBool(
                false,
                'Could not remove ' . LogText::path($path) . ', so it is not applied on every start.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return $turn['applied'] ?? Result::successWithBool(
            false,
            'Removed ' . LogText::path($path) . ', because ' . $turn['stops'] . ' starts stopped while applying it.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
