<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use App\Core\Events\EventBuffer;
use App\Core\Events\EventEntry;
use App\Core\Events\EventType;
use App\Core\Logging\LogRecord;
use App\Core\Models\LogLevel;
use PHPUnit\Framework\TestCase;

/** Controlled fixtures for curated-outcome versus technical-Health event policy. */
final class EventFailurePolicyTest extends TestCase
{
    public function testTaskFailureHasOneCuratedOutcomeAndOneDistinctTechnicalCondition(): void
    {
        $buffer = new EventBuffer();
        $buffer->beginJobScope(41);
        $buffer->record(EventType::TaskFailed, "'Convert subtitles' failed.", 'worker', 10);
        $buffer->write($this->log(LogLevel::Error, 'ffmpeg exited with code 1.', 'TaskWorkerService'));

        $events = $buffer->drain();
        self::assertSame(['task.failed', 'error'], $this->types($events));
        self::assertSame([41, 41], array_map(static fn(EventEntry $event): ?int => $event->jobId, $events));
        self::assertNotSame($events[0]->message, $events[1]->message);
    }

    public function testLoginFailureAndLockoutEachPairAReadableOutcomeWithTechnicalDetail(): void
    {
        $buffer = new EventBuffer();
        $buffer->record(EventType::LoginFailed, 'Failed sign-in attempt from 203.0.113.9.', 'index', 10);
        $buffer->write($this->log(LogLevel::Warning, 'Sign-in failed for "owner" from 203.0.113.9.', 'AuthController'));
        $buffer->record(EventType::LoginLockout, 'Too many failed sign-ins from 203.0.113.9; sign-in is temporarily locked.', 'index', 10);

        $events = $buffer->drain();
        self::assertSame(['login.failed', 'warning', 'login.lockout'], $this->types($events));
        self::assertNotSame($events[0]->message, $events[1]->message);
    }

    public function testMalformedWebhookHasOneIntegrationOutcomeAndDistinctDiagnosticDetail(): void
    {
        $buffer = new EventBuffer();
        $buffer->write($this->log(LogLevel::Warning, 'servarrWebhook no file path in payload (event=).', 'TriggerHookController'));
        $buffer->record(
            EventType::WebhookRejected,
            'Sonarr webhook rejected because the payload did not identify an event or file.',
            'index',
            10,
        );

        $events = $buffer->drain();
        self::assertSame(['warning', 'webhook.rejected'], $this->types($events));
        self::assertNotSame($events[0]->message, $events[1]->message);
    }

    public function testConnectionTransitionsRemainCuratedWithoutProbeHealthNoise(): void
    {
        $buffer = new EventBuffer();
        $buffer->record(EventType::ConnectionLost, 'Lost the connection to Sonarr.', 'background-runner', 11);
        $buffer->record(EventType::ConnectionRestored, 'The connection to Sonarr is back.', 'background-runner', 11);

        self::assertSame(
            ['connection.lost', 'connection.restored'],
            $this->types($buffer->drain()),
        );
    }

    public function testAWarningDuringATaskProducesOneJobLinkedHealthEvent(): void
    {
        $buffer = new EventBuffer();
        $buffer->beginJobScope(99);
        $buffer->write($this->log(LogLevel::Warning, 'One file could not be parsed.', 'SubtitleParser'));

        $events = $buffer->drain();
        self::assertCount(1, $events);
        self::assertSame('warning', $events[0]->type);
        self::assertSame(99, $events[0]->jobId);
    }

    /**
     * @param list<EventEntry> $events
     * @return list<string>
     */
    private function types(array $events): array
    {
        return array_map(static fn(EventEntry $event): string => $event->type, $events);
    }

    private function log(LogLevel $level, string $message, string $category): LogRecord
    {
        return new LogRecord($level, $message, '2026-08-31 12:00:00.000 +00:00', 'test', 1, $category);
    }
}
