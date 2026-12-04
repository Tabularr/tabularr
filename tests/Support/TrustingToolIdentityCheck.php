<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Process\ExternalTool;
use App\Core\Process\ToolIdentityCheck;

/** An identity check that takes every program for the tool it was found as. */
final class TrustingToolIdentityCheck implements ToolIdentityCheck
{
    public function mismatch(ExternalTool $tool, string $path): ?string
    {
        return null;
    }
}
