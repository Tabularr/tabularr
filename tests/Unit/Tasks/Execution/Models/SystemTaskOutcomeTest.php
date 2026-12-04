<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskTerminalVerdict;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins system task status and attention independently from event eligibility. */
final class SystemTaskOutcomeTest extends TestCase
{
    #[DataProvider('flags')]
    public function testFlagsKeepTheirSeparateContracts(bool $notable, bool $withErrors, string $status): void
    {
        $outcome = new SystemTaskOutcome('  Synced 3 libraries.  ', $notable, $withErrors);
        $verdict = TaskTerminalVerdict::fromOutcome($outcome);

        self::assertSame($notable, $outcome->notable());
        self::assertSame($status, $outcome->terminalStatus());
        self::assertSame('  Synced 3 libraries.  ', $outcome->terminalMessage());
        self::assertSame($status, $verdict->status);
        self::assertSame('Synced 3 libraries.', $verdict->message);
        self::assertSame($withErrors, $verdict->needsAttention);
        self::assertSame($withErrors ? 'Synced 3 libraries.' : null, $verdict->storedMessage());
        self::assertSame($withErrors ? 'warning' : 'info', $verdict->progressLevel());
    }

    /** @return array<string, array{bool, bool, string}> */
    public static function flags(): array
    {
        return [
            'routine clean' => [false, false, 'completed'],
            'notable clean' => [true, false, 'completed'],
            'routine errors' => [false, true, 'completed_with_errors'],
            'notable errors' => [true, true, 'completed_with_errors'],
        ];
    }

    public function testDefaultsAndBlankMessageFallback(): void
    {
        $outcome = new SystemTaskOutcome(" \n\t ");
        $verdict = TaskTerminalVerdict::fromOutcome($outcome);

        self::assertTrue($outcome->notable());
        self::assertFalse($outcome->withErrors);
        self::assertSame('completed', $outcome->terminalStatus());
        self::assertSame('Task completed.', $verdict->message);
        self::assertNull($verdict->storedMessage());
    }
}
