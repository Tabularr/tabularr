<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\Deployment\RetiredClaimCodeNotice;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Models\LogLevel;
use App\Core\Utils\SettingsPath;
use App\Web\Security\RetiredClaimCodeEvent;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Events row for a claim code that provisioning removed, written once by the worker that
 * takes the notice.
 */
final class RetiredClaimCodeEventTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $runtime = '';
    /** @var list<array{EventType, string}> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->runtime = $this->createTemporaryDirectory('retired-claim-code');
    }

    public function testNoRemovalRecordsNothing(): void
    {
        $this->event()->recordOnce();

        self::assertSame([], $this->events);
    }

    public function testARemovalIsRecordedOnceAsAnInfoRow(): void
    {
        $notice = RetiredClaimCodeNotice::atPath($this->runtime);
        self::assertTrue($notice->record(new DateTimeImmutable('2026-11-28T03:00:00+00:00'))->isSuccess());

        $this->event()->recordOnce();
        // A second worker, or a later boot, finds the notice taken.
        $this->event()->recordOnce();

        self::assertCount(1, $this->events);
        self::assertSame(EventType::SettingsChanged, $this->events[0][0]);
        self::assertSame(LogLevel::Info, $this->events[0][0]->level());
        self::assertSame(
            'Tabularr removed the claim code that nobody had entered, because a new install no longer asks for a claim code unless it is turned on. '
            . 'Set up sign-in on the Security step of Setup, or on the ' . SettingsPath::Security->value . ' page.',
            $this->events[0][1],
        );
        self::assertSame('', $notice->retiredAt());
    }

    private function event(): RetiredClaimCodeEvent
    {
        $events = self::createStub(EventRecorder::class);
        $events->method('record')->willReturnCallback(function (EventType $type, string $message): void {
            $this->events[] = [$type, $message];
        });

        return new RetiredClaimCodeEvent(RetiredClaimCodeNotice::atPath($this->runtime), $events);
    }
}
