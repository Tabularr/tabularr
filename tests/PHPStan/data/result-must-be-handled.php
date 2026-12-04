<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

final class ResultMustBeHandledFixture
{
    public function __construct(private ResultHandler $resultHandler)
    {
    }

    public function discardsResult(): void
    {
        // Flagged: Result dropped on the floor.
        Result::failure('boom');
    }

    public function returnsResult(): Result
    {
        // Allowed: returned up the chain.
        return Result::success('ok');
    }

    public function assignsResult(): void
    {
        // Allowed: assigned, then handled.
        $result = Result::success('ok');
        $result->log($this->resultHandler, __METHOD__);
    }

    public function logsResultInline(): void
    {
        // Allowed: terminal consumption via ->log().
        Result::success('ok')->log($this->resultHandler, __METHOD__);
    }

    public function throwsException(): void
    {
        // Allowed: `throw` is a `never`-typed expression, not a discarded Result.
        throw new \RuntimeException('boom');
    }
}

