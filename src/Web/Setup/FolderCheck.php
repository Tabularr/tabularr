<?php

declare(strict_types=1);

namespace App\Web\Setup;

/**
 * What the Libraries step says about one folder: whether it is there, how many files it
 * holds, and why it cannot be a library path when it cannot.
 *
 * `$complete` is false when the count stopped at its deadline. `$refusal` is empty unless the
 * folder exists and still cannot be a library path.
 */
final readonly class FolderCheck
{
    public function __construct(
        public FolderState $state,
        public int         $files = 0,
        public bool        $complete = true,
        public string      $refusal = '',
    ) {}
}
