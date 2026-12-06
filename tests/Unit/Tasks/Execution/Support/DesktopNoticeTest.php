<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\DesktopNotice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rule a desktop window raises a notification by when a run ends: always for a run a person
 * started, and for a run nobody started only when it brings news a person acts on.
 */
final class DesktopNoticeTest extends TestCase
{
    /** @return iterable<string, array{string, ?TaskOutcome, bool}> */
    public static function runs(): iterable
    {
        $nothingNew = new SystemTaskOutcome('0.1.0 is the newest release on the beta channel.', false);
        $newVersion = new SystemTaskOutcome('Update available: 0.2.0.', true, news: true);
        $notableOnly = new SystemTaskOutcome('Pruned 40 rows.', true);
        $summary = new TaskRunSummary(total: 12, evaluated: 12, failed: 0, skipped: 0, changed: 3);

        yield 'a person pressed Run Now, nothing new' => ['manual', $nothingNew, true];
        yield 'a person ran it from the command line' => ['cli', $summary, true];
        yield 'a person pressed Run Now on a schedule' => ['schedule-manual', $nothingNew, true];
        yield 'a person pressed Scan Libraries' => ['scan-all', $summary, true];
        yield 'a person started it and it failed' => ['manual', null, true];
        yield 'a schedule found nothing new' => ['schedule', $nothingNew, false];
        yield 'a schedule found a new version' => ['schedule', $newVersion, true];
        yield 'a schedule ran a notable but quiet task' => ['schedule', $notableOnly, false];
        yield 'a scheduled run failed' => ['schedule', null, false];
        yield 'a catch-up run found nothing' => ['schedule-catchup', $nothingNew, false];
        yield 'the folder watcher started a scan' => ['watch', $summary, false];
        yield 'a trigger from Sonarr' => ['sonarr', $summary, false];
        yield 'Tabularr started it on its own' => ['auto', $notableOnly, false];
        yield 'Tabularr found a new version on its own' => ['auto', $newVersion, true];
        yield 'an API call started it' => ['external', $summary, false];
        yield 'an origin nobody knows' => ['', $summary, false];
    }

    #[DataProvider('runs')]
    public function testARunRaisesANotificationOnlyWhenAPersonStartedItOrItBringsNews(string $origin, ?TaskOutcome $outcome, bool $raised): void
    {
        self::assertSame($raised, DesktopNotice::raised($origin, $outcome));
        self::assertSame([DesktopNotice::KEY => $raised], DesktopNotice::extra($origin, $outcome));
    }

    public function testABatchRunNeverBringsNewsOfItsOwn(): void
    {
        self::assertFalse((new TaskRunSummary(total: 5, evaluated: 5, failed: 0, skipped: 0, changed: 5))->bringsNews());
    }
}
