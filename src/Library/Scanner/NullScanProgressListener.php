<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Progress\ProgressCount;
use App\Library\Contracts\ScanProgressListener;
use App\Library\ValueObjects\ScanPhase;
use Override;

/**
 * The no-op {@see ScanProgressListener}, used by every scan nobody is watching, such as the
 * CLI scanner and the tests, so the scanner never branches on a null listener.
 */
final class NullScanProgressListener implements ScanProgressListener
{
    #[Override]
    public function onScanProgress(ScanPhase $phase, int $percent, string $message, ?ProgressCount $checked = null): void
    {
        // Empty, because nothing is observing this scan.
    }
}
