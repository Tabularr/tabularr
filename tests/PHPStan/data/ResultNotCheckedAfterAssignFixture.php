<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * Fixture for ResultNotCheckedAfterAssignRuleTest.
 *
 * Each method is labeled FLAGGED or ALLOWED.  The line numbers in the test
 * correspond to the assignment statement inside each FLAGGED method.
 */
final class ResultNotCheckedAfterAssignFixture
{
    public function __construct(private ResultHandler $resultHandler)
    {
    }

    private function returnsResult(): Result
    {
        return Result::success('ok');
    }

    //  FLAGGED: Result assigned but status never inspected 

    public function assignedThenGetValue(): void
    {
        // Flagged: only getValue() is called. No status check
        $result = $this->returnsResult();
        $value = $result->getValue();
    }

    public function assignedThenGetMessage(): void
    {
        // Flagged: only getMessage() is called. Status still unknown
        $result = $this->returnsResult();
        $msg = $result->getMessage();
    }

    public function assignedAndNeverUsed(): void
    {
        // Flagged: $result is assigned but never touched again
        $result = $this->returnsResult();
        doSomethingUnrelated();
    }

    //  ALLOWED: Result properly handled 

    public function checkedIsFailure(): void
    {
        $result = $this->returnsResult();
        if ($result->isFailure()) {
            return;
        }
    }

    public function checkedIsSuccess(): void
    {
        $result = $this->returnsResult();
        if ($result->isSuccess()) {
            doSomethingUnrelated();
        }
    }

    public function checkedIsNoOp(): void
    {
        $result = $this->returnsResult();
        if ($result->isNoOp()) {
            return;
        }
    }

    public function checkedIsFailureOrNoOp(): void
    {
        $result = $this->returnsResult();
        if ($result->isFailureOrNoOp()) {
            return;
        }
    }

    public function checkedGetStatus(): void
    {
        $result = $this->returnsResult();
        $status = $result->getStatus();
    }

    public function loggedAtBoundary(): void
    {
        // Allowed: ->log() is the terminal consumption idiom
        $result = $this->returnsResult();
        $result->log($this->resultHandler, __METHOD__);
    }

    public function returnedUpTheChain(): Result
    {
        // Allowed: caller is responsible for checking
        $result = $this->returnsResult();
        return $result;
    }

    public function passedAsArgument(): void
    {
        // Allowed: callee takes ownership of the Result
        $result = $this->returnsResult();
        $this->resultHandler->log($result, __METHOD__);
    }

    public function storedInProperty(): void
    {
        // Allowed: stored for later inspection at a different call site
        $result = $this->returnsResult();
        $this->lastResult = $result;
    }

    public function storedInArray(): void
    {
        // Allowed: collected for batch inspection
        $result = $this->returnsResult();
        $results[] = $result;
    }

    public function checkedSubtypeFailure(): void
    {
        $result = $this->returnsResult();
        if ($result->isCommandFailure()) {
            return;
        }
    }

    public function checkedIsHandled(): void
    {
        $result = $this->returnsResult();
        if ($result->isHandled()) {
            return;
        }
    }

    /** @return list<string> */
    public function passedOnBesideAFirstClassCallable(): array
    {
        // Allowed: passed to a callee, beside a first-class callable, which passes nothing
        $kept = array_values(array_filter(['a'], $this->keeps(...)));
        $result = $this->returnsResult();
        $this->resultHandler->log($result, __METHOD__);

        return $kept;
    }

    private function keeps(string $value): bool
    {
        return $value !== '';
    }
}

function doSomethingUnrelated(): void
{
}

