<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * A plan that writes its files into one folder it names, which a launch asks the write policy
 * about before any job exists. Each write is still refused by {@see \App\Core\Files\FileTransfer}
 * on its own, so this check decides only whether the launch says no up front.
 */
interface WritesIntoFolder
{
    /** The folder the plan writes into, as the request named it. */
    public function destinationFolder(): string;
}
