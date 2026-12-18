<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * What adding a launch's folders to the folders a waiting scan owes changes: the folders no owed
 * folder covers, the owed folders a new one holds and replaces, and the owed folders that cover a
 * new one, which are asked for again. See {@see ScanFoldersOwedRepository::addToWaitingScan()}.
 */
final readonly class FolderPlan
{
    /**
     * @param list<string> $added
     * @param list<string> $replaced
     * @param list<string> $askedAgain
     */
    public function __construct(
        public array $added,
        public array $replaced,
        public array $askedAgain,
    ) {}
}
