<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandLine;
use PHPUnit\Framework\TestCase;

final class CommandLineCompositionTest extends TestCase
{
    public function testAppendingAListPreservesEveryPrefixAndArgumentWithoutChangingTheOriginal(): void
    {
        $original = CommandLine::fromPrefix(['frankenphp', 'php-cli'])->with('bin/worker.php');
        $appended = $original->withAll(['--name', 'Movie 100%!', '', '--limit', '0']);

        self::assertSame(['frankenphp', 'php-cli', 'bin/worker.php', '--name', 'Movie 100%!', '', '--limit', '0'], $appended->argv());
        self::assertSame(['frankenphp', 'php-cli', 'bin/worker.php'], $original->argv());
        self::assertNotSame($original, $appended);
        self::assertSame($original, $original->withAll([]));
    }
}
