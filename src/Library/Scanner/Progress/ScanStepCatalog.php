<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Library\ValueObjects\ScanPhase;

/**
 * Which class each scan step is, the one place a step is told apart by its phase. A new scan step
 * is a class of its own and a line here, and the progress reporter, the time it sums, and the
 * checklist need nothing else.
 */
final readonly class ScanStepCatalog
{
    /**
     * @param MediaInfoReadCosts $mediaInfoCosts What a MediaInfo read costs with this install's
     *        settings, see {@see \App\Library\Scanner\ScanProgressReporterFactory::mediaInfoCosts()}.
     * @param bool $readsUnreadMediaInfo Whether the scan's media info step reads the files an
     *        earlier scan left unread, which a plain scan and Scan & Update do.
     */
    public function __construct(
        private MediaInfoReadCosts $mediaInfoCosts = new MediaInfoReadCosts(),
        private bool               $readsUnreadMediaInfo = false,
    ) {}

    /** A new step for `$phase`, which knows nothing of its scan until it is attached. */
    public function stepFor(ScanPhase $phase): ScanStep
    {
        return match (true) {
            $phase === ScanPhase::reconcile() => new WalkStep($phase),
            $phase === ScanPhase::companions() => new CompanionStep($phase),
            $phase === ScanPhase::nfo() => new NfoStep($phase),
            $phase === ScanPhase::mediaInfo() => new MediaInfoStep($phase, $this->mediaInfoCosts, $this->readsUnreadMediaInfo),
            $phase === ScanPhase::unlisted() => new UnlistedFileStep($phase),
            $phase === ScanPhase::merge() => new MergeStep($phase),
            $phase->mediaManagerType() !== null => new MediaManagerStep($phase),
            $phase->mediaServerType() !== null => new MediaServerStep($phase),
            default => new MetadataProviderStep($phase),
        };
    }
}
