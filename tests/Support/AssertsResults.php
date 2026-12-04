<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;

/**
 * Asserts that a setup call a test makes for its side effect succeeded.
 *
 * A test that drops the Result of its own setup cannot tell a failed seed from a wrong
 * answer, so it states the success instead of suppressing the Result.
 */
trait AssertsResults
{
    /**
     * @template T
     * @param Result<T> $result
     * @return T
     */
    protected static function assertSucceeded(Result $result): mixed
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
