<?php

declare(strict_types=1);

namespace Tests\Support\PlanGate;

use App\Core\Database\QueryPlanViolation;

/**
 * The pure decision behind {@see FailOnViolationsSubscriber}: partitions a run's
 * collected violations into blocking (fail the build) and advisory (visible, but
 * never failing), de-duplicated by (rule, sql). Kept free of `exit()`/output so the
 * gate's pass/fail logic is unit-testable without terminating the process.
 */
final class QueryPlanGateReport
{
    /**
     * @param array<string, QueryPlanViolation> $blocking distinct by (rule, sql)
     * @param array<string, QueryPlanViolation> $advisory distinct by (rule, sql)
     */
    private function __construct(
        private array $blocking,
        private array $advisory,
    ) {}

    /**
     * @param list<QueryPlanViolation> $violations
     */
    public static function build(array $violations): self
    {
        $blocking = [];
        $advisory = [];
        foreach ($violations as $violation) {
            $key = $violation->rule . "\0" . $violation->sql;
            if ($violation->isBlocking()) {
                $blocking[$key] = $violation;
            } else {
                $advisory[$key] = $violation;
            }
        }

        return new self($blocking, $advisory);
    }

    public function hasBlocking(): bool
    {
        return $this->blocking !== [];
    }

    public function advisoryCount(): int
    {
        return count($this->advisory);
    }

    /** Human-readable report of the blocking violations (empty string when none). */
    public function blockingReport(): string
    {
        if ($this->blocking === []) {
            return '';
        }

        $lines = [
            '',
            '════════════════════════════════════════════════════════════════════',
            ' QUERY-PLAN GATE FAILED — ' . count($this->blocking) . ' distinct statement(s) with a bad plan',
            '════════════════════════════════════════════════════════════════════',
        ];
        foreach ($this->blocking as $violation) {
            $lines[] = '';
            $lines[] = '  [' . $violation->rule . '] table=' . $violation->table;
            $lines[] = '    plan: ' . $violation->detail;
            $lines[] = '    sql:  ' . $this->snippet($violation->sql);
            $lines[] = '    fix:  ' . $violation->message;
        }
        $lines[] = '';
        $lines[] = 'Mark a deliberately-intentional statement with /* plan-audit-allow */.';
        $lines[] = '';

        return implode("\n", $lines);
    }

    public function advisoryNotice(): string
    {
        if ($this->advisory === []) {
            return '';
        }

        return sprintf(
            "\n[query-plan gate] %d distinct scan advisory statement(s) (non-blocking; see debug logs).\n",
            count($this->advisory),
        );
    }

    private function snippet(string $sql): string
    {
        $flat = trim((string) preg_replace('/\s+/', ' ', $sql));

        return strlen($flat) > 240 ? substr($flat, 0, 240) . '…' : $flat;
    }
}
