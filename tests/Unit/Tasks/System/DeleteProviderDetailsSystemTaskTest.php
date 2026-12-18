<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Tasks\System\DeleteProviderDetailsSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\SystemTaskLines;

/** Delete Provider Details names the connections it cleared, and its bar counts the rows deleted. */
final class DeleteProviderDetailsSystemTaskTest extends TestCase
{
    public function testTheLineNamesTheConnectionsAndTheBarCountsTheRows(): void
    {
        $outcome = DeleteProviderDetailsSystemTask::cleared(['TMDB', 'TheTVDB'], 1250);

        self::assertSame('Cleared the details of TMDB and TheTVDB. 1,250 rows deleted.', $outcome->terminalMessage());
        SystemTaskLines::assertLeavesTheCountToTheBar($outcome);
    }
}
