<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Config\SettingsRegistry;
use App\Core\Files\RemoteRenameWait;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/** The wait ends when this host sees the rename, or at the deadline. */
final class RemoteRenameWaitTest extends TestCase
{
    private const string OLD = '/media/Show/E01 [EN+JA].mkv';
    private const string NEW = '/media/Show/E01 [JA].mkv';

    private SettableMonotonicClock $clock;
    private int $probes = 0;

    protected function setUp(): void
    {
        $this->clock = new SettableMonotonicClock();
    }

    public function testARenameThisHostAlreadySeesEndsTheWaitAtOnce(): void
    {
        self::assertTrue($this->waitSeeingTheRenameAfter(0)->untilSeen(self::OLD, self::NEW));
        self::assertSame(2, $this->probes);
    }

    public function testAnOldNameTheClientStillAnswersForIsWaitedOut(): void
    {
        self::assertTrue($this->waitSeeingTheRenameAfter(3.4)->untilSeen(self::OLD, self::NEW));
    }

    public function testARenameThisHostNeverSeesFailsAtTheDeadline(): void
    {
        $wait = $this->waitSeeingTheRenameAfter(SettingsRegistry::REMOTE_RENAME_WAIT_SECONDS + 1);

        self::assertFalse($wait->untilSeen(self::OLD, self::NEW));
        self::assertGreaterThanOrEqual(1_000 + SettingsRegistry::REMOTE_RENAME_WAIT_SECONDS, $this->clock->now());
    }

    public function testALookNowAnswersAtOnceAndNeverWaits(): void
    {
        self::assertTrue($this->waitSeeingTheRenameAfter(0)->seenNow(self::OLD, self::NEW));
        self::assertFalse($this->waitSeeingTheRenameAfter(3.4)->seenNow(self::OLD, self::NEW));
        self::assertLessThan(1_001.5, $this->clock->now(), 'a look now probes each path once and does not sleep');
    }

    /** A client whose cache answers with the old names until the given number of seconds pass. */
    private function waitSeeingTheRenameAfter(float $seconds): RemoteRenameWait
    {
        $seenAt = $this->clock->now() + $seconds;

        return new RemoteRenameWait($this->clock, function (string $path) use ($seenAt): bool {
            ++$this->probes;
            $seen = $this->clock->now() >= $seenAt;
            $this->clock->advance(0.25);

            return $path === self::OLD ? !$seen : $seen;
        });
    }
}
