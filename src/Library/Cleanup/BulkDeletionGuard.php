<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

use App\Config\Config;

/**
 * The threshold reader for {@see BulkDeletionAssessment}, and the one place that decides an
 * unattended pass has gone too far.
 *
 * It is separate from the assessment so the arithmetic can be tested without a settings store,
 * and so both callers, the boot-time config reconciliation and a scan's missing-file
 * reconcile, read the same key. A second `settingInt()` call elsewhere would be a second
 * threshold the moment either was edited.
 *
 * Only a pass that runs with nobody present is stopped by it. Removing a library on the
 * Libraries settings page is the user stating the intent this exists to confirm.
 *
 * The threshold has a third reader that stops nothing.
 * {@see LibraryDataPurger::previewOrphanedFiles()} asks the same question of the purge it is
 * about to confirm, and the answer changes the wording of the dialog rather than whether it
 * opens. A user who is present may remove any share of the library, and the threshold decides
 * only whether they are told which share.
 */
final class BulkDeletionGuard
{
    public function __construct(private readonly Config $config) {}

    /**
     * Whether the guard is on at all, asked before the counts that feed {@see assess()}.
     *
     * Those counts are two aggregates over `media_files` and are not free on a large library.
     * A threshold of 100 is the off switch, so an install that has turned the guard off does
     * not pay for a measurement it ignores.
     */
    public function isEnabled(): bool
    {
        return $this->config->settingInt('library.bulk_delete_guard_percent') < 100;
    }

    /**
     * The finding for a pass that would soft-delete $affected of $liveTotal live rows.
     *
     * Both counts come from the caller, which takes them with the predicate it is about to
     * write through. {@see BulkDeletionAssessment} says why the measured set and the written
     * set have to be the same one. $earlier is what automatic scans already took, which
     * {@see MissingFilesGuard} counts.
     */
    public function assess(int $affected, int $liveTotal, int $earlier = 0): BulkDeletionAssessment
    {
        return new BulkDeletionAssessment(
            $affected,
            $liveTotal,
            $this->config->settingInt('library.bulk_delete_guard_percent'),
            $earlier,
        );
    }
}
