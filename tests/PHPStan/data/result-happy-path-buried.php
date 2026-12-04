<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Models\Result;

/**
 * Fixture for ResultHappyPathBuriedRule.
 *
 * Each method is labeled FLAGGED (anti-pattern: happy path buried
 * inside a Result status check) or ALLOWED (correct early-return guard).
 */
final class ResultHappyPathBuriedFixture
{
    private function getResult(): Result
    {
        return Result::success('ok');
    }

    private function getItemsResult(): Result
    {
        /** @var Result<array<int, string>> */
        return Result::success(['a', 'b']);
    }

    //  FLAGGED 

    // FLAGGED: isSuccess() wraps the body, trivial default immediately after
    public function isSuccessWrapper(): array
    {
        $result = $this->getItemsResult();

        if ($result->isSuccess()) {
            $data = $result->getValue();
            $items = [];
            foreach ($data as $row) {
                $items[] = $row;
            }
            return $items;
        }

        return [];
    }

    // FLAGGED: !isFailure() (negated failure = success polarity) wrapping the body
    public function notIsFailureWrapper(): array
    {
        $result = $this->getItemsResult();

        if (!$result->isFailure()) {
            $data = $result->getValue();
            return array_filter($data, fn($v) => $v !== null);
        }

        return [];
    }

    //  ALLOWED 

    // ALLOWED: isFailure() guard that logs before returning. The recommended
    // pattern. Failure handled first, happy path (return $result) flat below.
    public function failureGuardWithLog(): Result
    {
        $result = $this->getResult();

        if ($result->isFailure()) {
            $msg = $result->getMessage();
            echo $msg;
            $this->cleanup();
            return Result::databaseFailure('Could not get result');
        }

        return $result;
    }

    // ALLOWED: isNoOp() guard with side effects before the early return.
    public function noOpGuardWithLog(): Result
    {
        $result = $this->getResult();

        if ($result->isNoOp()) {
            echo 'Nothing to do';
            $this->cleanup();
            return Result::noOp('Already current');
        }

        return $result;
    }

    // ALLOWED: isSuccess() short-circuit followed by substantial fallback work
    // (the trailing return is NOT the immediate next statement).
    public function earlySuccessReturnThenFallback(): string
    {
        $result = $this->getResult();

        if ($result->isSuccess()) {
            $this->cleanup();
            return 'fast path';
        }

        $this->cleanup();
        $fallback = $this->getResult();
        if ($fallback->isFailure()) {
            return 'failed';
        }

        return 'slow path';
    }

    // ALLOWED: guard clause. IsFailure() with early return, happy path flat
    public function happyPathFlat(): array
    {
        $result = $this->getItemsResult();

        if ($result->isFailure()) {
            return [];
        }

        $data = $result->getValue();
        $items = [];
        foreach ($data as $row) {
            $items[] = $row;
        }

        return $items;
    }

    // ALLOWED: isFailureOrNoOp() as a guard clause, happy path flat
    public function guardClauseCombined(): array
    {
        $result = $this->getItemsResult();

        if ($result->isFailureOrNoOp()) {
            return [];
        }

        return $result->getValue();
    }

    // ALLOWED: trivial block (single return). Treated as guard, not wrapper
    public function trivialSuccessBlock(): ?string
    {
        $result = $this->getResult();

        if ($result->isSuccess()) {
            return 'ok';
        }

        return null;
    }

    // ALLOWED: isSuccess() used in a deeply nested branch, not top-level
    public function nestedCheck(): string
    {
        $items = ['a', 'b'];

        foreach ($items as $item) {
            $result = $this->getResult();
            if ($result->isSuccess()) {
                return $item;
            }
        }

        return 'default';
    }

    // ALLOWED: both branches return. No lone return outside
    public function bothBranchesReturn(): Result
    {
        $result = $this->getResult();

        if ($result->isSuccess()) {
            return Result::successWithObject($result->getValue());
        }

        return $result;
    }

    private function cleanup(): void {}
}
