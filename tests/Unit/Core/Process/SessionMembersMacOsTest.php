<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\SessionMembers;
use PHPUnit\Framework\TestCase;

/**
 * On a Mac the members come from `ps` and `getsid()`, because there is no `/proc` and `ps`
 * prints 0 in its session column.
 */
final class SessionMembersMacOsTest extends TestCase
{
    public function testEveryProcessOfTheSessionIsAMemberWhateverItsGroup(): void
    {
        $sessions = [1 => 1, 500 => 500, 510 => 500, 511 => 500, 600 => 600];
        $members = $this->members(array_keys($sessions), $sessions)->of(500);

        self::assertSame([500, 510, 511], $members);
    }

    public function testAProcessThatLeftBetweenTheListAndTheQueryIsSkipped(): void
    {
        self::assertSame([801], $this->members([800, 801], [801 => 801])->of(801));
    }

    public function testAFailedPsAndASessionBelowTwoHaveNoMembers(): void
    {
        self::assertSame([], $this->members(null, [500 => 500])->of(500));
        self::assertSame([], $this->members([1], [1 => 1])->of(1));
    }

    public function testTheCallingProcessIsNeverAMember(): void
    {
        $self = (int) getmypid();

        self::assertSame([], $this->members([$self], [$self => 900])->of(900));
    }

    /** A Mac never reads a `/proc` that something else mounted, and Linux never asks `ps`. */
    public function testOnlyTheMacAsksPs(): void
    {
        $asked = false;
        $ps = static function () use (&$asked): array {
            $asked = true;

            return [];
        };

        (new SessionMembers('/proc-missing', HostPlatform::Linux, $ps))->of(500);

        self::assertFalse($asked);
    }

    /**
     * @param ?list<int> $pids
     * @param array<int, int> $sessions
     */
    private function members(?array $pids, array $sessions): SessionMembers
    {
        return new SessionMembers(
            '/proc-missing',
            HostPlatform::MacOs,
            static fn(): ?array => $pids,
            static fn(int $pid): ?int => $sessions[$pid] ?? null,
        );
    }
}
