<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * Work a task run does as it starts, before its own writes, so a page that a person opens while
 * the run writes does not do it, such as building the Folder views a page read in the last day,
 * see {@see \App\Web\Query\KeptFolderViews::buildBeforeRun()}. It runs through
 * {@see SharedCountRefresher::prepareBeforeRun()}, which a web request never calls.
 */
interface RunStartBuild
{
    /** Builds what the run's first pages would otherwise build, and costs a read when it is current. */
    public function buildBeforeRun(): void;
}
