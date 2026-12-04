<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The HTMX attributes of a button that opens a task log, for every view that offers one.
 *
 * A log opened from the task monitor or the folder history stacks over it and closes back to
 * it, and every other log opens in the page's own modal anchor. `row-status.js` builds the same URL for the
 * media table's status cell.
 */
final class TaskLogLink
{
    private const string MODAL_ANCHOR = '#task-log-modal-anchor';
    private const string STACK_ANCHOR = '#task-monitor-stack-anchor';

    /** The log of a run, scoped to one file when `$mediaFileId` is set. */
    public static function url(int $jobId, int $mediaFileId = 0, int $fileHistoryId = 0): string
    {
        $query = array_filter(
            ['media_file_id' => $mediaFileId, 'file_history_id' => $fileHistoryId],
            static fn(int $id): bool => $id > 0,
        );

        return '/partials/task-log/' . $jobId . ($query === [] ? '' : '?' . http_build_query($query));
    }

    /** The escaped `hx-*` attributes that load the log into its anchor. */
    public static function attributes(int $jobId, int $mediaFileId = 0, int $fileHistoryId = 0, bool $stacked = false): string
    {
        $anchor = $stacked ? self::STACK_ANCHOR : self::MODAL_ANCHOR;

        return 'hx-get="' . ViewEscape::escape(self::url($jobId, $mediaFileId, $fileHistoryId)) . '"'
            . ' hx-target="' . $anchor . '"'
            . ' hx-sync="' . $anchor . ':queue last"'
            . ' hx-swap="innerHTML"';
    }
}
