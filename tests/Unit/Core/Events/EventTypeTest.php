<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use App\Core\Events\EventType;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every case's severity and coalescing answer, stated once per case.
 *
 * Both methods are `match` expressions with a `default` arm, which is the shape that
 * hides a missing case: drop `TaskFailed` from the warning arm and it silently becomes
 * Info. A failed task that no longer shows as a failure on the events page, and no
 * longer passes the page's level filter. Nothing about the code looks wrong afterwards,
 * and only a case-by-case assertion notices. `assertCoversEveryCase` is the guard that
 * keeps this file honest when a case is added: a new event type fails here until someone
 * has decided what it means, which is the design decision the enum's own docblock asks
 * for.
 */
final class EventTypeTest extends TestCase
{
    /**
     * @return iterable<string, array{EventType, LogLevel, bool}>
     */
    public static function eventTypes(): iterable
    {
        // case, stored level, whether a repeat bumps a counter instead of adding a row
        $rows = [
            [EventType::TaskStarted, LogLevel::Info, false],
            [EventType::TaskFinished, LogLevel::Info, false],
            [EventType::TaskFailed, LogLevel::Warning, false],
            [EventType::TaskCanceled, LogLevel::Info, false],
            [EventType::WebhookReceived, LogLevel::Info, false],
            [EventType::WebhookRejected, LogLevel::Warning, true],
            [EventType::ConnectionLost, LogLevel::Warning, false],
            [EventType::ConnectionRestored, LogLevel::Info, false],
            [EventType::ConnectionVersionChanged, LogLevel::Info, false],
            [EventType::AppStarted, LogLevel::Info, true],
            [EventType::AppUpdated, LogLevel::Info, false],
            [EventType::DatabaseUpgraded, LogLevel::Info, false],
            [EventType::SettingsChanged, LogLevel::Info, false],
            [EventType::LibraryChanged, LogLevel::Info, false],
            [EventType::ConnectionChanged, LogLevel::Info, false],
            [EventType::ScheduleChanged, LogLevel::Info, false],
            [EventType::BackupCreated, LogLevel::Info, false],
            [EventType::BackupRestored, LogLevel::Info, false],
            [EventType::LoginSucceeded, LogLevel::Info, false],
            [EventType::LoginFailed, LogLevel::Warning, true],
            [EventType::LoginLockout, LogLevel::Warning, true],
            [EventType::Warning, LogLevel::Warning, true],
            [EventType::Error, LogLevel::Error, true],
        ];

        foreach ($rows as [$type, $level, $coalesces]) {
            yield $type->value => [$type, $level, $coalesces];
        }
    }

    #[DataProvider('eventTypes')]
    public function testEachEventTypeStoresTheSeverityItMeans(
        EventType $type,
        LogLevel $level,
        bool $coalesces,
    ): void {
        self::assertSame($level, $type->level());
        self::assertSame($coalesces, $type->coalesces());
    }

    /**
     * A case added to the enum and not to the table above fails here rather than
     * quietly taking the `default` arm's answer.
     */
    public function testEveryCaseIsAccountedFor(): void
    {
        $covered = [];
        foreach (self::eventTypes() as [$type]) {
            $covered[] = $type->value;
        }

        self::assertSame(
            array_map(static fn(EventType $c): string => $c->value, EventType::cases()),
            $covered,
        );
    }

    /** Every case has a label, and no two share one. They are the page's row headings. */
    public function testEveryCaseHasItsOwnLabel(): void
    {
        $labels = array_map(static fn(EventType $c): string => $c->label(), EventType::cases());

        self::assertNotContains('', $labels);
        self::assertSame(count($labels), count(array_unique($labels)));
    }

    /**
     * A run that ends Completed with errors is recorded as the same kind as a failed run, so on
     * 2026-11-28 the Events page showed "'X' finished with errors." under the kind "Task failed".
     * The label names both, as the notification settings describe the same kind.
     */
    public function testTheFailedTaskKindNamesARunThatFinishedWithErrors(): void
    {
        self::assertSame('Task failed or finished with errors', EventType::TaskFailed->label());
    }
}
