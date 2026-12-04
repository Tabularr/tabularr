<?php

declare(strict_types=1);

namespace Tabularr\ScriptTasks;

use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;

final class Passing
{
    /** @return Result<string> */
    public function describe(int $bytes): Result
    {
        $when = new \DateTimeImmutable('2026-01-01');

        return Result::successWithString(strtoupper(Sibling::label()) . (new ByteFormatter())->format($bytes) . $when->format('Y') . PHP_EOL);
    }
}
