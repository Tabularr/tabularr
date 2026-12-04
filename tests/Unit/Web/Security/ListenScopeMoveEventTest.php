<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Config\AppSettingsRepository;
use App\Config\Deployment\ListenScopeNotice;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Web\Security\ListenScopeMoveEvent;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Events row for a move to this computer, written by one worker once per move.
 */
final class ListenScopeMoveEventTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private ListenScopeNotice $notice;
    private string $recorded = '';
    private bool $claimWins = true;
    /** @var list<array{string, string, string}> */
    private array $claims = [];
    /** @var list<array{EventType, string}> */
    private array $events = [];

    protected function setUp(): void
    {
        $this->notice = new ListenScopeNotice($this->createTemporaryDirectory('listen-move-event') . '/' . ListenScopeNotice::FILE_NAME);
    }

    public function testNoMoveRecordsNothing(): void
    {
        $this->event()->recordOnce();

        self::assertSame([], $this->claims);
        self::assertSame([], $this->events);
    }

    public function testAMoveIsRecordedOnceWithItsTimeClaimed(): void
    {
        self::assertTrue($this->notice->record(new DateTimeImmutable('2026-11-20T03:00:00+00:00'))->isSuccess());

        $this->event()->recordOnce();

        self::assertSame([[ListenScopeMoveEvent::RECORDED_KEY, '', '2026-11-20T03:00:00+00:00']], $this->claims);
        self::assertCount(1, $this->events);
        self::assertSame(EventType::SettingsChanged, $this->events[0][0]);
        self::assertStringContainsString('Other devices no longer reach Tabularr', $this->events[0][1]);
        self::assertStringContainsString('set Authentication Required to Enabled on the ' . SettingsPath::Security->value . ' page. Then set Reachable From to Any Device on the Network', $this->events[0][1]);
    }

    public function testAMoveAlreadyRecordedIsNotRecordedAgain(): void
    {
        self::assertTrue($this->notice->record(new DateTimeImmutable('2026-11-20T03:00:00+00:00'))->isSuccess());
        $this->recorded = '2026-11-20T03:00:00+00:00';

        $this->event()->recordOnce();

        self::assertSame([], $this->claims);
        self::assertSame([], $this->events);
    }

    /** Two workers boot together, and the one that loses the claim writes nothing. */
    public function testALostClaimRecordsNothing(): void
    {
        self::assertTrue($this->notice->record(new DateTimeImmutable('2026-11-20T03:00:00+00:00'))->isSuccess());
        $this->claimWins = false;

        $this->event()->recordOnce();

        self::assertCount(1, $this->claims);
        self::assertSame([], $this->events);
    }

    /** A later move is a new move, so it is told again. */
    public function testALaterMoveIsRecordedAgain(): void
    {
        self::assertTrue($this->notice->record(new DateTimeImmutable('2026-12-01T09:00:00+00:00'))->isSuccess());
        $this->recorded = '2026-11-20T03:00:00+00:00';

        $this->event()->recordOnce();

        self::assertSame([[ListenScopeMoveEvent::RECORDED_KEY, '2026-11-20T03:00:00+00:00', '2026-12-01T09:00:00+00:00']], $this->claims);
        self::assertCount(1, $this->events);
    }

    private function event(): ListenScopeMoveEvent
    {
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturnCallback(fn(): Result => Result::successWithArray(['value' => $this->recorded]));
        $settings->method('compareAndSetString')->willReturnCallback(function (string $key, string $expected, string $value): Result {
            $this->claims[] = [$key, $expected, $value];
            return Result::successWithBool($this->claimWins);
        });
        $events = self::createStub(EventRecorder::class);
        $events->method('record')->willReturnCallback(function (EventType $type, string $message): void {
            $this->events[] = [$type, $message];
        });

        return new ListenScopeMoveEvent(
            $this->notice,
            $settings,
            $events,
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }
}
