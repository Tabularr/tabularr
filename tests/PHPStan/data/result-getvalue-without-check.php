<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

final class ResultGetValueFixture
{
    public function __construct(
        private readonly ResultHandler $resultHandler,
    )
    {
    }

    /** @return Result<string> */
    private function getResult(): Result
    {
        return Result::success('ok');
    }

    /** Flagged: getValue() with no status check at all. */
    public function getValueWithoutCheck(): void
    {
        $result = $this->getResult();
        $data = $result->getValue();
    }

    /** Flagged: getValue() is called before the status check. */
    public function getValueBeforeCheck(): void
    {
        $result = $this->getResult();
        $data = $result->getValue();
        if ($result->isFailure()) {
            return;
        }
    }

    /** Allowed: isFailure() check precedes getValue(). */
    public function getValueAfterFailureCheck(): void
    {
        $result = $this->getResult();
        if ($result->isFailure()) {
            return;
        }
        $data = $result->getValue();
    }

    /** Allowed: isSuccess() check precedes getValue(). */
    public function getValueAfterSuccessCheck(): void
    {
        $result = $this->getResult();
        if ($result->isSuccess()) {
            $data = $result->getValue();
        }
    }

    /** Allowed: getValue() inside isSuccess() guard. */
    public function getValueInsideSuccessGuard(): void
    {
        $result = $this->getResult();
        if (!$result->isSuccess()) {
            $result->log($this->resultHandler, __METHOD__);
            return;
        }
        $data = $result->getValue();
    }

    /** Allowed: early-return on failure pattern. */
    public function earlyReturnPattern(): void
    {
        $result = $this->getResult();
        if ($result->isFailure()) {
            $result->log($this->resultHandler, __METHOD__);
            return;
        }
        $data = $result->getValue();
    }

    /** Allowed: getValue() on a non-Result variable. */
    public function nonResultGetValue(): void
    {
        $obj = new \stdClass();
        // No error. $obj is not a Result.
    }

    /** Flagged: Result parameter, getValue() without preceding check. */
    public function resultParamWithoutCheck(Result $result): void
    {
        $data = $result->getValue();
    }

    /** Allowed: Result parameter, status check precedes getValue(). */
    public function resultParamWithCheck(Result $result): void
    {
        if ($result->isFailure()) {
            return;
        }
        $data = $result->getValue();
    }
}
