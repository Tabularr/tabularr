<?php

declare(strict_types=1);

namespace App\Library\RecentChanges;

use App\Connections\Registry\Connection;

/**
 * What a scan's read of one part of a media server's changes found, before the scan's own pass
 * reads the titles it names.
 *
 * The titles join that server's scope in the scan, and the cursor is saved only once the pass
 * read them, through {@see RecentChangesSync::finishScanRead()}, so a scan that stops before
 * then leaves the part for the next reader, the task or the next scan. The folders the changes
 * name that Tabularr does not hold are queued for a scan of their own only by the read that saves
 * the cursor, so scans that read the same changes in a row queue each folder once.
 * docs/LIBRARY_SCAN_CONTRACT.md "A scan reads what each media server says changed before it reads
 * the server" states the rule.
 */
final readonly class ScanFeedRead
{
    /**
     * @param list<string> $titlePaths the title folders Tabularr holds that the changes name, which the scan's pass reads
     * @param array<string, list<string>> $titleItemIds every id of the server's that a change gave each of those titles, by title folder, where a change gave one
     * @param list<string> $namedTitlePaths every title folder the changes name, whether Tabularr holds it or not
     * @param bool $upToPresent whether the read took every change the server saved up to the moment it answered at
     * @param ConnectionChangeCursor|null $cursor the cursor to save once the pass read the titles, or null when there is nothing to save
     * @param list<string> $scanFolders the title folders the changes name that Tabularr does not hold, which are queued for a scan of their own when the cursor is saved
     * @param array<string, list<string>> $scanFolderItemIds every id of the server's that a change gave each of those folders, by title folder, where a change gave one, which the queued scan fetches the folder's title by
     */
    public function __construct(
        public Connection $connection,
        public array $titlePaths = [],
        public array $titleItemIds = [],
        public array $namedTitlePaths = [],
        public bool $upToPresent = false,
        public ?ConnectionChangeCursor $cursor = null,
        public int $changes = 0,
        public array $scanFolders = [],
        public array $scanFolderItemIds = [],
    ) {}
}
