<?php

declare(strict_types=1);

namespace App\Web\Confirm;

/**
 * One line of what a confirm says an action takes, with the writes that make it true.
 *
 * An enum implements it, the dialog prints the lines, and a test runs the action and fails on
 * a write no line names. See docs/CODING_STANDARDS.md "A confirm that destroys data".
 */
interface Consequence
{
    /** The line the dialog prints. */
    public function text(): string;

    /**
     * What the action does to the database under this line: `table` for deleted rows and
     * `table.column` for an overwritten column, with `runtime.` before a runtime table.
     *
     * @return list<string>
     */
    public function writes(): array;
}
