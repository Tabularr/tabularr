<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Models\Result;

/**
 * Contract every plan DTO implements. A plan is the structured, per-file instruction set
 * for a plan-driven task, the third input kind alongside targets and options. A modal
 * authors one manually and a planner authors one at run time, and both produce a DTO that
 * satisfies this interface.
 *
 * `fromArray()` validates untrusted JSON, from the launch input or the persisted
 * `job_inputs.plan_json`, and yields either the typed DTO or a logged failure `Result`.
 * `targetPaths()` exposes the launch-time paths the plan operates on, so the launch
 * pipeline and the worker derive discovery targets from the plan itself.
 */
interface PlanInterface
{
    /**
     * Validate a raw, untrusted plan array into a typed DTO.
     *
     * @param array<string, mixed> $raw
     * @return Result<self>
     */
    public static function fromArray(array $raw): Result;

    /**
     * The launch-time target paths this plan operates on, one per entry, in the same order
     * as {@see entries()}. They derive `target_paths` when the launch input carries none,
     * where the plan is the discovery.
     *
     * @return list<string>
     */
    public function targetPaths(): array;

    /**
     * The plan's per-file entries, in plan order, parallel to {@see targetPaths()}. The
     * batch adapter re-resolves each entry's path and seeds the registry, so a task looks
     * its entry up by the resolved file path.
     *
     * @return list<PlanEntryInterface>
     */
    public function entries(): array;
}
