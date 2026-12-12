<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Core\Health\SystemHealthService;
use App\Core\Logging\LoggerInterface;
use App\Core\Notices\NoticeKind;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryNoticeRepository;
use Tests\Support\StubHealthCheck;

/**
 * The aggregator behind the topbar badge and Settings → Status.
 *
 * Note what is deliberately NOT asserted here: that repeated reads are served from a
 * cache. The service once cached its aggregate under the config namespace, and that was
 * a bug. A boot error appended by another process (a scheduler dying at 3am bumps no
 * cache namespace) stayed invisible until an unrelated settings save. The checks run
 * live now; the expensive probe is cached inside ToolAvailability, where the config
 * namespace genuinely governs its answer.
 */
final class SystemHealthServiceTest extends TestCase
{
    /** @param list<HealthIssue> $issues */
    private function check(array $issues): StubHealthCheck
    {
        return new StubHealthCheck($issues);
    }

    private function issue(
        string $key,
        HealthSeverity $severity,
        string $title,
        bool $dismissable = false,
        string $fingerprint = '',
    ): HealthIssue {
        return new HealthIssue(
            $key,
            $severity,
            $title,
            'message for ' . $key,
            '',
            '',
            $dismissable,
            $fingerprint,
        );
    }

    /**
     * @param list<StubHealthCheck> $checks
     */
    private function service(
        array $checks,
        ?InMemoryNoticeRepository $dismissals = null,
    ): SystemHealthService {
        return new SystemHealthService(
            $checks,
            $dismissals ?? new InMemoryNoticeRepository(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    public function testReportsNoIssuesWhenEveryCheckIsClean(): void
    {
        $service = $this->service([$this->check([]), $this->check([])]);

        self::assertSame([], $service->issues());
    }

    public function testMergesIssuesFromEveryCheck(): void
    {
        $service = $this->service([
            $this->check([$this->issue('a', HealthSeverity::Warning, 'A')]),
            $this->check([$this->issue('b', HealthSeverity::Warning, 'B')]),
        ]);

        self::assertSame(['a', 'b'], array_map(static fn(HealthIssue $i): string => $i->key, $service->issues()));
    }

    /**
     * Errors first, then alphabetically. The badge takes its color from the head of this
     * list, and a list that reshuffles between renders reads as if something changed.
     */
    public function testOrdersErrorsBeforeWarningsAndIsStableWithin(): void
    {
        $service = $this->service([
            $this->check([
                $this->issue('w2', HealthSeverity::Warning, 'Zulu warning'),
                $this->issue('w1', HealthSeverity::Warning, 'Alpha warning'),
            ]),
            $this->check([$this->issue('e1', HealthSeverity::Error, 'Some error')]),
        ]);

        self::assertSame(
            ['e1', 'w1', 'w2'],
            array_map(static fn(HealthIssue $i): string => $i->key, $service->issues()),
        );
        self::assertSame(HealthSeverity::Error, $service->issues()[0]->severity);
    }

    /**
     * The badge must reflect a fault the moment it exists. A boot error can be appended
     * by any process at any time, so the service may never serve yesterday's answer.
     * This pins the liveness the cache removal bought: a check whose issues change
     * between calls is believed immediately.
     */
    public function testAChangedCheckIsReflectedOnTheVeryNextRead(): void
    {
        $check = $this->check([]);
        $service = $this->service([$check]);

        self::assertSame([], $service->issues());

        $check->issues = [$this->issue('boot.errors', HealthSeverity::Error, 'Boot error')];

        // PHPStan cannot see the public-property mutation on the stub.
        // @phpstan-ignore return.type
        $keys = array_map(static fn(HealthIssue $issue): string => $issue->key, $service->issues());
        self::assertSame(['boot.errors'], $keys);
    }

    public function testHidesADismissableIssueWhoseFingerprintMatchesTheLedger(): void
    {
        $dismissals = new InMemoryNoticeRepository();
        $dismissals->seed(NoticeKind::Health, 'task.failures', '100');

        $service = $this->service([
            $this->check([
                $this->issue('task.failures', HealthSeverity::Warning, 'A task failed', true, '100'),
                $this->issue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg missing'),
            ]),
        ], $dismissals);

        self::assertSame(['tool.ffmpeg'], array_map(static fn(HealthIssue $i): string => $i->key, $service->issues()));
    }

    /** The report counts the issues a dismissal hides, so Status never calls them no problem. */
    public function testTheReportCountsTheDismissedIssues(): void
    {
        $dismissals = new InMemoryNoticeRepository();
        $dismissals->seed(NoticeKind::Health, 'task.failures', '100');
        $issues = [
            $this->issue('task.failures', HealthSeverity::Warning, 'A task failed', true, '100'),
            $this->issue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg missing'),
        ];

        $report = $this->service([$this->check($issues)], $dismissals)->report();
        self::assertSame(['tool.ffmpeg'], array_map(static fn(HealthIssue $i): string => $i->key, $report->issues));
        self::assertSame(1, $report->dismissed);
        self::assertFalse($report->allClear());

        $onlyDismissed = $this->service([$this->check([$issues[0]])], $dismissals)->report();
        self::assertSame([], $onlyDismissed->issues);
        self::assertFalse($onlyDismissed->allClear(), 'A dismissed issue is still there.');
        self::assertTrue($this->service([$this->check([])], $dismissals)->report()->allClear());
    }

    public function testStickyIssuesIgnoreTheLedgerEvenWhenTheKeyMatches(): void
    {
        $dismissals = new InMemoryNoticeRepository();
        $dismissals->seed(NoticeKind::Health, 'tool.ffmpeg', 'anything');

        $service = $this->service([
            $this->check([$this->issue('tool.ffmpeg', HealthSeverity::Warning, 'FFmpeg missing')]),
        ], $dismissals);

        self::assertSame(['tool.ffmpeg'], array_map(static fn(HealthIssue $i): string => $i->key, $service->issues()));
    }

    public function testANewerFingerprintKeepsTheDismissableIssueVisible(): void
    {
        $dismissals = new InMemoryNoticeRepository();
        $dismissals->seed(NoticeKind::Health, 'task.failures', '100');

        $service = $this->service([
            $this->check([$this->issue('task.failures', HealthSeverity::Warning, 'A task failed', true, '101')]),
        ], $dismissals);

        self::assertSame(['task.failures'], array_map(static fn(HealthIssue $i): string => $i->key, $service->issues()));
    }

    /**
     * A dismissable issue with NO fingerprint is never hidden, whatever the ledger says.
     *
     * The fingerprint is what makes a dismissal specific to the condition that was
     * dismissed. It is how "I have seen this" stops meaning "never tell me about this
     * key again". An issue that carries none has nothing to compare, so the only safe
     * reading is that it has not been dismissed; hiding it would let one acknowledgment
     * silence that check permanently, including for a different fault that reuses the key
     * later.
     */
    public function testADismissableIssueWithNoFingerprintIsNeverHidden(): void
    {
        $dismissals = new InMemoryNoticeRepository();
        $dismissals->seed(NoticeKind::Health, 'trash.size', '');

        $service = $this->service([
            $this->check([$this->issue('trash.size', HealthSeverity::Warning, 'Trash is large', true, '')]),
        ], $dismissals);

        self::assertSame(
            ['trash.size'],
            array_map(static fn(HealthIssue $i): string => $i->key, $service->issues()),
        );
    }

    public function testIssueReturnsTheUnfilteredLiveIssue(): void
    {
        $dismissals = new InMemoryNoticeRepository();
        $dismissals->seed(NoticeKind::Health, 'task.failures', '100');
        $issue = $this->issue('task.failures', HealthSeverity::Warning, 'A task failed', true, '100');

        $service = $this->service([$this->check([$issue])], $dismissals);

        self::assertSame([], $service->issues());
        $live = $service->issue('task.failures');
        self::assertNotNull($live);
        self::assertSame('100', $live->fingerprint);
        self::assertTrue($live->dismissable);
    }

    public function testIssueReturnsNullWhenTheKeyIsAbsent(): void
    {
        $service = $this->service([$this->check([])]);

        self::assertNull($service->issue('task.failures'));
    }
}
