<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\MissingApiKeyText;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Library\Contracts\ScanProgressListener;
use App\Library\Scanner\Progress\MediaInfoReadCosts;
use App\Library\Scanner\Progress\MetadataProviderStep;
use App\Library\Scanner\Progress\ScanStepCatalog;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\MediaInfo\DetailedMediaInfoMode;
use App\Nfo\Scan\NfoReadingPaths;
use App\Nfo\Scan\NfoWalkFactory;

/**
 * Builds the per-scan {@see ScanProgressReporter}.
 *
 * A reporter is scan-scoped state, taking its plan from that run's gates and its listener from
 * whoever launched it, so it is never a container singleton. NoNewOfInjectableClassRule allows
 * a factory to call `new` on a class with typed dependencies, as
 * {@see RowUpdatePublisherFactory} does for the row-update publisher.
 */
final class ScanProgressReporterFactory
{
    /**
     * The clock is a required dependency, because PHP-DI never autowires an optional
     * constructor parameter and an optional clock would arrive as null in production while
     * looking fine in tests.
     */
    public function __construct(
        private readonly MonotonicClock       $clock,
        private readonly LoggerInterface      $logger,
        private readonly ProviderAvailability $providerAvailability,
        private readonly Config               $config,
        private readonly ScanWorkloadCounter  $workloadCounter,
        private readonly ?LibraryRegistry     $libraryRegistry = null,
        private readonly ?NfoWalkFactory      $nfoWalks = null,
    ) {}

    /**
     * The reporter for a real scan, carrying the phase plan `$gates` and the usable connections
     * imply, and reporting to `$listener`. Its media info step prices its reads by the configured
     * workers and parse speed.
     */
    public function create(ScanGates $gates, ScanProgressListener $listener): ScanProgressReporter
    {
        $plan = $this->plan($gates);
        $reporter = new ScanProgressReporter(
            $plan,
            $listener,
            $this->clock,
            $this->logger,
            new ScanStepCatalog($this->mediaInfoCosts(), $gates->shouldPopulateMediaInfo()),
            $this->workloadCounter,
        );
        if ($this->config->settingBool('scan.parallel_enrichment')) {
            MetadataProviderStep::runAsLanes($reporter, self::lanedProviders($gates, $plan));
        }

        return $reporter;
    }

    /**
     * The provider phases a scan whose enrichment runs in lanes runs as lanes: each one whose pass
     * runs as a lane, in a plan with media info or a media manager or media server beside it.
     *
     * @return list<ScanPhase>
     */
    private static function lanedProviders(ScanGates $gates, ScanPlan $plan): array
    {
        if ($plan->enrichmentPhases() === []) {
            return [];
        }

        return array_values(array_filter(
            ScanPhase::metadataProviders(),
            static fn(ScanPhase $phase): bool => $plan->includes($phase)
                && ($gates->metadataProviderPass($phase->metadataProviderType() ?? '')?->runsAsLane() ?? false),
        ));
    }

    /**
     * What a MediaInfo read costs a real scan's bar, scaled by the configured workers and the level
     * a scan reads at, and with the number of new files a scan reads in detail while Detailed
     * MediaInfo is Automatic, whose scans otherwise read at the fast level.
     */
    public function mediaInfoCosts(): MediaInfoReadCosts
    {
        $mode = DetailedMediaInfoMode::fromStored($this->config->settingString(DetailedMediaInfoMode::SETTING));

        return new MediaInfoReadCosts(
            $this->config->getMediaInfoWorkers(),
            $mode->scanSpeed(),
            detailedUpTo: $mode->detailedScanLimit(),
        );
    }

    /**
     * Builds the runtime plan after discounting the providers this install cannot reach.
     *
     * The reachability rule is {@see ProviderAvailability}'s rather than this factory's,
     * because the checklist a scan publishes and the Force Update entries the menus offer come
     * from the same fact, or the app offers work it will not plan.
     */
    public function plan(ScanGates $gates): ScanPlan
    {
        return ScanPlan::fromGates($gates, $this->providerAvailability->connectionTypes(), $this->readsNfo());
    }

    /** Whether a library path reads its NFO files or holds some Tabularr wrote, so a walk has a pass for them. */
    private function readsNfo(): bool
    {
        return $this->nfoWalks?->paths()->anyNoted()
            ?? ($this->libraryRegistry !== null && new NfoReadingPaths($this->libraryRegistry->getLibraries())->any());
    }

    /**
     * Which enabled connections the gates ask for and the plan leaves out for want of an API key,
     * as {@see MissingApiKeyText::clause()} words it, or an empty string.
     */
    public function missingApiKeys(ScanGates $gates): string
    {
        $every = array_map(
            static fn(ConnectionTypeDescriptor $descriptor): string => $descriptor->type,
            ConnectionTypes::all(),
        );
        $plan = ScanPlan::fromGates($gates, $every);
        $asked = [];
        foreach ([...ScanPhase::mediaManagers(), ...ScanPhase::mediaServers(), ...ScanPhase::metadataProviders()] as $phase) {
            if ($plan->includes($phase)) {
                $asked[] = $phase->value;
            }
        }

        return MissingApiKeyText::clause($this->providerAvailability->keylessConnections($asked));
    }

    /**
     * What reports the walk of the folders that changed during a scan on `$scan`'s Changed
     * Folders row: the walk reports to a reporter of its own whose files step that row follows,
     * so the walk's counts never touch the scan's Files row.
     */
    public function changedFolders(ScanProgressReporter $scan): ChangedFolderProgress
    {
        $progress = new ChangedFolderProgress($scan, $this->clock);
        $progress->follow(new ScanProgressReporter(
            ScanPlan::fromGates(new ScanGates(reconcileFiles: true), []),
            $progress,
            $this->clock,
            $this->logger,
        ));

        return $progress;
    }

    /**
     * An inert reporter with an empty plan and nobody listening. A collaborator initializes its
     * per-scan reporter property with this, so the property is always a real object and the
     * phase calls need no null check.
     */
    public function inert(): ScanProgressReporter
    {
        return new ScanProgressReporter(
            ScanPlan::fromGates(new ScanGates(), []),
            new NullScanProgressListener(),
            $this->clock,
            $this->logger,
        );
    }
}
