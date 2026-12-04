<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\JobLifecycle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see JobLifecycle::isTerminal} and {@see JobLifecycle::isActive}. The run-state
 * gates that govern first-terminal-write-wins and queue/running eligibility.
 *
 * Pinned exhaustively over every case so adding a new state without classifying it (the
 * "grep every gate when adding a status" hazard) forces a decision here. Load-bearing lines:
 * CompletedWithErrors is terminal but NOT active (a finished run, not a fatal one), and
 * CancelRequested is active but NOT terminal (still winding down).
 */
final class JobLifecycleTest extends TestCase
{
    /** @return array<string, array{0: JobLifecycle, 1: bool, 2: bool}> */
    public static function stateProvider(): array
    {
        // [state, isTerminal, isActive]. Every enum case, classified once.
        return [
            'Queued'              => [JobLifecycle::Queued, false, false],
            'Starting'            => [JobLifecycle::Starting, false, true],
            'Running'             => [JobLifecycle::Running, false, true],
            'CancelRequested'     => [JobLifecycle::CancelRequested, false, true],
            'Completed'           => [JobLifecycle::Completed, true, false],
            'CompletedWithErrors' => [JobLifecycle::CompletedWithErrors, true, false],
            'Failed'              => [JobLifecycle::Failed, true, false],
            'Canceled'            => [JobLifecycle::Canceled, true, false],
        ];
    }

    /**
 * The terminal half of the table above, for the test that only asks that question.
 *
 * PHPUnit 13 warns when a data set carries more arguments than the test accepts, and
 * it is right to: the usual cause is a provider and a signature that have drifted
 * apart. Here they had not, but the two tests genuinely want different columns, so
 * each gets its own narrowing of the one classification rather than a wider signature
 * with a parameter it never reads. `stateProvider()` stays the single source, which
 * is what `testEveryCaseIsCovered()` counts.
 *
 * @return array<string, array{0: JobLifecycle, 1: bool}>
 */
    public static function terminalProvider(): array
    {
        return array_map(
            static fn(array $row): array => [$row[0], $row[1]],
            self::stateProvider(),
        );
    }

    /**
 * The active half of the same table.
 *
 * @return array<string, array{0: JobLifecycle, 1: bool}>
 */
    public static function activeProvider(): array
    {
        return array_map(
            static fn(array $row): array => [$row[0], $row[2]],
            self::stateProvider(),
        );
    }

    #[DataProvider('terminalProvider')]
    public function testIsTerminalMatchesTheClassification(JobLifecycle $state, bool $terminal): void
    {
        self::assertSame($terminal, $state->isTerminal());
    }

    #[DataProvider('activeProvider')]
    public function testIsActiveMatchesTheClassification(JobLifecycle $state, bool $active): void
    {
        self::assertSame($active, $state->isActive());
    }

    public function testEveryCaseIsCovered(): void
    {
        // If a new case is added without a stateProvider row, this fails. Forcing the
        // author to classify it as terminal/active rather than silently defaulting to false.
        self::assertCount(count(JobLifecycle::cases()), self::stateProvider());
    }

    public function testTerminalSqlListCarriesEveryTerminalCaseAndTheLegacySpelling(): void
    {
        // The single authority for `status IN (...)` terminal clauses (markFinished's
        // first-terminal-write-wins guard, both pruners' reap-without-finished_at
        // clauses). Derived from isTerminal() so it cannot drift from the enum; what
        // this pins is the SHAPE consumers interpolate into SQL. Quoted values, no
        // active status ever present, and the legacy 'canceled' spelling old rows
        // still carry.
        $list = JobLifecycle::terminalSqlList();
        $values = array_map(
            static fn(string $piece): string => trim($piece, " '"),
            explode(',', $list),
        );

        foreach (JobLifecycle::cases() as $state) {
            self::assertSame(
                $state->isTerminal(),
                in_array($state->value, $values, true),
                $state->name . ' must appear in the SQL list exactly when it is terminal',
            );
        }
        self::assertSame("'", $list[0], 'values must be quoted SQL literals');
    }

    public function testTerminalSqlValuesHaveClosingQuotes(): void
    {
        self::assertSame("'completed', 'completed_with_errors', 'failed', 'canceled'", JobLifecycle::terminalSqlList());
    }

    /** Active SQL lists preserve queue eligibility and exclude every finished run. */
    public function testActiveSqlLists(): void
    {
        self::assertSame("'starting', 'running', 'cancel_requested'", JobLifecycle::activeSqlList());
        self::assertSame("'queued', 'starting', 'running', 'cancel_requested'", JobLifecycle::activeSqlList(includeQueued: true));
    }

    public function testTerminalAndActiveAreMutuallyExclusive(): void
    {
        // No state may be both over and still-working.
        foreach (JobLifecycle::cases() as $state) {
            self::assertFalse(
                $state->isTerminal() && $state->isActive(),
                $state->name . ' cannot be both terminal and active',
            );
        }
    }

    /** Only a completed run reads 100 percent, and a failed or canceled one keeps its own. */
    public function testOnlyACompletedRunEndsAtFullPercent(): void
    {
        $full = [];
        foreach (JobLifecycle::cases() as $state) {
            if ($state->endsAtFullPercent()) {
                $full[] = $state->value;
            }
        }

        self::assertSame(['completed', 'completed_with_errors'], $full);
        self::assertTrue(JobLifecycle::statusEndsAtFullPercent(' Completed_With_Errors '));
        self::assertFalse(JobLifecycle::statusEndsAtFullPercent('canceled'));
        self::assertFalse(JobLifecycle::statusEndsAtFullPercent('failed'));
        self::assertFalse(JobLifecycle::statusEndsAtFullPercent('done'));
    }
}
