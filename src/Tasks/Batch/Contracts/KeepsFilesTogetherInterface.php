<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor some of whose files the run works in one batch, such as files that trade names, whose
 * old names the library has to read before one of them is given away.
 *
 * {@see \App\Tasks\Batch\Processors\FilesKeptTogether} puts the batches that hold files of one group
 * together, whatever the run's batch mode is, so each other file keeps a batch as the mode gives it.
 */
interface KeepsFilesTogetherInterface
{
    /**
     * The groups of files that go in one batch, asked once the processor has its files in order.
     *
     * @return list<list<string>> Each file is in one group at most.
     */
    public function filesKeptTogether(): array;
}
