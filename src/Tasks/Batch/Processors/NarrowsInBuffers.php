<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

/**
 * Writes {@see \App\Tasks\Batch\Contracts\NarrowsFoundFilesInterface::narrowFoundFiles()} as its
 * three steps over one buffer that holds the whole run, so a run that holds its whole list and a
 * run that narrows a buffer at a time ask a processor the same steps.
 */
trait NarrowsInBuffers
{
    /**
     * @param list<string> $files
     * @return list<string>
     */
    public function narrowFoundFiles(array $files): array
    {
        $this->beginNarrowing();

        return [...$this->narrowBuffer($files), ...$this->filesAfterNarrowing()];
    }
}
