<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;

/**
 * Marks a task's string constant as one of its own reasons for leaving a file as it was.
 *
 * The constant holds the text the task monitor shows, with a `{name}` placeholder for each
 * value it carries, and `when` says when the task gives it. The task's manual page shows both
 * through `tools/export-task-catalog.php`, and the task builds the reason for one file with
 * {@see TaskSkip::of()}. `TaskSkipReasonMustBeDeclaredRule` holds the two together.
 */
#[\Attribute(\Attribute::TARGET_CLASS_CONSTANT)]
#[ScriptTaskApi('Declares a task\'s own reason, so its manual page lists it.')]
final readonly class SkipReason
{
    /**
     * @param string $when The Markdown the manual page shows beside the reason, which ends in a
     *     period. It is one sentence where one says it, and more where the condition needs more.
     * @param bool $blocked Whether the task could not do its work on the file, such as a name
     *     that is taken. The file needed nothing otherwise, and the two are drawn apart.
     */
    public function __construct(
        public string $when,
        public bool   $blocked = false,
    ) {}
}
