<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\CountFormatter;

/**
 * The most selected files a dialog that loads every one of them opens on, and the sentence that
 * says why a larger selection does not open.
 *
 * Move, Copy, Delete, and Bulk Rename read each selected file and draw it in the dialog, so a
 * selection of every row of a large library ran PHP out of memory, or took most of a minute
 * first. Each dialog checks the count before it reads anything, so a selection past its
 * ceiling answers at once with a sentence that says what to choose instead.
 */
final readonly class SelectionCeiling
{
    /**
     * @param string $action The dialog's name, such as "Move".
     * @param string $instead What to choose instead, which ends the sentence that begins
     *     "Select fewer files, or".
     */
    public function __construct(
        private string $action,
        private int $max,
        private string $instead,
    ) {}

    /** The sentence that refuses `$selected` files, or "" when the dialog opens on them. */
    public function refusal(int $selected): string
    {
        if ($selected <= $this->max) {
            return '';
        }

        return $this->action . ' opens at most ' . CountFormatter::format($this->max) . ' files at once, and this selection holds '
            . CountFormatter::format($selected) . '. Select fewer files, or ' . $this->instead . '.';
    }
}
