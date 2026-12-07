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

    /**
     * Asserts that a Result is not a Failure, as a call a test makes more than once answers each
     * time. The Result is passed whole, because PHPStan keeps what an assertion said about
     * `$duty->tick()->isFailure()` for the next call of the same expression.
     *
     * @param Result<mixed> $result
     */
    protected static function assertNotFailed(Result $result, string $message = ''): void
    {
        self::assertFalse($result->isFailure(), $message !== '' ? $message : $result->getMessage());
    }

    /**
     * Asserts that a Result is a Failure, for a call a test makes more than once, see
     * {@see assertNotFailed()}.
     *
     * @param Result<mixed> $result
     */
    protected static function assertFailed(Result $result, string $message = ''): void
    {
        self::assertTrue($result->isFailure(), $message);
    }

    /**
     * Asserts that a Result is a NoOp, for a call a test makes more than once, see
     * {@see assertNotFailed()}.
     *
     * @param Result<mixed> $result
     */
    protected static function assertNoOp(Result $result, string $message = ''): void
    {
        self::assertTrue($result->isNoOp(), $message);
    }
}
