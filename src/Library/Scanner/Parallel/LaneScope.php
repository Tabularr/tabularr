<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Library\Scanner\ScanFence;

/**
 * Everything a lane child needs to do its job, as one JSON file the parent writes and the
 * child reads. See docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".
 *
 * It is a file rather than argv because the scope is a title-path list, thousands of
 * filesystem paths on a large scan. Windows caps a command line at about 32k characters and
 * quotes paths by its own rules, per {@see \App\Core\Process\CommandLine}. Neither limit
 * applies to a file, and the child parses what the parent wrote.
 *
 * `parentPid` is what a child stops on rather than a diagnostic. Canceling a scan kills the
 * parent's PID and nothing else, because the scan path carries no cooperative cancellation
 * token, so a child that does not notice its parent died would keep syncing against a canceled
 * job. It polls this alongside the job's own cancel flag.
 */
final readonly class LaneScope
{
    /**
     * @param list<string> $titlePaths Title paths this lane enriches, which is a QUICK
     *        shape's scope. A force shape ignores it and works from `$scanDirectories`.
     * @param list<string> $scanDirectories The scan's own directory scope. Provider scoping
     *        on a quick shape; the whole scope on a force one.
     * @param int $cancelJobId The `jobs` row to poll for cancellation, or 0 when there is none.
     * @param int $parentPid The scanning process; the child exits when it dies.
     * @param string $progressFile NDJSON file the child appends its progress events to.
     * @param bool $force Run the force variant of this lane's calls. It is the twin of the
     *        sequential path's `forcePopulate*` branch, same scope and same flags.
     * @param bool $fullWalk Media-server lane, deep tier: distrust the incremental baseline.
     * @param bool $preferBulkPathLookup Servarr force variant's lookup strategy, decided by
     *        the parent (it reads a setting the child would otherwise have to re-resolve).
     * @param list<int> $skipTitleIds The scan's deferred set. This lane must not touch
     *        these titles and must record no verdict for them.
     * @param bool $skipMusicSections Media-server lane: leave music sections entirely alone,
     *        watermark included, because some album is deferred to wave 2.
     * @param string $providerPass Metadata provider lane: the `MetadataProviderPassKind` value the
     *        scan's gates give its type.
     * @param bool $coversEveryLibrary Metadata provider lane: whether the scan covers every library.
     * @param string $inboxFile Metadata provider lane: the NDJSON file the parent tells it through.
     * @param string $stateKey Metadata provider lane: the scan run's key in
     *        {@see ProviderLaneStateRepository}, under which the lane saves its state when it ends
     *        its process to wait. An empty key keeps the lane waiting in its process.
     * @param ScanFence $fence The scan's fence, which every pass of the lane hands on with its
     *        work, so a lane reads nothing outside the scan's paths. See {@see ScanFence}.
     * @param list<WaveTwoPass> $waveTwoPasses A wave 2 lane's passes, in the order it makes them,
     *        and none for a wave 1 lane. See {@see WaveTwoPass}.
     * @param bool $recheck Metadata provider lane: the scan rechecks, as Deep Scan & Update does,
     *        so the lane writes only what differs. See {@see \App\MetadataProvider\MetadataProviderSyncContext::$recheck}.
     */
    public function __construct(
        public EnrichmentLane $lane,
        public array $titlePaths,
        public array $scanDirectories,
        public int $cancelJobId,
        public int $parentPid,
        public string $progressFile,
        public bool $force = false,
        public bool $fullWalk = false,
        public bool $preferBulkPathLookup = false,
        public array $skipTitleIds = [],
        public bool $skipMusicSections = false,
        public string $providerPass = '',
        public bool $coversEveryLibrary = false,
        public string $inboxFile = '',
        public string $stateKey = '',
        public ?ScanFence $fence = null,
        public array $waveTwoPasses = [],
        public bool $recheck = false,
    ) {}

    /** Whether this is a wave 2 lane, which makes the passes the scanning process gave it. */
    public function isWaveTwo(): bool
    {
        return $this->waveTwoPasses !== [];
    }

    /** The scan's fence, which holds every library when the parent gave none. */
    public function fence(): ScanFence
    {
        return $this->fence ?? ScanFence::everyLibrary();
    }

    /** @return Result<string> The encoded payload. */
    public function encode(): Result
    {
        $encoded = Json::encodeStored([
            'lane' => $this->lane->value,
            'titlePaths' => $this->titlePaths,
            'scanDirectories' => $this->scanDirectories,
            'cancelJobId' => $this->cancelJobId,
            'parentPid' => $this->parentPid,
            'progressFile' => $this->progressFile,
            'force' => $this->force,
            'fullWalk' => $this->fullWalk,
            'preferBulkPathLookup' => $this->preferBulkPathLookup,
            'skipTitleIds' => $this->skipTitleIds,
            'skipMusicSections' => $this->skipMusicSections,
            'providerPass' => $this->providerPass,
            'coversEveryLibrary' => $this->coversEveryLibrary,
            'inboxFile' => $this->inboxFile,
            'stateKey' => $this->stateKey,
            'fence' => $this->fence()->toSaved(),
            'waveTwoPasses' => array_map(static fn(WaveTwoPass $pass): array => $pass->toSaved(), $this->waveTwoPasses),
            'recheck' => $this->recheck,
        ], 0);
        if ($encoded === null) {
            return Result::invalidJsonFailure('Could not encode lane scope for the child process: ' . json_last_error_msg());
        }
        return Result::successWithString($encoded);
    }

    /** @return Result<self> */
    public static function decode(string $json): Result
    {
        /** @var mixed $decoded */
        $decoded = Json::decodeStored($json, $jsonError);
        if ($jsonError !== null) {
            return Result::invalidJsonFailure('Failed to decode lane scope: ' . $jsonError);
        }

        if (!is_array($decoded)) {
            return Result::invalidJsonFailure('Lane scope payload is not an object.');
        }

        $lane = EnrichmentLane::tryFrom(Cast::toString($decoded['lane'] ?? ''));
        if ($lane === null) {
            return Result::invalidArgumentFailure('Lane scope names an unknown lane.', LogLevel::Error);
        }

        // Every shape field defaults to the quick shape when absent, so a child from an
        // older build reads a newer payload as the conservative variant rather than
        // mis-parsing it. See the class docblock on EnrichmentLane.
        return Result::successWithObject(new self(
            $lane,
            Cast::toNonEmptyStringList($decoded['titlePaths'] ?? []),
            Cast::toNonEmptyStringList($decoded['scanDirectories'] ?? []),
            Cast::toInt($decoded['cancelJobId'] ?? 0),
            Cast::toInt($decoded['parentPid'] ?? 0),
            Cast::toString($decoded['progressFile'] ?? ''),
            (bool) ($decoded['force'] ?? false),
            (bool) ($decoded['fullWalk'] ?? false),
            (bool) ($decoded['preferBulkPathLookup'] ?? false),
            Cast::toPositiveIntList($decoded['skipTitleIds'] ?? []),
            (bool) ($decoded['skipMusicSections'] ?? false),
            Cast::toString($decoded['providerPass'] ?? ''),
            (bool) ($decoded['coversEveryLibrary'] ?? false),
            Cast::toString($decoded['inboxFile'] ?? ''),
            Cast::toString($decoded['stateKey'] ?? ''),
            ScanFence::fromSaved($decoded['fence'] ?? null),
            array_values(array_filter(
                array_map(WaveTwoPass::fromSaved(...), is_array($decoded['waveTwoPasses'] ?? null) ? $decoded['waveTwoPasses'] : []),
                static fn(?WaveTwoPass $pass): bool => $pass !== null,
            )),
            (bool) ($decoded['recheck'] ?? false),
        ));
    }

}
