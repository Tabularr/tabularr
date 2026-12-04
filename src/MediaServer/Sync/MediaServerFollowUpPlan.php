<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

/**
 * The next follow-up read: the titles it covers, the summary its task shows, and when it may
 * start. See {@see MediaServerOwedReads::nextFollowUp()}.
 */
final readonly class MediaServerFollowUpPlan
{
    /**
     * @param list<string> $titlePaths sorted
     * @param int $startsAt Unix time the last of its titles falls due.
     */
    public function __construct(
        public array $titlePaths,
        public string $summary,
        public int $startsAt,
    ) {}
}
