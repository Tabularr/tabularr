<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * One plan-shape problem {@see QueryPlanAuditor} found in a single statement: a full scan of
 * a hot table, an index seek that left a hot key column unconstrained, or a run-time
 * automatic index on a hot table.
 *
 * It is a value, carried to the log as a notice and, during the integration suite, to the
 * collecting sink that fails the build on any violation.
 */
final readonly class QueryPlanViolation
{
    public const string RULE_SCAN = 'scan';
    public const string RULE_SEEK_INCOMPLETE = 'seek-incomplete';
    public const string RULE_AUTOMATIC_INDEX = 'automatic-index';

    /**
     * The rules confident enough to log a notice at runtime and fail the CI gate.
     *
     * A bare SCAN, rule {@see RULE_SCAN}, is absent. A full read of a hot table is
     * legitimate for an aggregate such as `COUNT(*)`, an integrity sweep or a list export,
     * and at plan time it is indistinguishable from a hot-loop scan, so it is a non-blocking
     * debug advisory. The seek-incomplete rule and a run-time automatic index each carry an
     * explicit expectation and are almost always real.
     *
     * @var list<string>
     */
    public const array BLOCKING_RULES = [
        self::RULE_SEEK_INCOMPLETE,
        self::RULE_AUTOMATIC_INDEX,
    ];

    public function __construct(
        public string $rule,
        public string $table,
        public string $sql,
        public string $detail,
        public string $message,
    ) {}

    /** Whether this violation logs a notice and fails the gate, rather than being a debug advisory. */
    public function isBlocking(): bool
    {
        return in_array($this->rule, self::BLOCKING_RULES, true);
    }
}
