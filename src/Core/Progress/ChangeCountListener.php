<?php

declare(strict_types=1);

namespace App\Core\Progress;

/**
 * A progress listener that also takes how many of the units a pass has checked so far it found
 * changed, such as the titles whose stored data a metadata provider's answer changed.
 *
 * A library scan's bar prices the merge that ends the scan by it, because the merge rewrites a
 * title a source changed, which costs it far more than a title it reads and leaves. A service
 * tells a listener that implements this interface after each {@see WorkProgressListener::advance()}
 * and asks nothing of one that does not.
 */
interface ChangeCountListener
{
    /**
     * @param int $changed The units found changed so far in the pass.
     * @param int $checked The units checked so far, counted as the same call's `advance()` counts them.
     */
    public function countChanged(int $changed, int $checked): void;
}
