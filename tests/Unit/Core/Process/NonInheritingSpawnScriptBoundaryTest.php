<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\NonInheritingSpawn;
use PHPUnit\Framework\TestCase;

final class NonInheritingSpawnScriptBoundaryTest extends TestCase
{
    public function testTheCatchBlockPrintsTheErrorBeforeExitingWithFailure(): void
    {
        $script = NonInheritingSpawn::buildScript('"C:\\php\\php.exe" -f worker.php', 'NUL');

        self::assertStringEndsWith(
            "} catch {\n    Write-Output ('ERR:' + \$_.Exception.Message)\n    exit 1\n}\n",
            $script,
        );
    }
}
