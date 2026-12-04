<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;

final class SearchQueryValidator
{
    /** @return Result<null> */
    public static function validate(string $sql): Result
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return Result::invalidArgumentFailure('Query cannot be empty.')->withCategory(LogCategory::forClass(self::class));
        }

        $normalized = strtolower(preg_replace('/\s+/', ' ', $trimmed) ?? '');

        if (!str_starts_with($normalized, 'select ')) {
            return Result::invalidArgumentFailure('Only SELECT statements are allowed.')->withCategory(LogCategory::forClass(self::class));
        }

        if (!preg_match('/\bfile_path\b/', $normalized)) {
            return Result::invalidArgumentFailure('Query must return a file_path column.')->withCategory(LogCategory::forClass(self::class));
        }

        if (!preg_match('/\bdeleted_at\s+is\s+null\b/', $normalized)) {
            return Result::invalidArgumentFailure('Query must include deleted_at IS NULL.')->withCategory(LogCategory::forClass(self::class));
        }

        // A call to the replace() string function is allowed. A REPLACE statement cannot
        // follow a SELECT without a second statement, which is refused below.
        if (preg_match('/\b(insert|update|delete|drop|alter|create|replace(?!\s*\()|attach|detach|pragma)\b/', $normalized)) {
            return Result::invalidArgumentFailure('Non-SELECT SQL keywords are not allowed.')->withCategory(LogCategory::forClass(self::class));
        }

        if (str_contains($normalized, ';')) {
            return Result::invalidArgumentFailure('Multiple SQL statements are not allowed.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }
}
