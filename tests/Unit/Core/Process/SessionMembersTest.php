<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\SessionMembers;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The members of a session are read from each process's `/proc/<pid>/stat`. */
final class SessionMembersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $proc;

    protected function setUp(): void
    {
        $this->proc = $this->createTemporaryDirectory('proc');
    }

    public function testEveryProcessOfTheSessionIsAMemberWhateverItsGroup(): void
    {
        $this->process(500, 'php', ppid: 1, group: 500, session: 500);
        $this->process(510, 'timeout', ppid: 500, group: 510, session: 500);
        $this->process(511, 'mediainfo', ppid: 510, group: 510, session: 500);
        $this->process(600, 'other', ppid: 1, group: 600, session: 600);

        $members = (new SessionMembers($this->proc))->of(500);
        sort($members);

        self::assertSame([500, 510, 511], $members);
    }

    public function testACommandNameWithSpacesAndParenthesesIsReadFromTheLastParenthesis(): void
    {
        $this->process(700, 'sh) (x y', ppid: 1, group: 700, session: 42);

        self::assertSame([700], (new SessionMembers($this->proc))->of(42));
    }

    public function testAProcessThatLeftAndAnEntryThatIsNoProcessAreSkipped(): void
    {
        mkdir($this->proc . '/800');
        mkdir($this->proc . '/self');
        $this->process(801, 'php', ppid: 1, group: 801, session: 801);

        self::assertSame([801], (new SessionMembers($this->proc))->of(801));
    }

    public function testNoProcTableAndASessionBelowTwoHaveNoMembers(): void
    {
        $this->process(1, 'init', ppid: 0, group: 1, session: 1);

        self::assertSame([], (new SessionMembers($this->proc . '/missing'))->of(500));
        self::assertSame([], (new SessionMembers($this->proc))->of(1));
    }

    private function process(int $pid, string $name, int $ppid, int $group, int $session): void
    {
        mkdir($this->proc . '/' . $pid);
        file_put_contents(
            $this->proc . '/' . $pid . '/stat',
            sprintf("%d (%s) S %d %d %d 0 -1 4194560 100 0 0 0\n", $pid, $name, $ppid, $group, $session),
        );
    }
}
