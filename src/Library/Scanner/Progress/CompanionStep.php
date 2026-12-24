<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

use App\Library\ValueObjects\ScanWorkload;
use Override;

/**
 * The check of the companion files, such as subtitles and artwork beside a video, over the titles
 * the walk changed, priced per title. It runs after every walk and goes over files, so the
 * Changed Folders row shows after it.
 */
final class CompanionStep extends ScanStep
{
    /**
     * Time in microseconds the companion check takes per changed title. Its one read took about
     * 0.26 s for a large library's 13,800 titles.
     */
    public const int TITLE_COST_MICROSECONDS = 18;

    #[Override]
    protected function estimateFrom(ScanWorkload $whole): float
    {
        return $whole->newTitles() * $this->unitSeconds();
    }

    #[Override]
    public function unitSeconds(): float
    {
        return self::seconds(self::TITLE_COST_MICROSECONDS);
    }

    #[Override]
    public function goesOverFiles(): bool
    {
        return true;
    }
}
