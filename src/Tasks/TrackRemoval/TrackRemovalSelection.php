<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Tasks\Batch\Results\FileReportDetail;

/** The removal plan and any missing original-language explanation. */
final readonly class TrackRemovalSelection
{
    /**
     * @param list<TrackRemovalMatch> $removed
     * @param list<FileReportDetail> $details One line per track saying why it goes or stays.
     * @param bool $keepNeedsMissingOriginal The keep list names `original`, and the title has none.
     */
    public function __construct(public array $removed, public ?string $notice = null, public array $details = [], public bool $keepNeedsMissingOriginal = false) {}
}
