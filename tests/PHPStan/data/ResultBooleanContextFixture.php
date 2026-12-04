<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

final class ResultBooleanContextFixture
{
    public function __construct(private ResultHandler $resultHandler)
    {
    }

    private function returnsResult(): Result
    {
        return Result::success('ok');
    }

    //  FLAGGED: Result in boolean context 

    public function ifMethodCall(): void
    {
        // Flagged: method call returning Result directly in if()
        if ($this->returnsResult()) {
            echo 'always runs — Result is always truthy';
        }
    }

    public function ifVariable(): void
    {
        $result = $this->returnsResult();

        // Flagged: variable of type Result directly in if()
        if ($result) {
            echo 'always runs';
        }
    }

    public function booleanNot(): void
    {
        $result = $this->returnsResult();

        // Flagged: negation of Result. Always false
        if (!$result) {
            echo 'never runs — !Result is always false';
        }
    }

    public function booleanAnd(): void
    {
        $result = $this->returnsResult();

        // Flagged: Result as left operand of &&
        if ($result && true) {
            echo 'always runs';
        }
    }

    public function booleanOr(): void
    {
        $result = $this->returnsResult();

        // Flagged: Result as left operand of ||
        if ($result || false) {
            echo 'always runs';
        }
    }

    public function ternaryCondition(): void
    {
        $result = $this->returnsResult();

        // Flagged: Result as ternary condition
        $x = $result ? 'a' : 'b';
    }

    public function whileLoop(): void
    {
        // Flagged: Result in while() condition
        while ($this->returnsResult()) {
            break;
        }
    }

    public function elseifCondition(): void
    {
        $result = $this->returnsResult();

        if (false) {
            return;
            // Flagged: Result in elseif() condition
        } elseif ($result) {
            echo 'always runs';
        }
    }

    public function forLoop(): void
    {
        $result = $this->returnsResult();

        // Flagged: Result as for() condition
        for ($i = 0; $result; $i++) {
            break;
        }
    }

    public function doWhileLoop(): void
    {
        $result = $this->returnsResult();

        // Flagged: Result in do-while() condition
        do {
            break;
        } while ($result);
    }

    //  ALLOWED: properly unwrapped Result 

    public function isFailureCheck(): void
    {
        $result = $this->returnsResult();

        // Allowed: isFailure() returns bool
        if ($result->isFailure()) {
            return;
        }
    }

    public function getBoolDataCheck(): void
    {
        $result = Result::successWithBool(true);

        // Allowed: getValue() returns bool (when Result<bool>)
        if ($result->getValue()) {
            echo 'correct bool check';
        }
    }

    public function isSuccessCheck(): void
    {
        $result = $this->returnsResult();

        // Allowed: isSuccess() returns bool
        if ($result->isSuccess()) {
            echo 'ok';
        }
    }

    public function isNoOpCheck(): void
    {
        $result = $this->returnsResult();

        // Allowed: isNoOp() returns bool
        if ($result->isNoOp()) {
            echo 'ok';
        }
    }

    public function isHandledCheck(): void
    {
        $result = $this->returnsResult();

        // Allowed: isHandled() returns bool
        if ($result->isHandled()) {
            echo 'ok';
        }
    }

    public function isFailureOrNoOpCheck(): void
    {
        $result = $this->returnsResult();

        // Allowed: isFailureOrNoOp() returns bool
        if ($result->isFailureOrNoOp()) {
            return;
        }
    }

    public function consumedResult(): void
    {
        // Allowed: result is consumed via ->log(), not tested as boolean
        $result = $this->returnsResult();
        $result->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return;
        }
    }

    public function returnedResultNotTested(): void
    {
        // Allowed: Result is returned, not tested as boolean
        $result = $this->returnsResult();
        if ($result->isFailure()) {
            return;
        }
    }

    public function comparisonNotBooleanContext(): void
    {
        $result = $this->returnsResult();
        $other = $this->returnsResult();

        // Allowed: === comparison of Result objects returns bool
        if ($result === $other) {
            echo 'comparison is fine';
        }
    }

    public function inlineLogged(): Result
    {
        // Allowed: logged inline and returned. Not in boolean context
        return $this->returnsResult()->log($this->resultHandler, __METHOD__);
    }
}
