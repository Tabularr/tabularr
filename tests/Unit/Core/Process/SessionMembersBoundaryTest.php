<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\SessionMembers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SessionMembersBoundaryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheSmallestSessionExcludesThisProcessAndNonnumericEntries(): void
    {
        $root = $this->createTemporaryDirectory('session-members-boundary');
        $pid = getmypid();
        self::assertNotFalse($pid);
        $member = $pid + 1;
        foreach ([(string) $pid, (string) $member, ($pid + 2) . 'x'] as $entry) {
            mkdir($root . '/' . $entry);
            file_put_contents($root . '/' . $entry . '/stat', '1 (php) S 1 1 2');
        }

        self::assertSame([$member], (new SessionMembers($root))->of(2));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function statFields(): iterable
    {
        yield 'only required fields' => ['(php) S 1 900 42', true];
        yield 'irrelevant group and later field' => ['(php) S 1 unknown 42 unknown', true];
        yield 'session is not wholly numeric' => ['(php) S 1 900 42x 7', false];
        yield 'session is missing' => ['(php) S 1 900', false];
        yield 'closing parenthesis is missing' => ['(php S 1 900 42', false];
    }

    #[DataProvider('statFields')]
    public function testOnlyTheSessionFieldDecidesMembership(string $stat, bool $isMember): void
    {
        $root = $this->createTemporaryDirectory('session-stat-boundary');
        $pid = getmypid();
        self::assertNotFalse($pid);
        $member = $pid + 1;
        mkdir($root . '/' . $member);
        file_put_contents($root . '/' . $member . '/stat', $member . ' ' . $stat);

        self::assertSame($isMember ? [$member] : [], (new SessionMembers($root))->of(42));
    }
}
