<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

/**
 * What {@see MissingFilesGuard::judge()} found, with the time it began, so
 * {@see MissingFilesGuard::withMarkedSince()} counts what another scan marked since.
 */
final readonly class MissingFilesJudgment
{
    /** @param int $markedBefore Files already marked at `$judgedAt` or later when it was made. */
    public function __construct(
        public BulkDeletionAssessment $assessment,
        public string $judgedAt,
        public int $markedBefore,
    ) {}
}
