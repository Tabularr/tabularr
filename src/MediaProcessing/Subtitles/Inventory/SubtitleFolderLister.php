<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

use App\Core\Files\FolderListing;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;

/**
 * Lists a folder's entry names once, behind {@see UnreachableRootGuard}.
 *
 * A listing costs about 0.1 ms per entry on an SMB share and a stat about 6 ms per file, so
 * the inventory reads names only, one listing per folder. The guard times one `is_dir()` of
 * the folder rather than the listing, because a large folder on a healthy share lists slower
 * than the guard's slow-probe mark and would read as unreachable.
 */
final readonly class SubtitleFolderLister
{
    public function __construct(
        private UnreachableRootGuard $guard,
        private LoggerInterface $logger,
    ) {}

    /**
     * The folder's entry names, or null when the folder was not listed.
     *
     * @return list<string>|null
     */
    public function entries(string $folder): ?array
    {
        $exists = $this->guard->directoryExists($folder);
        if ($exists !== true) {
            $this->logger->verbose(
                ($exists === null ? 'Skipped listing ' . LogText::path($folder) . ', its storage is marked unreachable.' : 'No folder at ' . LogText::path($folder) . '.'),
                LogChannel::SUBTITLE_INVENTORY,
            );

            return null;
        }

        $entries = @FolderListing::scan(WindowsLongPath::forPhp($folder));
        if ($entries === false) {
            $this->logger->verbose('Could not list ' . LogText::path($folder) . '.', LogChannel::SUBTITLE_INVENTORY);

            return null;
        }

        return array_values(array_filter($entries, static fn(string $entry): bool => $entry !== '.' && $entry !== '..'));
    }
}
