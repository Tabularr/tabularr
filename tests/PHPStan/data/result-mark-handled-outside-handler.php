<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Models\Result;

final class ResultMarkHandledOutsideHandlerFixture
{
    public function bad(Result $result): void
    {
        // Flagged: markHandled() called outside ResultHandler.
        $result->markHandled();
    }
}
