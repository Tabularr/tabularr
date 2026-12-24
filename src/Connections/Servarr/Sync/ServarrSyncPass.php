<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Sync;

use App\Config\Model\PathMapper;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrHistoryImports;
use App\Connections\Servarr\Resolution\ServarrTitlePath;
use App\Core\Progress\WorkProgressListener;
use App\Library\Scanner\ScanFence;
use App\MediaManager\HeldBackAlbums;
use App\MediaManager\MediaManagerSyncStats;
use Closure;

/**
 * What one pass of the media manager sync decided so far, which the shared reconcile and every
 * adapter add to and the reconcile's closing steps read. A pass lives for one call of
 * {@see \App\Connections\Servarr\Services\ServarrSyncService}, so nothing in it outlives the
 * call, which matters because the service outlives a request in worker mode.
 *
 * The ledgers are public arrays, because the adapters fill them title by title and the closing
 * steps read them whole, and a method for each would only rename the array it writes.
 *
 * @phpstan-type TitleVerdicts = array{
 *     context: ServarrContext,
 *     matched: int,
 *     failed: int,
 *     unmatched: array<int, string>,
 *     others: array<string, true>,
 *     judged?: TitlesJudged
 * }
 * @phpstan-type TitlesJudged = array{
 *     none: bool,
 *     found: array<int, array{path: string, id: int}>|null,
 *     folders: array<string, array{titles: array<int, string>, found: array<int, array{path: string, id: int}>|null}>
 * }
 */
final class ServarrSyncPass
{
    public readonly MediaManagerSyncStats $stats;

    /** @var array<int, ServarrContext> the connection of each title the pass reads, by title */
    public array $contexts = [];

    /** How many titles the pass has finished, on one counter across every adapter. */
    public int $processed = 0;

    /** How many titles the pass reads. */
    public int $total = 0;

    /**
     * @var array<int, true> the titles whose read the media manager did not answer, which keep
     *      their owed read due without counting it, so an outage cannot spend a title's reads
     */
    public array $unansweredTitleIds = [];

    /** @var array<string, int> lookups by ID the media manager did not answer, by connection name, for one warning */
    public array $unansweredLookups = [];

    /** @var array<string, true> the connections this pass asks no more lookups by ID, because one went unanswered */
    public array $lookupsOff = [];

    /** @var array<string, true> the connections whose tag and custom format catalogs this pass wrote, by address and connection */
    public array $tagCatalogSynced = [];

    /** @var array<int, true> the connections this pass wrote a title's media manager row for */
    public array $writtenConnectionIds = [];

    /** @var array<string, ServarrCatalog> each address's catalog, by type and address */
    public array $bulkMaps = [];

    /** @var array<string, bool> whether the read of each address's catalog failed, by type and address */
    public array $bulkMapFailed = [];

    /** @var array<string, ServarrHistoryImports> what each address's recent history names, by type and address */
    public array $historyImports = [];

    /** @var array<string, array{string, int}> the connection's name and the titles its history found, by type and address */
    public array $foundInHistory = [];

    /** @var array<int, true> the titles whose media manager row this pass wrote */
    public array $syncedTitleIds = [];

    /** @var list<int> the titles the media manager answered about and holds no item for */
    public array $unmatchedTitleIds = [];

    /** @var array<int, int> the connection of each title it answered it no longer holds, by title */
    public array $releasedConnectionOf = [];

    /** @var array<int, ServarrContext> the context of each connection in $releasedConnectionOf, by connection */
    public array $releasingContexts = [];

    /** @var array<int, true> the connections a lookup, a write, or a read of files failed for in this pass */
    public array $answeredInPart = [];

    /** @var list<int> the titles that matched, so any stale absence row goes */
    public array $matchedTitleIds = [];

    /** @var list<int> the albums no answer placed or ruled out, so any absence row goes */
    public array $unplacedTitleIds = [];

    /** @var array<int, int> the albums whose Lidarr album another title holds, valued by that title */
    public array $heldElsewhereTitleIds = [];

    /**
     * Each connection's title verdicts, which tell a pass that matched nothing, or nothing in a
     * library folder. `unmatched` holds the title paths the connection does not have, by title,
     * and `others` the library folders of a title the connection has or did not answer for.
     *
     * @var array<int, TitleVerdicts>
     */
    public array $titleVerdicts = [];

    /**
     * The path checks of the pass, one per connection. They are built again for every pass and
     * never kept across passes, because a person can edit the mappings between runs.
     *
     * @var array<int, ServarrTitlePath>
     */
    private array $titlePaths = [];

    /**
     * @param bool $forceCompare Whether the pass compares every title with what it holds, as Scan & Update does.
     * @param bool $allowTargetedLookup Whether a title is looked up by its stored ID and its history before the catalog.
     * @param bool $preferBulkPathLookup Whether a title is looked up in the catalog first, as a whole-library scan does.
     * @param ScanFence $catalogFence The titles that may be looked for in the downloaded catalog.
     * @param list<string> $libraryFolders Every library folder a media manager covers, the longest first.
     * @param array<int, true> $handedTitleIds Every title the caller handed over, by title.
     * @param Closure(ServarrContext): ServarrTitlePath $newTitlePath Builds a connection's path check.
     * @param HeldBackAlbums|null $heldBack The albums wave 1 of a parallel scan held back, when this is wave 2's pass.
     */
    public function __construct(
        public readonly bool $forceCompare,
        public readonly bool $allowTargetedLookup,
        public readonly bool $preferBulkPathLookup,
        public readonly ScanFence $catalogFence,
        public readonly array $libraryFolders,
        public readonly array $handedTitleIds,
        private readonly Closure $newTitlePath,
        public readonly ?HeldBackAlbums $heldBack = null,
    ) {
        $this->stats = new MediaManagerSyncStats();
    }

    /**
     * The connection's path check for this pass. Its mapper gives a local candidate the
     * configured spelling of the library path holding it, which is the spelling the file and
     * track lookups compare byte for byte. A context with no connection gets a check of its own.
     */
    public function titlePath(ServarrContext $context): ServarrTitlePath
    {
        $connectionId = $context->getDbId() ?? 0;
        if ($connectionId < 1) {
            return ($this->newTitlePath)($context);
        }

        return $this->titlePaths[$connectionId] ??= ($this->newTitlePath)($context);
    }

    /** The mapper of the connection's path rules for this pass. */
    public function pathMapper(ServarrContext $context): PathMapper
    {
        return $this->titlePath($context)->mapper;
    }

    /** The library folder that holds the title, or '' where none of them does. */
    public function libraryFolderOf(string $titlePath): string
    {
        return ServarrSyncNames::libraryFolderOf($titlePath, $this->libraryFolders);
    }

    /** Counts one more title finished and moves the progress bar to it. */
    public function completeTitle(WorkProgressListener $progress, string $detail): void
    {
        $this->processed++;
        $progress->advance($this->processed, $this->total, $detail);
    }
}
