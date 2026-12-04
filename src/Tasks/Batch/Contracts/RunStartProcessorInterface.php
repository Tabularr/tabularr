<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * Optional lifecycle hook for a processor that looks at every file of the run before its first
 * batch. It settles no file, and one that cannot go on says so in its batches.
 */
interface RunStartProcessorInterface
{
    /** @param list<string> $files The files the run found, in its order. */
    public function beforeRun(array $files): void;
}
