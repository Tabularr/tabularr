<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;

final class ResultFailureMustUseSubtypeFixture
{
    public function genericFailure(): Result
    {
        // Flagged: generic failure should use a subtype helper.
        return Result::failure('something went wrong');
    }

    public function genericFailureWithLogLevel(): Result
    {
        // Flagged: generic failure with custom log level.
        return Result::failure('boom', LogLevel::Warning);
    }

    public function commandFailure(): Result
    {
        // Allowed: uses a subtype helper.
        return Result::commandFailure('command failed');
    }

    public function databaseFailure(): Result
    {
        // Allowed: uses a subtype helper.
        return Result::databaseFailure('db error');
    }

    public function runtimeFailure(): Result
    {
        // Allowed: uses a subtype helper.
        return Result::runtimeFailure('runtime error');
    }
}
