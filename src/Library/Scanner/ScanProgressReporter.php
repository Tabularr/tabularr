<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Progress\ChangeCountListener;
use App\Core\Progress\ProgressCount;
use App\Core\Progress\Stage;
use App\Core\Progress\StageSnapshot;
use App\Core\Progress\StageState;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\MonotonicClock;
use App\Library\Contracts\ScanProgressListener;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\ScanPlan;
use App\Library\ValueObjects\ScanWorkload;
use App\MediaManager\MediaManagerReadPace;
use App\MediaServer\Support\MediaServerWalkProgress;
use Override;

/**
 * The per-scan progress state: which phase is running, how far into it the run is, and what that
 * means as one overall percent and one human line.
 *
 * It is the only place that knows how to turn phase events into what the dashboard shows, and it
 * is handed to the enrichment services as a {@see WorkProgressListener}, which it implements
 * against the current phase, so a service loops and calls `advance()` without knowing anything
 * about scans, phases or percentages.
 *
 * Two behaviors exist to remove the symptom of a scan that looks frozen. The percent comes from
 * {@see ScanPlan}, so every phase owns a real slice of the bar rather than only the reconcile
 * walk. The message also carries a liveness suffix, because long stretches of a scan have no
 * countable units, such as building the file list, an API-bound Servarr page or a Plex section
 * walk. Rather than let the line sit unchanged and look hung, the reporter appends how long the
 * current step has been running once it passes {@see LIVENESS_AFTER_SECONDS}, so a run that is
 * working without counting still ticks.
 *
 * The bar of a scan that walks the files, a plain scan, Scan & Update, or a deep scan, is spent
 * by time once the walk's first slice returns, {@see sizeWalk()}. Every step is then sized in
 * the seconds {@see ScanCostModel} predicts for the whole walk: what the walked slices found,
 * and what the slices still to walk are expected to hold, {@see unwalkedNewFiles()}. A forced
 * pass is sized by every title in scope, {@see countTitlesIn()}, and wave 1 lasts as long as
 * the slowest of media info and the forced lanes. A step is re-sized when it counts its own
 * work. The bar is the time earned over the time predicted, and while the walk runs it stays
 * within the walk's share. On production's first scans, one walk whole and one in 12 slices
 * with the media servers' count, it stays within 3 and 5 points of the elapsed time, and on its
 * Scan & Update within 2. Every other scan shape spends {@see ScanPlan}'s weights.
 *
 * An instance is per-scan and short-lived, because {@see LibraryScanner} builds one at the top
 * of `scan()`, so no state survives into the next scan on a long-lived FrankenPHP worker.
 *
 * @phpstan-type LaneState array{done: int, total: int, note: string, fraction: float, ceiling: float, closed: bool, within: float, pass: string, base: float, span: float, firstSpan: float, firstDone: bool, heldSeconds: float, heldSince: float|null, heldUntil: float|null, passName: string, passNumber: int, passWorked: bool, workedPasses: list<string>, passCounts: array<int, array{int, int}>, passNames: array<int, string>, walk: ProgressCount|null}
 */
final class ScanProgressReporter implements WorkProgressListener, ChangeCountListener
{
    /**
     * How long a step may go without its unit count changing before the message starts
     * reporting elapsed time. It is short enough that a scan which looks stalled proves itself
     * alive quickly, and long enough that a healthy fast phase never shows the suffix.
     */
    private const int LIVENESS_AFTER_SECONDS = 20;

    /** The part of a media server's fraction its first pass owns while unsettled libraries wait for wave 2. */
    private const float FILL_FIRST_PASS_SHARE = 0.5;

    private ?ScanPhase $phase = null;
    private int $done = 0;
    private int $total = 0;
    private string $detail = '';

    /**
     * The count of the walk the sequential phase is inside, such as the tracks of one music
     * library, which the count cell shows for a phase that counts no units of its own, or null.
     */
    private ?ProgressCount $walk = null;

    /**
     * How far into the current unit the sequential phase has got, from 0 to 1.
     *
     * It is monotone within a unit and resets only when `$done` moves, because a phase may cross
     * the same unit twice, as a music library's track pass and then its album pass do, and
     * letting the second pass restart the fraction at 0 would walk the bar backwards. It reads
     * as at least this far through this library, which is the reading that never rewinds.
     */
    private float $within = 0.0;

    /** When the current phase started, which the liveness suffix measures from. */
    private float $phaseStartedAt = 0.0;

    /** When the current phase's unit count or note last changed. */
    private float $lastChangeAt = 0.0;

    /**
     * The concurrent group's phases in plan order, or [] when no group is open.
     *
     * @var list<ScanPhase>
     */
    private array $groupPhases = [];

    /**
     * Per-lane state while a group is open.
     *
     * `fraction` is kept separately from done and total and never decreases, because a lane
     * that revises its total upward mid-run, as the Servarr lane does while it learns its title
     * count in stages, would otherwise shrink its own contribution and rewind the bar.
     *
     * `ceiling` is the share of the phase the current pass owns, which is 1.0 unless
     * {@see holdLaneAt()} says otherwise, and `closed` is presentational, so a lane can be handed
     * to a later pass without the bar rewinding. See both methods.
     *
     * `within` is the same within-a-unit estimate the sequential path keeps, held per lane,
     * because a media-server lane crosses one library for tens of minutes and its `done` does not
     * move while it does.
     *
     * `pass` names the pass a lane with several is in, as in `pass 2 of 3: music`, and leads its
     * note. `base` and `span` are the slice of the lane's fraction the current pass owns, so a
     * pass counts its own work from 0 and the bar still never rewinds.
     *
     * `firstSpan` is the slice of the fraction the lane's wave-1 pass owns, below 1.0 only on a
     * held lane, and `firstDone` says that pass ended. `heldSeconds` is the time the lane's
     * wave-2 passes are expected to take, which sizes its share of the bar. `heldSince` is when
     * its first wave-2 pass started and `heldUntil` when its last one closed, which give its pace.
     *
     * `passName`, `passNumber` and `passWorked` describe the pass in progress, and
     * `workedPasses` names the passes that did any work. A finished row names only those.
     * `passCounts` holds what each pass counted, by pass number, and `passNames` the name each
     * finished pass had, so a finished row with several counting passes names each with its own
     * count rather than showing the last pass's.
     *
     * @var array<string, LaneState>
     */
    private array $lanes = [];

    /**
     * When each stage's count or note last changed, keyed by phase value, which the row's
     * liveness clause reads. One clock for the whole line cannot say which of five lanes went
     * quiet.
     *
     * @var array<string, float>
     */
    private array $stageChangedAt = [];

    /**
     * The held lanes whose first pass has ended and whose next pass has not started, keyed by
     * phase value. Such a row waits for media info, then for its turn in wave 2, rather than
     * working, so it carries no liveness clause.
     *
     * @var array<string, true>
     */
    private array $waitingLanes = [];

    /** The group's own lane, media info on a scan, which the waiting lanes wait for first. */
    private ?ScanPhase $groupOwnLane = null;

    /**
     * The time wave 1 is expected to take from the group's own lane's file count, for a lane
     * {@see sizeMediaInfo()} did not size, or 0 until that lane reports one. See
     * {@see waveOneSeconds()}.
     */
    private float $laneWaveOneSeconds = 0.0;

    /** When the open group began, which wave 1's time is measured from. */
    private float $groupStartedAt = 0.0;

    /**
     * Seconds the media servers' lanes are expected to run their first pass beside media info,
     * or 0 when none runs as a lane. See {@see sizeServerLanes()}.
     */
    private float $serverLaneSeconds = 0.0;

    /** When every lane of the open group finished its first pass, or null while one has not. */
    private ?float $waveOneEndedAt = null;

    /**
     * The closed group's members, keyed by phase value, and how long the group ran. A scan
     * spent by time counts the group once, by its own length, because its members overlap.
     *
     * @var array<string, true>
     */
    private array $closedGroup = [];

    private float $closedGroupSeconds = 0.0;

    /** What the walk found to do, or null until it returns. A scan that walks is spent by time from then. */
    private ?ScanWorkload $workload = null;

    /**
     * The new media files the media servers count in the scope's unscanned folders, and of
     * those the music files, which size the slices a sliced walk has yet to reach. See
     * {@see expectWalk()}.
     */
    private int $expectedNewFiles = 0;

    private int $expectedNewAudioFiles = 0;

    /** The slices the walk has sized, which give its own rate per slice. */
    private int $walkedSlices = 0;

    /**
     * The titles the database holds in the scope, by {@see \App\Config\Model\MediaKind} value,
     * which size a forced pass. See {@see countTitlesIn()}.
     *
     * @var array<string, int>
     */
    private array $knownTitles = [];

    /**
     * Seconds each forced media manager and media server lane is expected to take over its
     * first pass beside media info, keyed by phase value. Wave 1 lasts as long as the slowest of
     * them and media info. See {@see ScanCostModel::forcedFirstPassSeconds()}.
     *
     * @var array<string, float>
     */
    private array $laneFirstPassSeconds = [];

    /**
     * The share of a forced lane's first pass, or of a provider's titles, after which its own
     * pace sizes what is left.
     */
    private const float PACE_AFTER_SHARE = 0.1;

    /**
     * Seconds each media server's wave-2 pass will spend reading the libraries an earlier scan
     * left unsettled, keyed by phase value. See {@see sizeFill()}.
     *
     * @var array<string, float>
     */
    private array $fillSeconds = [];

    /**
     * The pace each media manager measured on its last pass, keyed by phase value, which prices
     * the new albums the walk finds. See {@see ScanWorkloadCounter::readPaces()}.
     *
     * @var array<string, MediaManagerReadPace>
     */
    private array $readPaces = [];

    /** Seconds media info will spend on the files an earlier scan left unread. See {@see expectUnreadMediaInfo()}. */
    private float $unreadMediaInfoSeconds = 0.0;

    /**
     * The folders the walk reads, null for every library, which {@see sizeWalk()} hands the fill
     * estimate. See {@see walksIn()}.
     *
     * @var list<string>|null
     */
    private ?array $walkRoots = null;

    /**
     * Whether the scan was given no paths, so the fill estimate prices it as a scan of every
     * library even when its walk leaves out a library path it could not open. See
     * {@see walksIn()}.
     */
    private bool $givenNoPaths = false;

    /**
     * Each phase's predicted seconds, keyed by phase value. The walk's workload sets them all,
     * and a phase's own count replaces its estimate once {@see $sizedByCount} holds it.
     *
     * @var array<string, float>
     */
    private array $estimates = [];

    /** @var array<string, true> */
    private array $sizedByCount = [];

    /**
     * How many titles each metadata provider has found changed of those it checked so far, keyed
     * by phase value, which prices the merge until the scan counts what changed before it. See
     * {@see countProviderChanges()}.
     *
     * @var array<string, array{int, int}>
     */
    private array $providerChanges = [];

    /** The titles the sources changed this run, which the scan counts as its merge starts, or null before. */
    private ?int $changedTitles = null;

    /** The titles owed a merge, which the merge step repays after its own titles. See {@see expectOwedMerges()}. */
    private int $owedMergeTitles = 0;

    /** The merge step's own titles, which it counts before the owed ones it repays. */
    private int $mergeOwnTotal = 0;

    /**
     * How far each metadata provider's lane has got through its pass, from 0 to 1, keyed by phase
     * value. A provider with a lane is listed from the group's start.
     *
     * @var array<string, float>
     */
    private array $providerLaneShares = [];

    /**
     * Each metadata provider lane's last count, which its row shows before its stage begins.
     *
     * @var array<string, array{int, int}>
     */
    private array $providerLaneCounts = [];

    /**
     * When each provider's lane started, and how long it ran once its stage ended, which its row
     * shows. The bar spends only the stage's own time, because the group's time holds the rest.
     *
     * @var array<string, float>
     */
    private array $providerLaneStartedAt = [];

    /** @var array<string, float> */
    private array $providerLaneElapsed = [];

    /**
     * Each metadata provider pass's titles and the fetches counted before it, with the series
     * among them, keyed by phase value. A pass with a count is sized by it, not by the walk.
     *
     * @var array<string, array{titles: int, due: int, dueSeries: int}>
     */
    private array $providerDue = [];


    /**
     * The metadata provider lanes whose process has ended to wait, keyed by phase value, until
     * their next count.
     *
     * @var array<string, true>
     */
    private array $providerLaneEnded = [];

    /** The seconds each audio file and each other file of the slice being walked earns. */
    private float $reconcileAudioFileSeconds = 0.0;

    private float $reconcileOtherFileSeconds = 0.0;

    /** The seconds of work the walk's comparison and media info have done, at their files' costs. */
    private float $reconcileSecondsDone = 0.0;

    private float $mediaInfoSecondsDone = 0.0;

    /** The furthest plan position begun, from 0. A phase before it that never began ran no time. */
    private int $reachedIndex = -1;

    /** The scan's time earned at the last update, in seconds. See {@see timePercent()}. */
    private float $timeEarned = 0.0;

    /** How far along the band the bar last stood, from 0 to 1, on a scan spent by time. */
    private float $timeShare = 0.0;

    /** The last percent a scan spent by time published, which the bar never goes below. */
    private int $timePercent = 0;

    /**
     * The last percent the open group published. A later estimate may size wave 1 larger, and
     * the bar holds rather than rewinds when it does.
     */
    private int $groupPercent = 0;

    /** The group's time earned at the last update, in seconds. See {@see groupDisplay()}. */
    private float $lastEarned = 0.0;

    /** How far along the group's band the bar last stood, from 0 to 1. */
    private float $lastDisplay = 0.0;

    /**
     * What each media server read, as titles and files matched, keyed by phase value. A server
     * row counts no units, so its finished row shows this instead.
     *
     * @var array<string, array{int, int}>
     */
    private array $readCounts = [];

    /**
     * What each phase of a recheck corrected, by phase value, which its finished row says. A phase
     * that is not rechecked has none, and its row says nothing of corrections.
     *
     * @var array<string, int>
     */
    private array $correctedCounts = [];

    /**
     * What each rechecked source could not check, keyed by phase value: the titles it checked, the
     * ones among them that failed, and whether it stopped before it reached every title. A row says
     * it as its closing line does, so "none corrected" never stands beside a source that checked
     * nothing.
     *
     * @var array<string, array{checked: int, failed: int, stopped: bool}>
     */
    private array $uncheckedCounts = [];

    /**
     * Whether every pass of every source has reported what it corrected, which {@see showCorrections()}
     * says. Until then no row says what it corrected, because a later pass adds to a source's count.
     */
    private bool $correctionsShown = false;

    /**
     * Which lane the parent process is working. It is what keeps the
     * {@see WorkProgressListener} contract unchanged inside a group, because `advance()` and
     * `note()` still describe the work this process is doing and route to this lane. A child
     * never calls this object, because it reports over IPC and the coordinator forwards it
     * through {@see advanceLane()}.
     */
    private ?ScanPhase $parentLane = null;

    /**
     * The open wave-2 pass of each lane, keyed by phase value. The scanning process makes a pass
     * over a lane it keeps, and a wave 2 lane tells it through {@see openLanePass()}, so several
     * lanes can each have a pass open at once.
     *
     * A pass counts its own work, never adding to an earlier pass's. It takes a lane over only
     * once it reports work, so one with nothing to do leaves the lane's row as it was.
     *
     * `worked` records that it did, and only then is the time from `startedAt` added to the
     * lane's. A lane's time is its own run, so a pass that did nothing adds nothing.
     *
     * `label` and `share` are what the pass takes over the lane with once it works: its name
     * and the part of the lane's unearned fraction it owns. See {@see setParentLane()}. `kept` is the count the pass took over, which the row shows again
     * when the pass ends without counting anything.
     *
     * @var array<string, array{phase: ScanPhase, startedAt: float, worked: bool, label: string, share: float, kept: array{int, int}|null}>
     */
    private array $lanePasses = [];

    /**
     * How many lanes wave 2 runs at once, which sizes its time as the slowest run of the lanes
     * rather than their sum. See {@see waveTwoRunsAtOnce()}.
     */
    private int $waveTwoAtOnce = 1;

    /**
     * What the group is doing after every lane has closed, or '' when nothing is.
     *
     * A group is not over when its last lane ends, because the final merge still has to
     * run, and on a full scan that is a whole-library `mergeTitles()` measured in hours. There is
     * no lane left to attribute it to, and {@see groupBody()} renders a closed lane as its label
     * followed by "done" and never shows its note, so that work was invisible. The line froze on
     * five of those and stayed there for the entire merge, which was reported from production as
     * a hung scan and was four hours of real work with nothing to say so.
     *
     * It is kept separate from the lanes because it belongs to none of them. Re-opening a
     * finished lane to host it would rewind that lane's count and misname the phase that is
     * running.
     */
    private string $groupTail = '';

    /**
     * Whether the group's tail is the wait for the lanes still working once its own lane ended,
     * which {@see groupTailText()} words from the lanes open at each publish, so it names one
     * fewer as each lane ends.
     */
    private bool $tailWaitsForLanes = false;

    /**
     * Phases that have run to completion, keyed by value.
     *
     * The percent arithmetic does not need this, because it derives that earlier phases are
     * finished from plan order, and a checklist does, because order alone cannot tell a phase
     * that finished from one the run has not reached. Guessing from the current position would
     * check every earlier box the instant a later phase started, including on a scan that ended
     * early.
     *
     * @var array<string, true>
     */
    private array $finishedPhases = [];

    /** @var array<string, array{done: ?int, total: ?int, note: string, figure: string}> */
    private array $finishedCounts = [];

    /**
     * Of those, the ones that had nothing to do. See {@see endPhase()}.
     *
     * @var array<string, true>
     */
    private array $skippedPhases = [];

    /**
     * Monotonic reading from when each phase (or lane) first became active, keyed by
     * phase value.
     *
     * It is separate from {@see $phaseStartedAt}, which is the liveness suffix's clock and is
     * reset by every `beginPhase()`, so that clock can describe only the current step where a
     * checklist has to say how long a step that ended ten minutes ago took.
     *
     * Writes use `??=` rather than `=`, because wave 2 re-opens a held lane through
     * {@see setParentLane()} and the phase started when it first started, not when the second
     * pass picked it up.
     *
     * @var array<string, float>
     */
    private array $stageStartedAt = [];

    /**
     * Seconds each finished phase took, keyed by phase value. Written at the boundary
     * that closes the phase, so it survives the lane state being discarded.
     *
     * @var array<string, float>
     */
    private array $stageElapsed = [];

    /** The key and the label of the row a full scan shows while it walks the folders that changed during it. */
    public const string CHANGED_FOLDERS_KEY = 'changed_folders';

    private const string CHANGED_FOLDERS_LABEL = 'Changed Folders';

    /** What media info and the lanes waiting for it say while the walk of the changed folders runs. */
    private const string CHANGED_FOLDERS_WAIT = 'waiting for the folders that changed during the scan';

    /**
     * The row of the walk of the folders that changed during the scan, or null on a scan that has
     * not walked them. See {@see beginChangedFolders()}.
     *
     * The walk runs inside media info's step, at its end, so it is no phase of the plan and owns
     * no part of the bar. The plan is known before the scan starts, and whether any folder changed
     * is known only when media info ends, so the row is shown only once the walk begins.
     *
     * @var array{done: int, total: int, unit: string, note: string, figure: string, startedAt: float, changedAt: float, elapsed: float|null}|null
     */
    private ?array $changedFolders = null;

    /**
     * Run after every line this reporter publishes, or null when nobody is listening.
     *
     * It is the hook that makes the parent saying something and the children getting a chance
     * to speak one event. A lane drain hung off individual callers covers only the phases
     * someone remembered to wire, and the stretches where the parent is busiest with its own
     * uncounted work, the final merge and wave 2's satellite walks, are the ones where it
     * wired nothing and three live children went unread for minutes.
     *
     * Attaching it here makes every note, every advance and every lane event a heartbeat, from
     * any call site including ones not written yet. See
     * {@see \App\Library\Scanner\ScanEnrichmentRunner::drainLaneEventsIfDue()}, which owns
     * the pacing. This hook has no pacing of its own, because two throttles on one signal make
     * the effective cadence something nobody chose.
     *
     * It is re-entrant, and safe because of the drain's ordering. The drain stamps its clock
     * before it runs, so a drain that publishes a lane event, which lands back here, hits its own
     * interval guard and returns. Recursion is bounded at one level.
     */
    private ?\Closure $publishHeartbeat = null;

    public function __construct(
        private ScanPlan                      $plan,
        private readonly ScanProgressListener $listener,
        private readonly MonotonicClock       $clock,
        private readonly LoggerInterface      $logger,
        private ScanCostModel                 $costs = new ScanCostModel(),
        private readonly ?ScanWorkloadCounter $workloadCounter = null,
        // Whether the scan's media info step reads the files an earlier scan left unread, which
        // a plain scan and Scan & Update do, see {@see expectUnreadMediaInfo()}.
        private readonly bool                 $readsUnreadMediaInfo = false,
    ) {}

    /**
     * One memory reading per phase boundary, logged at info so it is present under the default
     * `minimum_log_level`. It has to be in the log when a scan dies rather than something
     * enabled afterwards against a reproduction.
     *
     * A scan is several phases long inside one worker process, and PHP's fatal names only the
     * allocation that crossed the line. Two separate library-scan OOMs pointed at
     * `HttpClient::curl_exec()` and at `JsonArrayStream`'s `json_decode()`, neither of which
     * owned the heap. Peak is cumulative across the process, so a phase that ends with a peak far
     * above its own start is the phase that grew it. `memory_limit` is logged too, because on
     * this app the ceiling is not the CLI php.ini but the scan task's own `memory_limit_mb`
     * option, applied by {@see \App\Tasks\Execution\WorkerMemoryLimit}.
     */
    private function logMemory(ScanPhase $phase, string $boundary): void
    {
        $this->logger->debug(sprintf(
            'phase=%s %s: arena=%s peak=%s limit=%s',
            $phase->value,
            $boundary,
            $this->megabytes(memory_get_usage()),
            $this->megabytes(memory_get_peak_usage()),
            (string) ini_get('memory_limit'),
        ), LogChannel::SCAN_MEMORY);
    }

    private function megabytes(int $bytes): string
    {
        return sprintf('%.1f MB', $bytes / 1048576);
    }

    public function plan(): ScanPlan
    {
        return $this->plan;
    }

    /**
     * The current phase's count as [done, total], which {@see ChangedFolderProgress} reads off
     * the walk of the changed folders to show it on the scan's own row.
     *
     * @return array{int, int}
     */
    public function currentCounts(): array
    {
        return [$this->done, $this->total];
    }

    /**
     * Drops phases that have not begun from the plan, so the checklist, the bar and the lanes
     * read the plan without them. It applies before the concurrent group opens, and a phase
     * that has begun, or one at or before the furthest begun, stays.
     *
     * @param list<ScanPhase> $phases
     */
    public function leaveOut(array $phases): void
    {
        if ($this->groupPhases !== []) {
            return;
        }
        $leftOut = array_values(array_filter(
            $phases,
            fn(ScanPhase $phase): bool => $this->plan->positionOf($phase) - 1 > $this->reachedIndex
                && !isset($this->stageStartedAt[$phase->value]),
        ));
        if ($leftOut === []) {
            return;
        }
        $this->plan = $this->plan->without($leftOut);
        foreach ($leftOut as $phase) {
            unset($this->estimates[$phase->value], $this->fillSeconds[$phase->value], $this->sizedByCount[$phase->value]);
        }
        $this->publish();
    }

    /**
     * Attaches the after-publish hook, or clears it. See {@see $publishHeartbeat}.
     *
     * It is per-run, and the caller clears it in the same `finally` that tears down whatever it
     * points at, because a hook left behind on a reporter is a closure over child processes that
     * no longer exist.
     */
    public function setPublishHeartbeat(?\Closure $heartbeat): void
    {
        $this->publishHeartbeat = $heartbeat;
    }

    /**
     * Enters a phase. `$total` may be 0 when the size is not yet known, and the phase then
     * holds at its start boundary until {@see advance()} supplies one.
     */
    public function beginPhase(ScanPhase $phase, int $total = 0, string $detail = ''): void
    {
        $this->phase = $phase;
        $this->done = 0;
        $this->total = max(0, $total);
        $this->detail = $detail;
        $this->walk = null;
        $this->within = 0.0;
        $this->phaseStartedAt = $this->clock->now();
        $this->lastChangeAt = $this->phaseStartedAt;
        $this->stageChangedAt[$phase->value] = $this->phaseStartedAt;
        $this->stageStartedAt[$phase->value] ??= $this->phaseStartedAt;
        $this->reachedIndex = max($this->reachedIndex, $this->plan->positionOf($phase) - 1);
        $this->logMemory($phase, 'begin');
        $this->publish();
    }

    /**
     * Asks the media servers how many files the scope's unscanned folders hold beyond what the
     * database holds, before a sliced walk reaches them, and returns that count. `$directories`
     * is the scope, and [] means every library. See {@see expectWalk()}.
     *
     * @param list<string> $directories
     */
    public function expectWalkIn(array $directories): int
    {
        if ($this->workloadCounter === null) {
            return 0;
        }
        [$files, $audioFiles] = $this->workloadCounter->unscannedFiles($directories);
        $this->expectWalk($files, $audioFiles);

        return $files;
    }

    /**
     * Notes the folders the walk reads, `$directories`, where [] means every library, so the
     * price of the media server reads an earlier scan left leaves out a library whose first scan
     * this walk does not finish. See {@see \App\MediaServer\Sync\MediaServerLibraryFills::open()}.
     * `$givenNoPaths` says the scan was given no paths, which keeps it a scan of every library
     * for the reads the estimate prices, as {@see \App\Library\ValueObjects\ScanScope::$givenNoPaths}
     * says.
     *
     * @param list<string> $directories
     */
    public function walksIn(array $directories, bool $givenNoPaths = false): void
    {
        $this->walkRoots = $directories === [] ? null : $directories;
        $this->givenNoPaths = $givenNoPaths;
    }

    /**
     * Asks the database how many titles of each kind the scope holds, which size a forced pass,
     * as Scan & Update and a deep scan run. `$directories` is the scope, and [] means every
     * library. A scan with no forced pass asks nothing.
     *
     * @param list<string> $directories
     */
    public function countTitlesIn(array $directories): void
    {
        if ($this->workloadCounter === null || !$this->plan->spendsByTime || !$this->plan->forcesAny()) {
            return;
        }
        $this->knownTitles = $this->workloadCounter->titlesInScope($directories);
    }

    /**
     * Sizes a forced pass by the titles of each kind the database holds in the scope, keyed by
     * {@see \App\Config\Model\MediaKind} value. See {@see countTitlesIn()}.
     *
     * @param array<string, int> $titles
     */
    public function expectTitles(array $titles): void
    {
        $this->knownTitles = array_map(static fn(int $count): int => max(0, $count), $titles);
    }

    /**
     * Prices each media manager's new albums at the pace its last pass measured, keyed by phase
     * value, from the next {@see sizeWorkload()} on. See {@see ScanWorkloadCounter::readPaces()}.
     *
     * @param array<string, MediaManagerReadPace> $paces
     */
    public function expectReadPaces(array $paces): void
    {
        $this->readPaces = $paces;
    }

    /**
     * Sizes the slices a sliced walk has yet to reach: `$newFiles` new media files the media
     * servers count in the scope, of which `$newAudioFiles` are music. The slices still to walk
     * hold what the walked ones have not reached of them. See {@see sizeWorkload()}.
     */
    public function expectWalk(int $newFiles, int $newAudioFiles): void
    {
        $this->expectedNewFiles = max(0, $newFiles);
        $this->expectedNewAudioFiles = min($this->expectedNewFiles, max(0, $newAudioFiles));
    }

    /**
     * Sizes a scan that walks by what one slice's walk found: `$files` are the slice's walked files,
     * `$known` the database's files in its scope, `$unwalkedFiles` the planner's count for the
     * slices after it, `$slicesLeft` their number, and `$emptySlicesLeft` those of them the
     * database holds no file in. From the first call the bar is spent by time. Any other scan
     * shape ignores it.
     *
     * @param array<string> $files
     */
    public function sizeWalk(array $files, LiveFileSnapshot $known, int $unwalkedFiles, int $slicesLeft = 0, int $emptySlicesLeft = 0): void
    {
        if ($this->workloadCounter === null || !$this->plan->spendsByTime) {
            return;
        }
        $this->note('counting the new titles');
        if ($this->workload === null) {
            $this->sizeFill($this->workloadCounter->fillSeconds($this->plan, $this->walkRoots, $this->givenNoPaths));
            $this->expectReadPaces($this->workloadCounter->readPaces($this->plan));
            if ($this->readsUnreadMediaInfo && $this->plan->includes(ScanPhase::mediaInfo())) {
                $this->expectUnreadMediaInfo(...$this->workloadCounter->unreadMediaInfoFiles($this->givenNoPaths ? null : $this->walkRoots));
            }
        }
        $this->sizeWorkload($this->workloadCounter->count($files, $known, $unwalkedFiles), $slicesLeft, $emptySlicesLeft);
    }

    /**
     * Adds to each media server's estimate the time its wave-2 pass will spend reading the
     * libraries an earlier scan left unsettled, keyed by phase value. The group holds such a
     * lane's first pass short of its end, so that time is spent in wave 2, where it is read.
     * It is asked once, before the scan's first write. Any other scan shape ignores it.
     *
     * @param array<string, float> $secondsByPhase
     */
    public function sizeFill(array $secondsByPhase): void
    {
        if (!$this->plan->spendsByTime) {
            return;
        }
        foreach ($secondsByPhase as $phase => $seconds) {
            if ($seconds > 0.0) {
                $this->fillSeconds[$phase] = $seconds;
            }
        }
    }

    /**
     * Sizes a scan that walks by one slice's counted workload, with the slices still to walk as
     * {@see sizeWalk()} counts them. Every step is sized for the whole walk, the slices still
     * to walk included, {@see unwalkedNewFiles()}. A phase whose own count has sized it keeps
     * that size.
     */
    public function sizeWorkload(ScanWorkload $slice, int $slicesLeft = 0, int $emptySlicesLeft = 0): void
    {
        if (!$this->plan->spendsByTime) {
            return;
        }
        $this->workload = $this->workload === null ? $slice : $this->workload->plus($slice);
        $this->walkedSlices++;
        [$this->reconcileAudioFileSeconds, $this->reconcileOtherFileSeconds] = $this->costs->reconcileFileSeconds($slice);
        [$audioLeft, $otherLeft] = $this->unwalkedNewFiles($this->workload, $slicesLeft, $emptySlicesLeft);
        $whole = $this->workload->withUnwalkedNewFiles($audioLeft, $otherLeft);
        foreach ($this->costs->estimates($this->plan, $whole, $this->knownTitles, $this->readPaces) as $phase => $seconds) {
            if (!isset($this->sizedByCount[$phase])) {
                $unread = $phase === ScanPhase::mediaInfo()->value ? $this->unreadMediaInfoSeconds : 0.0;
                $this->estimates[$phase] = $seconds + ($this->fillSeconds[$phase] ?? 0.0) + $unread;
            }
        }
        $this->laneFirstPassSeconds = $this->costs->forcedFirstPassSeconds($this->plan, $whole, $this->knownTitles);
        if ($this->providerChanges !== [] || $this->changedTitles !== null) {
            $this->sizeMerge();
        }
    }

    /** The seconds the slowest forced lane is expected to take over its first pass, or 0. */
    private function forcedWaveOneSeconds(): float
    {
        return $this->laneFirstPassSeconds === [] ? 0.0 : max($this->laneFirstPassSeconds);
    }

    /**
     * The new media files the slices still to walk are expected to hold, as [audio, other].
     *
     * Two figures size them, and the larger stands. One is what the media servers counted in the
     * scope, {@see expectWalk()}, less what the walk has found. The other is the walk's own rate,
     * the new media files of an average walked slice times the slices left that the database
     * holds nothing in. With no slice left the walk is whole and expects nothing.
     *
     * @return array{int, int}
     */
    private function unwalkedNewFiles(ScanWorkload $walked, int $slicesLeft, int $emptySlicesLeft): array
    {
        if ($slicesLeft <= 0) {
            return [0, 0];
        }
        $walkedMedia = $walked->newAudioFiles + $walked->newVideoFiles;
        $counted = max(0, $this->expectedNewFiles - $walkedMedia);
        $countedAudio = min($counted, max(0, $this->expectedNewAudioFiles - $walked->newAudioFiles));
        $rate = (int) round($walkedMedia / max(1, $this->walkedSlices) * min($slicesLeft, max(0, $emptySlicesLeft)));
        if ($rate <= $counted) {
            return [$countedAudio, $counted - $countedAudio];
        }
        $rateAudio = $walkedMedia > 0 ? (int) round($rate * $walked->newAudioFiles / $walkedMedia) : 0;

        return [$rateAudio, $rate - $rateAudio];
    }

    /**
     * Sizes media info by the files it is about to read, which a later call adds to. Wave 1 of
     * a parallel scan lasts as long as this.
     *
     * `$inDetail` says the step reads its files in detail, as a scan that finds up to 100 new
     * files does while Detailed MediaInfo is Automatic, whose costs otherwise read at the fast
     * level, so the files are priced at the detailed cost from here on.
     */
    public function sizeMediaInfo(int $audioFiles, int $otherFiles, bool $inDetail = false): void
    {
        $this->costs = $this->costs->readingInDetail($inDetail);
        $key = ScanPhase::mediaInfo()->value;
        $seconds = max(0, $audioFiles) * $this->costs->mediaInfoFileSeconds(true)
            + max(0, $otherFiles) * $this->costs->mediaInfoFileSeconds(false);
        $this->estimates[$key] = isset($this->sizedByCount[$key]) ? ($this->estimates[$key] ?? 0.0) + $seconds : $seconds;
        $this->sizedByCount[$key] = true;
    }

    /**
     * Sizes the files in the scan's scope that an earlier scan indexed and left without media
     * info, which the media info step reads beside the walk's new files. The walk counts only
     * what it finds new, so without this a scan that reads 20,000 such files spends its bar on
     * the walk and shows 97% while its media info step reads them. It is asked before the walk's
     * first slice is sized, and {@see sizeMediaInfo()} replaces the estimate with the files the
     * step is about to read.
     */
    public function expectUnreadMediaInfo(int $audioFiles, int $otherFiles): void
    {
        $this->unreadMediaInfoSeconds = max(0, $audioFiles) * $this->costs->mediaInfoFileSeconds(true)
            + max(0, $otherFiles) * $this->costs->mediaInfoFileSeconds(false);
    }

    /**
     * Prices media info's files left with the number of reads at once in use, which Automatic
     * settles on during the step and which is often fewer than the most it may use. The time
     * the step has earned stays as it is, and the part of its estimate still to come is scaled
     * by the change, so the bar slows rather than running ahead of a step that reads with 2
     * where it reckoned with 8.
     */
    public function useMediaInfoReads(int $reads): void
    {
        $reads = max(1, $reads);
        if ($reads === $this->costs->mediaInfoWorkers()) {
            return;
        }
        $key = ScanPhase::mediaInfo()->value;
        $scale = $this->costs->mediaInfoWorkers() / $reads;
        if (isset($this->estimates[$key])) {
            $done = min($this->mediaInfoSecondsDone, $this->estimates[$key]);
            $this->estimates[$key] = $done + ($this->estimates[$key] - $done) * $scale;
            $this->mediaInfoSecondsDone = $done;
        }
        $this->laneWaveOneSeconds *= $scale;
        $this->costs = $this->costs->withMediaInfoWorkers($reads);
    }

    /**
     * Prices media info's files by the walk's pace when the walk runs slower than its estimate.
     * Media info's costs were measured on a fast disk, and its reads come from the same share the
     * walk lists, so a walk 4 times slower than its estimate says the reads will be slower too.
     * Without it a lab guest's slow share showed 88% when its walk ended at 21% of the scan's
     * time, because media info shows its own pace only once it has read a tenth of its files
     * for 10 s, and the bar never moves back.
     *
     * The walk's pace is its time over the cost of the files it has compared, taken once it has
     * run {@see SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS} and compared {@see PACE_AFTER_SHARE}
     * of its estimate, which is {@see runningSeconds()}'s rule. It is taken again at each update
     * until the walk ends, so the walk's whole time sets the last one, and it stops at
     * {@see SettingsRegistry::SCAN_SLOW_WALK_MEDIA_INFO_SLOWDOWN_CAP}. A walk less than
     * {@see SettingsRegistry::SCAN_SLOW_WALK_FACTOR} times slower than its estimate leaves media
     * info at its cost, because production's own walks vary that much. A slower one prices the
     * reads from their Standard cost even at Fast, see {@see ScanCostModel::withMediaInfoSlowdown()}.
     * The time media info has earned stays as it is, and the part of its estimate still to come is
     * scaled, as {@see useMediaInfoReads()} scales it.
     */
    private function followTheWalkPace(): void
    {
        $estimate = $this->estimates[ScanPhase::reconcile()->value] ?? 0.0;
        $ran = max(0.0, $this->clock->now() - ($this->stageStartedAt[ScanPhase::reconcile()->value] ?? $this->phaseStartedAt));
        $compared = min($this->reconcileSecondsDone, $estimate);
        if ($estimate <= 0.0 || $compared < self::PACE_AFTER_SHARE * $estimate || $ran < SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS) {
            return;
        }
        $pace = $ran / $compared;
        $slowdown = $pace < SettingsRegistry::SCAN_SLOW_WALK_FACTOR ? 1.0 : min(SettingsRegistry::SCAN_SLOW_WALK_MEDIA_INFO_SLOWDOWN_CAP, $pace);
        if ($slowdown === $this->costs->mediaInfoSlowdown()) {
            return;
        }
        $newFiles = $this->workload === null ? 0 : $this->workload->newAudioFiles + $this->workload->newVideoFiles;
        $scale = $this->costs->mediaInfoSlowdownScale($slowdown, $newFiles);
        $key = ScanPhase::mediaInfo()->value;
        if (isset($this->estimates[$key])) {
            $done = min($this->mediaInfoSecondsDone, $this->estimates[$key]);
            $this->estimates[$key] = $done + ($this->estimates[$key] - $done) * $scale;
            $this->mediaInfoSecondsDone = $done;
        }
        $this->laneWaveOneSeconds *= $scale;
        $this->unreadMediaInfoSeconds *= $scale;
        $this->costs = $this->costs->withMediaInfoSlowdown($slowdown);
    }

    /**
     * Counts one file the walk's comparison or media info has finished, at its class's cost. It
     * publishes nothing, because it runs once per file and the caller's own advance publishes.
     */
    public function countFile(bool $audio): void
    {
        if ($this->phase === ScanPhase::reconcile()) {
            $this->reconcileSecondsDone += $audio ? $this->reconcileAudioFileSeconds : $this->reconcileOtherFileSeconds;

            return;
        }
        $inWaveOne = $this->groupPhases !== [] && $this->lanePasses === [] && $this->parentLane === ScanPhase::mediaInfo();
        if ($this->phase === ScanPhase::mediaInfo() || $inWaveOne) {
            $this->mediaInfoSecondsDone += $this->costs->mediaInfoFileSeconds($audio);
        }
    }

    /**
     * Sizes how long the media servers' lanes run their first pass beside media info, from the
     * title paths in their scope. Media info reads slower while they run, so the part of wave 1
     * left inside that time takes longer. A group whose lanes hold no media server is not asked.
     */
    public function sizeServerLanes(int $titles): void
    {
        $this->serverLaneSeconds = max(
            $this->costs->serverLaneFirstPassSeconds($titles),
            ScanCostModel::serverWindow($this->laneFirstPassSeconds),
        );
    }

    /** Whether a media server's lane is still in its first pass beside media info. */
    private function serverLanesRunBeside(): bool
    {
        if ($this->serverLaneSeconds <= 0.0) {
            return false;
        }
        foreach ($this->lanes as $key => $lane) {
            if (!$lane['firstDone'] && ScanPhase::tryFrom($key)?->mediaServerType() !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Wave 1's work in seconds: what media info has done at its files' costs, and what is left.
     * The part of what is left that the media servers' lanes are expected to run beside takes
     * {@see ScanCostModel::mediaInfoBesideServerLanes()} times as long. A file read beside them
     * earns only its cost, because production's first scan read its music there at about twice
     * its cost, not four times, and earning four put the bar 4 points ahead.
     *
     * @return array{float, float} [done, left]
     */
    private function waveOneWork(float $pass, float $seconds, float $elapsed): array
    {
        $done = $pass * $seconds;
        $left = (1.0 - $pass) * $seconds;
        if (!$this->serverLanesRunBeside()) {
            return [$done, $left];
        }

        return [$done, $this->costs->besideServerLanes($left, max(0.0, $this->serverLaneSeconds - $elapsed))];
    }

    /**
     * Sizes a metadata provider's pass by the titles it covers and the fetches counted before it,
     * `$dueSeries` of them series, in place of the walk's new titles. Scan & Update counts every
     * title in scope and fetches the due ones, which can be every one of them after an update
     * that makes rows due. See docs/LIBRARY_SCAN_CONTRACT.md "The progress bar spends time".
     */
    public function expectProviderFetches(ScanPhase $phase, int $titles, int $due, int $dueSeries): void
    {
        if ($phase->metadataProviderType() === null || !$this->plan->includes($phase)) {
            return;
        }
        $this->providerDue[$phase->value] = ['titles' => max(0, $titles), 'due' => max(0, $due), 'dueSeries' => max(0, min($due, $dueSeries))];
        if (!isset($this->finishedPhases[$phase->value]) && $this->phase !== $phase) {
            $this->estimates[$phase->value] = $this->providerSecondsFor($phase, max(0, $titles));
        }
    }

    /**
     * Names the metadata providers that run as lanes beside the concurrent group, so each one's
     * stage still to come counts only what its lane will have left once the group and the stages
     * before it end. A scan expects its providers as lanes from its start when it runs its
     * enrichment in lanes, and the scan says which ran as lanes when it decides. See
     * docs/LIBRARY_SCAN_CONTRACT.md "A provider's lane".
     *
     * @param list<ScanPhase> $phases
     */
    public function laneProviders(array $phases): void
    {
        $shares = [];
        foreach ($phases as $phase) {
            if ($phase->metadataProviderType() !== null) {
                $shares[$phase->value] = $this->providerLaneShares[$phase->value] ?? 0.0;
            }
        }
        $this->providerLaneShares = $shares;
    }

    /** Notes how far a metadata provider's lane has got through its pass, which never goes back. */
    public function advanceProviderLane(ScanPhase $phase, int $done, int $total): void
    {
        if ($total > 0 && isset($this->providerLaneShares[$phase->value])) {
            $this->providerLaneShares[$phase->value] = max($this->providerLaneShares[$phase->value], min(1.0, $done / $total));
            $this->providerLaneCounts[$phase->value] = [max($this->providerLaneCounts[$phase->value][0] ?? 0, min($done, $total)), $total];
            // A lane that counts works again.
            unset($this->providerLaneEnded[$phase->value]);
        }
    }

    /**
     * Notes how many of the titles a metadata provider's pass checked so far it found changed, and
     * prices the merge by the share. A changed title costs the merge its files too, so a deep scan
     * whose providers change every title merges for minutes where one that changes none merges in
     * seconds, and the bar holds no step at its end for that time.
     */
    public function countProviderChanges(ScanPhase $phase, int $changed, int $checked): void
    {
        if ($phase->metadataProviderType() === null) {
            return;
        }
        $this->providerChanges[$phase->value] = [max(0, $changed), max(0, $checked)];
        $this->sizeMerge();
    }

    /** The in-process provider pass's count of what it changed, see {@see countProviderChanges()}. */
    #[Override]
    public function countChanged(int $changed, int $checked): void
    {
        if ($this->phase !== null) {
            $this->countProviderChanges($this->phase, $changed, $checked);
        }
    }

    /**
     * Prices the merge about to start by the titles the sources changed this run, `$changedTitles`,
     * which the scan counts from what each source reported it changed.
     */
    public function expectMerge(int $changedTitles): void
    {
        $this->changedTitles = max(0, $changedTitles);
        $this->sizeMerge();
    }

    /**
     * Prices the repayment of the `$titles` titles owed a merge, which the merge step makes after
     * its own titles, see {@see \App\Library\Merge\MediaTitleOwedMerges::repay()}. A connection
     * turned on or off owes a merge of every title it touches, and on a lab guest's Deep Scan &
     * Update over 938 series the repayment of about 69,000 such titles held the bar at 99% for 92 s.
     */
    public function expectOwedMerges(int $titles): void
    {
        $this->owedMergeTitles = max(0, $titles);
        $this->sizeMerge();
    }

    /**
     * Counts the owed titles the merge step has repaid so far after its own, so the step's count
     * runs on through the repayment, see {@see expectOwedMerges()}.
     */
    public function advanceOwedMerges(int $repaid): void
    {
        if ($this->phase !== ScanPhase::merge() || $this->owedMergeTitles <= 0) {
            return;
        }
        $this->advance($this->mergeOwnTotal + min(max(0, $repaid), $this->owedMergeTitles), $this->mergeOwnTotal);
    }

    /** Sizes the merge again from what the sources changed, before the merge counts its titles. */
    private function sizeMerge(): void
    {
        $merge = ScanPhase::merge();
        if (!$this->plan->includes($merge) || isset($this->sizedByCount[$merge->value]) || isset($this->finishedPhases[$merge->value]) || $this->phase === $merge) {
            return;
        }
        $this->estimates[$merge->value] = $this->mergeSecondsOver($this->mergeTitles());
    }

    /**
     * The titles the merge will take: every title in scope after a forced pass, the walk's new
     * titles otherwise.
     */
    private function mergeTitles(): int
    {
        $new = $this->workload?->newTitles() ?? 0;

        return $new + ($this->plan->forcesAny() ? array_sum($this->knownTitles) : 0);
    }

    /**
     * Seconds the merge takes over `$titles` titles, of which the scan's count before the merge,
     * or else the largest share a provider has found changed so far, are changed titles, each
     * with the scope's average files.
     */
    private function mergeSecondsOver(int $titles): float
    {
        $changed = $this->changedTitles;
        if ($changed === null) {
            $share = 0.0;
            foreach ($this->providerChanges as [$found, $checked]) {
                $share = max($share, $checked > 0 ? $found / $checked : 0.0);
            }
            $changed = $share * $titles;
        }

        return $this->costs->mergeSeconds($titles, (float) $changed, $this->filesPerTitle())
            + $this->costs->mergeSeconds($this->owedMergeTitles, 0.0, 1.0);
    }

    /** The files of a title in the scan's scope on average, or 1 before the walk has counted any. */
    private function filesPerTitle(): float
    {
        $workload = $this->workload;
        $titles = ($workload?->newTitles() ?? 0) + array_sum($this->knownTitles);
        if ($workload === null || $titles <= 0) {
            return 1.0;
        }
        $files = $workload->knownAudioFiles + $workload->knownOtherFiles + $workload->unwalkedFiles + $workload->newFiles();

        return max(1.0, $files / $titles);
    }

    /**
     * Notes that a metadata provider's lane ended its process to wait for the media managers and
     * media servers, so its row keeps its count and says that it waits, until the lane counts again.
     */
    public function endProviderLane(ScanPhase $phase): void
    {
        if (isset($this->providerLaneShares[$phase->value])) {
            $this->providerLaneEnded[$phase->value] = true;
        }
    }

    /**
     * Sizes a phase that counts its own work by that count, when each unit has a cost: a
     * provider's titles, the merge's titles, the companion check's titles or the unlisted
     * check's files. A provider counts every title it holds and fetches only those it owes,
     * the walk's new titles that are not music.
     */
    private function sizeByCount(ScanPhase $phase, int $total): void
    {
        if ($phase->metadataProviderType() !== null) {
            $this->estimates[$phase->value] = $this->providerSecondsFor($phase, $total);
            $this->sizedByCount[$phase->value] = true;

            return;
        }
        if ($phase === ScanPhase::merge()) {
            $this->estimates[$phase->value] = $this->mergeSecondsOver(max(0, $total - $this->owedMergeTitles));
            $this->sizedByCount[$phase->value] = true;

            return;
        }
        $unit = $this->costs->unitSeconds($phase);
        if ($unit === null) {
            return;
        }
        $this->estimates[$phase->value] = $total * $unit + ($total > 0 ? $this->costs->fixedSeconds($phase, $this->plan) : 0.0);
        $this->sizedByCount[$phase->value] = true;
    }

    /**
     * Seconds a metadata provider's pass takes over the `$total` titles it counted, of which it
     * owes the walk's new titles that are not music, each series at a series' cost. Scan &
     * Update's pass counts every title in scope and fetches only those due, which no count
     * gives before the pass, so a running pass is sized by its own pace, {@see runningSeconds()}.
     */
    private function providerSecondsFor(ScanPhase $phase, int $total): float
    {
        $everyTitle = $this->plan->forces($phase);
        $counted = $this->providerDue[$phase->value] ?? null;
        if ($counted !== null) {
            return $this->costs->providerSeconds($phase, max($total, $counted['due']), $counted['due'], $counted['due'] > 0 ? $counted['dueSeries'] / $counted['due'] : 0.0, $everyTitle);
        }
        $newSeries = $this->workload->newSeriesTitles ?? 0;
        $newOther = $this->workload->newOtherTitles ?? 0;
        if ($everyTitle) {
            // A pass that asks about every title fetches each one it counts, the database's too.
            $series = ($this->knownTitles[MediaKind::Series->value] ?? 0) + $newSeries;
            $titles = $series + ($this->knownTitles[MediaKind::Movie->value] ?? 0) + $newOther - $newSeries;

            return $this->costs->providerSeconds($phase, $total, $total, $titles > 0 ? $series / $titles : 0.0, true);
        }

        return $this->costs->providerSeconds($phase, $total, $this->workload->newOtherTitles ?? $total, $newOther > 0 ? $newSeries / $newOther : 0.0);
    }

    /**
     * Progress within the current phase. It is called from inside the services' hot loops, and
     * the downstream {@see \App\Tasks\Execution\Support\TaskProgressReporter} owns write
     * coalescing, so this stays a cheap format and forward.
     */
    #[Override]
    public function advance(int $done, int $total, string $detail = ''): void
    {
        if ($this->groupPhases !== []) {
            if ($this->parentLane !== null && isset($this->lanePasses[$this->parentLane->value])) {
                $this->advanceLanePass($this->parentLane, $done, $total, $detail);
            } elseif ($this->parentLane !== null) {
                $this->advanceLane($this->parentLane, $done, $total, $detail);
            }
            return;
        }

        $phase = $this->phase;
        if ($phase === null) {
            return;
        }

        [$detail, $this->walk] = self::walkOfAdvance($phase, $done, $total, $detail, $this->walk);

        // Compare against what will be applied. An empty `$detail` leaves the existing one in
        // place, so it is not a change and must not reset the liveness clock. Otherwise a
        // service that keeps calling advance() with the same numbers would suppress the still
        // working suffix permanently, which is the case the suffix exists for.
        $newDetail = $detail !== '' ? $detail : $this->detail;
        $changed = $done !== $this->done || $newDetail !== $this->detail;

        if ($done !== $this->done) {
            // A new unit started, so whatever fraction described the old one is spent.
            $this->within = 0.0;
        }
        // The merge step counts the owed titles it repays after its own, see expectOwedMerges().
        if ($phase === ScanPhase::merge() && $this->owedMergeTitles > 0 && ($total > 0 || $done > 0)) {
            $this->mergeOwnTotal = $total;
            $total += $this->owedMergeTitles;
        }
        $this->done = max(0, $done);
        if ($total > 0) {
            $this->total = $total;
            $this->sizeByCount($phase, $total);
        }
        $this->detail = $newDetail;
        if ($changed) {
            $this->lastChangeAt = $this->clock->now();
            $this->stageChangedAt[$phase->value] = $this->lastChangeAt;
        }
        $this->publish();
    }

    /**
     * Replaces the current step's description without touching the unit counts, for the
     * uncountable stretches inside a phase such as building the file list or reconciling music
     * tags. The liveness clock restarts, because this is observable movement.
     */
    #[Override]
    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        if ($this->groupPhases !== []) {
            // A note belongs to the parent's lane only while that lane is open. Once it has
            // closed the caller is doing the group's tail work, the final merge, and
            // routing there would write a note onto a lane that renders as done and shows no
            // note, which is how a four-hour merge displayed as five finished lanes and nothing
            // else. See {@see $groupTail}.
            if ($this->parentLane !== null && !$this->lanes[$this->parentLane->value]['closed']) {
                $this->noteLane($this->parentLane, $detail, $unitFraction, $count);
                return;
            }
            $this->groupTail = $detail;
            $this->tailWaitsForLanes = false;
            $this->lastChangeAt = $this->clock->now();
            $this->publishGroup();
            return;
        }

        if ($this->phase === null) {
            return;
        }
        $this->detail = $detail;
        $this->walk = $count;
        $this->within = max($this->within, min(1.0, max(0.0, $unitFraction)));
        $this->lastChangeAt = $this->clock->now();
        $this->stageChangedAt[$this->phase->value] = $this->lastChangeAt;
        $this->publish();
    }

    /**
     * The detail an advance leaves and the walk count it gives. A media server phase counts
     * libraries, so an advance whose detail is the noun of what it counts, as the read of titles
     * by ID names its units `titles`, is a walk count, and the count cell shows it while the
     * message keeps what it said. Any other advance with a detail starts the next library, which
     * ends the walk count of the one before.
     *
     * @return array{string, ProgressCount|null}
     */
    private static function walkOfAdvance(ScanPhase $phase, int $done, int $total, string $detail, ?ProgressCount $walk): array
    {
        if ($phase->showsUnitCount() || $detail === '') {
            return [$detail, $walk];
        }
        if (MediaServerWalkProgress::isUnit($detail)) {
            $walk = new ProgressCount('', $done, $total, $detail);

            return [$walk->figure(), $walk];
        }

        return [$detail, null];
    }

    /**
     * Marks the current phase complete, moving the bar to that phase's boundary so a skipped or
     * instant follow-up phase never appears to go backwards.
     *
     * `$skipped` records that the phase was reached and had nothing to do, such as a provider
     * whose scope was empty or a media server unchanged since its watermark. It changes no
     * arithmetic, because a phase with no work is still credited in full or the bar would strand
     * short of 100. It exists so the stage checklist can say the phase was skipped rather than
     * check a box for work that never happened, and it is passed in rather than inferred because
     * the only honest source for there being nothing here is the code that looked.
     *
     * The phase stops being current before the line goes out rather than after, and that
     * ordering is why the last row of a finished scan used to spin forever. The listener's write
     * stores the checklist, asking this object for a {@see snapshot()} on its way past in
     * {@see \App\Tasks\Execution\Support\TaskProgressReporter::emit()}, and {@see stateOf()}
     * answers with the current phase ahead of every other rule. Publishing first stored a
     * checklist reading active underneath a message reading done. Every phase but the last was
     * corrected by whatever emitted next, and the last one has no next, so its row was left
     * spinning on a completed job.
     */
    public function endPhase(bool $skipped = false): void
    {
        if ($this->phase === null) {
            return;
        }
        $phase = $this->phase;
        if ($skipped) {
            $this->skippedPhases[$phase->value] = true;
        } else {
            unset($this->skippedPhases[$phase->value]);
        }
        $this->finishedPhases[$phase->value] = true;
        $this->finishedCounts[$phase->value] = $this->finishedCountsOf($phase, $this->done, $this->total, $this->detail);
        $this->recordStageElapsed($phase);
        $percent = $this->spendsByTime()
            ? $this->timePercent($this->isLastPhase($phase))
            : $this->plan->endPercentOf($phase);
        // Composed while the phase's counts are still current, because the sentence reports
        // what the phase did and its file count, so it is built before the state that describes
        // a running phase is torn down below.
        $message = $this->completionMessage($phase);
        $checked = $this->checkedCount($phase);

        $this->phase = null;
        $this->detail = '';

        $this->listener->onScanProgress($phase, $percent, $message, $checked);
        $this->logMemory($phase, 'end');
    }

    /**
     * The run's whole checklist as it stands.
     *
     * It is built from {@see ScanPlan}'s predicted phase list, so every step a scan is going to
     * take is on screen from the first emit, including the ones still pending. That is the
     * property the per-file monitor cannot have, and the reason a scan gets its own monitor body
     * rather than a disabled version of the file one.
     *
     * It is cheap by construction, a handful of array reads over at most six phases, and it is
     * still called only on a real flush. See
     * {@see \App\Tasks\Execution\Support\TaskProgressReporter::emit()}. The scan must not pay
     * to describe itself on ticks nobody will see.
     */
    public function snapshot(): StageSnapshot
    {
        $stages = [];
        // The walk of the changed folders goes over files again, so its row follows NFO files,
        // the last of the phases that go over files.
        $changedFolders = $this->changedFoldersStage();
        foreach ($this->plan->phases as $phase) {
            if ($changedFolders !== null && !in_array($phase, [ScanPhase::reconcile(), ScanPhase::companions(), ScanPhase::nfo()], true)) {
                $stages[] = $changedFolders;
                $changedFolders = null;
            }
            $state = $this->stateOf($phase);
            [$done, $total, $note, $figure] = $this->countsFor($phase);
            // A waiting step's time runs on, so it is read before the row is drawn as waiting.
            $elapsedMs = $this->elapsedMsFor($phase, $state);
            if ($state === StageState::Done) {
                [$done, $note] = $this->withCorrected($phase, $done, $note);
            }
            $waitsFor = $state === StageState::Active ? $this->waitSentence($phase) : '';
            if ($waitsFor !== '') {
                // A step that waits is not the row doing work, so it is drawn as waiting, and
                // its note says what for.
                $state = StageState::Pending;
                $note = $waitsFor;
            } elseif ($state === StageState::Active) {
                $note = $this->withStageLiveness($phase, $note);
            }
            $stages[] = self::stageFor($phase, $state, $done, $total, $note, $figure)
                ->withElapsedMs($elapsedMs);
        }
        if ($changedFolders !== null) {
            $stages[] = $changedFolders;
        }

        return new StageSnapshot($stages, $this->groupTailText());
    }

    /**
     * A finished row's count and note with what a recheck checked and corrected, which a lane's
     * outcome may bring after its row closed. The count becomes the titles the source checked,
     * the ones it could not check left out, so a source that checked none reads `0 / 938` rather
     * than every title in scope. The note says in sentences what it corrected, how many titles
     * it could not check, and whether it stopped before it checked the rest, as in `TheTVDB
     * checked no title. It could not check 50 titles, and it stopped answering before it checked
     * the rest.` A phase that was not rechecked keeps its count and note.
     *
     * @return array{0: ?int, 1: string} [done, note]
     */
    private function withCorrected(ScanPhase $phase, ?int $done, string $note): array
    {
        $corrected = $this->correctedCounts[$phase->value] ?? null;
        if ($corrected === null || !$this->correctionsShown) {
            return [$done, $note];
        }
        $unchecked = $this->uncheckedCounts[$phase->value] ?? ['checked' => 0, 'failed' => 0, 'stopped' => false];
        $checked = max(0, $unchecked['checked'] - $unchecked['failed']);
        $label = $phase->laneLabel();
        $said = match (true) {
            $checked === 0 => $label . ' checked no title.',
            $corrected > 0 => sprintf('%s checked %s and corrected %s.', $label, CountFormatter::withNoun($checked, 'title', 'titles'), CountFormatter::format($corrected)),
            default => sprintf('%s checked %s and corrected none.', $label, CountFormatter::withNoun($checked, 'title', 'titles')),
        };
        $failed = $unchecked['failed'] > 0 ? 'could not check ' . CountFormatter::withNoun($unchecked['failed'], 'title', 'titles') : '';
        $stopped = $unchecked['stopped'] ? 'stopped answering before it checked the rest' : '';
        $more = match (true) {
            $failed !== '' && $stopped !== '' => ' It ' . $failed . ', and it ' . $stopped . '.',
            $failed !== '' => ' It ' . $failed . '.',
            $stopped !== '' => ' It ' . $stopped . '.',
            default => '',
        };

        return [$done !== null ? min($done, $checked) : null, $note === '' ? $said . $more : $note . ' ' . $said . $more];
    }

    /**
     * What an active step waits for, as a sentence its row shows in place of its note, or ''
     * for a step that is working. A metadata provider's lane that has ended its process waits
     * for the media managers and the media servers still reading, a lane whose first pass is
     * over waits for MediaInfo or for its turn, and MediaInfo waits for the walk of the folders
     * that changed during the scan.
     */
    private function waitSentence(ScanPhase $phase): string
    {
        $label = $phase->laneLabel();
        if ($phase === ScanPhase::mediaInfo() && $this->walksChangedFolders()) {
            return $label . ' waits for Tabularr to look through the folders that changed during the scan.';
        }
        if (isset($this->providerLaneEnded[$phase->value]) && $this->phase !== $phase) {
            $sources = [];
            foreach ($this->plan->phases as $source) {
                if (($source->mediaManagerType() !== null || $source->mediaServerType() !== null) && !in_array($this->stateOf($source), [StageState::Done, StageState::Skipped], true)) {
                    $sources[] = $source->laneLabel();
                }
            }

            return $sources === []
                ? $label . ' waits for the steps before it to finish.'
                : $label . ' waits for ' . ListWords::joined($sources) . ' to answer first.';
        }
        if (isset($this->waitingLanes[$phase->value])) {
            if ($this->walksChangedFolders()) {
                return $label . ' reads the rest of its titles once Tabularr has looked through the folders that changed during the scan.';
            }
            $own = $this->groupOwnLane;

            return $own !== null && isset($this->lanes[$own->value]) && !$this->lanes[$own->value]['closed']
                ? $label . ' reads the rest of its titles once ' . $own->laneLabel() . ' has read the new files.'
                : $label . ' reads the rest of its titles when the steps ahead of it are done.';
        }

        return '';
    }

    /**
     * An active row's note with how long the stage has gone without a change, once that passes
     * {@see LIVENESS_AFTER_SECONDS}, as the line carries it. A row whose count sits still for an
     * hour then says it is still working and since when, rather than looking stopped.
     */
    private function withStageLiveness(ScanPhase $phase, string $note): string
    {
        $changedAt = $this->stageChangedAt[$phase->value] ?? null;
        if ($changedAt === null) {
            return $note;
        }
        $quietFor = $this->clock->now() - $changedAt;
        if ($quietFor < self::LIVENESS_AFTER_SECONDS) {
            return $note;
        }
        $clause = self::stillWorking($this->elapsed($quietFor));

        return $note === '' ? $clause : self::ended(self::capitalized($note)) . ' ' . $clause;
    }

    /** The sentence a row whose count has sat still for `$elapsed` adds to its note. */
    private static function stillWorking(string $elapsed): string
    {
        return 'It is still working, and its count last changed ' . $elapsed . ' ago.';
    }

    /**
     * A row's note starting with a capital. The media server and media manager reads write their
     * notes as phrases in lower case, such as "reading full metadata for matched titles", because
     * the live line joins them to other text, and the row shows each one on a line of its own
     * under the step's name.
     */
    private static function capitalized(string $note): string
    {
        $note = trim($note);

        return $note === '' ? '' : mb_strtoupper(mb_substr($note, 0, 1)) . mb_substr($note, 1);
    }

    /** The note with a period at its end, so a sentence can follow it. */
    private static function ended(string $note): string
    {
        return $note === '' || in_array(substr($note, -1), ['.', '!', '?'], true) ? $note : $note . '.';
    }

    /**
     * What a finished stage keeps: its counts, what a media server read as its figure, or the
     * last note when it had neither and the note carries a number.
     *
     * @return array{done: ?int, total: ?int, note: string, figure: string}
     */
    private function finishedCountsOf(ScanPhase $phase, int $done, int $total, string $note): array
    {
        $counted = $total > 0 && $phase->showsUnitCount();
        $read = $this->readNote($phase);

        return [
            'done' => $counted ? $done : null,
            'total' => $counted ? $total : null,
            'note' => $counted || $read !== '' || preg_match('/\d/', $note) !== 1 ? '' : $note,
            'figure' => $counted ? '' : $read,
        ];
    }

    /**
     * Adds what one pass of a media server read, the titles and files it matched, to the
     * phase's total. A server row counts no units, so its finished row shows this total in
     * the counter cell.
     */
    public function recordRead(ScanPhase $phase, int $titles, int $files): void
    {
        [$readTitles, $readFiles] = $this->readCounts[$phase->value] ?? [0, 0];
        $this->readCounts[$phase->value] = [$readTitles + max(0, $titles), $readFiles + max(0, $files)];
    }

    /**
     * Lets every finished row of a recheck say what its source corrected, once every pass of
     * every source has reported. The scan calls it before its final merge, when the last lane's
     * outcome is in.
     */
    public function showCorrections(): void
    {
        $this->correctionsShown = true;
    }

    /**
     * Adds what one pass of a recheck corrected to the phase's total, which its finished row then
     * says beside what it read, as in `none corrected` or `3 corrected`. Deep Scan & Update records
     * it for every source but MediaInfo. A pass that checked nothing and corrected nothing adds
     * nothing, so a source with nothing in the scope keeps its row's own note. A pass that failed
     * some titles, or stopped before it reached every title because the source stopped answering,
     * makes the row say so as the closing line does.
     *
     * @param int $checked the titles or files the pass checked, the failed ones included
     * @param int $failed the titles among `$checked` the pass could not check
     * @param bool $stopped whether the pass ended before it reached every title
     */
    public function recordCorrected(ScanPhase $phase, int $corrected, int $checked, int $failed = 0, bool $stopped = false): void
    {
        if ($checked <= 0 && $corrected <= 0 && !$stopped) {
            return;
        }
        $this->correctedCounts[$phase->value] = ($this->correctedCounts[$phase->value] ?? 0) + max(0, $corrected);
        $unchecked = $this->uncheckedCounts[$phase->value] ?? ['checked' => 0, 'failed' => 0, 'stopped' => false];
        $this->uncheckedCounts[$phase->value] = [
            'checked' => $unchecked['checked'] + max(0, $checked),
            'failed' => $unchecked['failed'] + max(0, $failed),
            'stopped' => $unchecked['stopped'] || $stopped,
        ];
    }

    /** The figure a finished media server row shows, as in `203 titles, 4,946 files`, or ''. */
    private function readNote(ScanPhase $phase): string
    {
        $read = $this->readCounts[$phase->value] ?? null;
        if ($read === null) {
            return '';
        }

        return CountFormatter::withNoun($read[0], 'title', 'titles') . ', ' . CountFormatter::withNoun($read[1], 'file', 'files');
    }

    /**
     * Shows the Changed Folders row, active with `$note`, which says what the walk does in whole
     * words. While the row is active, media info and the lanes waiting for media info say that
     * they wait for the changed folders, because a lane cannot start its next pass and media info
     * cannot read the files the walk queues before the walk ends. See
     * docs/LIBRARY_SCAN_CONTRACT.md "A full scan takes in the folders that changed while it ran".
     */
    public function beginChangedFolders(string $note): void
    {
        $now = $this->clock->now();
        $this->changedFolders = ['done' => 0, 'total' => 0, 'unit' => 'files', 'note' => $note, 'figure' => '', 'startedAt' => $now, 'changedAt' => $now, 'elapsed' => null];
        $this->refreshWaitingNotes();
        $this->lastChangeAt = $now;
        $this->publishAny();
    }

    /**
     * Moves the Changed Folders row's count of `$unit`, and its note when `$note` is not ''. A
     * total of 0 leaves the row without a count, as while the walk lists its folders.
     */
    public function advanceChangedFolders(int $done, int $total, string $note = '', string $unit = 'files'): void
    {
        $row = $this->changedFolders;
        if ($row === null || $row['elapsed'] !== null) {
            return;
        }
        $newNote = $note !== '' ? $note : $row['note'];
        $total = max(0, $total);
        if ($done !== $row['done'] || $total !== $row['total'] || $newNote !== $row['note']) {
            $row['changedAt'] = $this->clock->now();
            $this->lastChangeAt = $row['changedAt'];
        }
        $row['done'] = max(0, min($done, $total > 0 ? $total : $done));
        $row['total'] = $total;
        $row['unit'] = $unit;
        $row['note'] = $newNote;
        $this->changedFolders = $row;
        $this->publishAny();
    }

    /**
     * Ends the Changed Folders row with `$figure`, its totals as in `120 folders, 3,400 files,
     * 210 NFO files`, or with `$note` when it has none, and freezes its time. Media info and the
     * waiting lanes go back to waiting for media info, which reads the files the walk queued.
     */
    public function endChangedFolders(string $figure, string $note = ''): void
    {
        $row = $this->changedFolders;
        if ($row === null || $row['elapsed'] !== null) {
            return;
        }
        $now = $this->clock->now();
        $this->changedFolders = [...$row, 'done' => 0, 'total' => 0, 'note' => $note, 'figure' => $figure, 'elapsed' => max(0.0, $now - $row['startedAt'])];
        $this->refreshWaitingNotes();
        // Media info waited while the walk ran, so its own quiet starts again now.
        $this->stageChangedAt[ScanPhase::mediaInfo()->value] = $now;
        $this->lastChangeAt = $now;
        $this->publishAny();
    }

    /** Whether the walk of the changed folders is running now. */
    private function walksChangedFolders(): bool
    {
        return $this->changedFolders !== null && $this->changedFolders['elapsed'] === null;
    }

    /** Gives every waiting lane the note of what it waits for now. */
    private function refreshWaitingNotes(): void
    {
        foreach (array_keys($this->waitingLanes) as $waiting) {
            if (isset($this->lanes[$waiting])) {
                $this->lanes[$waiting]['note'] = $this->waitingNote();
            }
        }
    }

    /** Publishes the open group's line, or the current phase's. */
    private function publishAny(): void
    {
        if ($this->groupPhases !== []) {
            $this->publishGroup();

            return;
        }
        $this->publish();
    }

    /** The Changed Folders row, or null on a scan that has not walked the changed folders. */
    private function changedFoldersStage(): ?Stage
    {
        $row = $this->changedFolders;
        if ($row === null) {
            return null;
        }
        if ($row['elapsed'] !== null) {
            return new Stage(self::CHANGED_FOLDERS_KEY, self::CHANGED_FOLDERS_LABEL, StageState::Done, null, null, self::capitalized($row['note']), (int) round($row['elapsed'] * 1000), $row['figure']);
        }
        $quietFor = $this->clock->now() - $row['changedAt'];
        $note = $quietFor < self::LIVENESS_AFTER_SECONDS
            ? self::capitalized($row['note'])
            : self::ended(self::capitalized($row['note'])) . ' ' . self::stillWorking($this->elapsed($quietFor));
        $counted = $row['total'] > 0;

        return new Stage(
            self::CHANGED_FOLDERS_KEY,
            self::CHANGED_FOLDERS_LABEL,
            StageState::Active,
            $counted ? $row['done'] : null,
            $counted ? $row['total'] : null,
            $note,
            (int) round(max(0.0, $this->clock->now() - $row['startedAt']) * 1000),
        );
    }

    /**
     * The walk's segment of the live line, in the group's form, `Changed Folders 40/120 walking …`,
     * or in a phase's, `Changed Folders 40 of 120 files, walking …`, or '' when no walk runs.
     */
    private function changedFoldersSegment(bool $inGroup): string
    {
        $row = $this->changedFolders;
        if ($row === null || !$this->walksChangedFolders()) {
            return '';
        }
        if ($row['total'] <= 0) {
            return self::CHANGED_FOLDERS_LABEL . ($inGroup ? ' ' : ': ') . $row['note'];
        }

        return $inGroup
            ? self::CHANGED_FOLDERS_LABEL . ' ' . $this->count($row['done']) . '/' . $this->count($row['total']) . ' ' . $row['note']
            : self::CHANGED_FOLDERS_LABEL . ' ' . $this->count($row['done']) . ' of ' . $this->count($row['total']) . ' ' . $row['unit'] . ', ' . $row['note'];
    }

    /**
     * How long this phase has been running, or ran for, in milliseconds.
     *
     * It is live for the phase that is working, recomputed on every emit so an uncounted phase
     * visibly moves, and frozen at its recorded value once the phase is over. A phase that never
     * started returns null, and so does a run whose reporter was built after the phase. No such
     * path exists today, and null is what a future one should show rather than a fabricated zero.
     *
     * It reads {@see $stageElapsed} first. An active row on a finished run is where a killed scan
     * stopped, and its last recorded duration is the true one, where recomputing from now would
     * grow the number of a phase that has not existed for hours.
     */
    private function elapsedMsFor(ScanPhase $phase, StageState $state): ?int
    {
        $laneStartedAt = $this->providerLaneStartedAt[$phase->value] ?? null;
        if ($laneStartedAt !== null) {
            $laneElapsed = $this->providerLaneElapsed[$phase->value] ?? ($state === StageState::Active ? $this->clock->now() - $laneStartedAt : null);

            return $laneElapsed === null ? null : (int) round(max(0.0, $laneElapsed) * 1000);
        }
        $recorded = $this->stageElapsed[$phase->value] ?? null;
        if ($recorded !== null) {
            // A wave-2 pass working this lane adds to its recorded time as it goes.
            $pass = $this->lanePasses[$phase->value] ?? null;
            $live = $pass !== null && $pass['worked'] ? $this->passSeconds($pass) : 0.0;

            return (int) round(($recorded + $live) * 1000);
        }

        $startedAt = $this->stageStartedAt[$phase->value] ?? null;
        if ($startedAt === null || $state !== StageState::Active) {
            return null;
        }

        return (int) round(max(0.0, $this->clock->now() - $startedAt) * 1000);
    }

    /**
     * Freezes a phase's duration at the boundary that ends it.
     *
     * It does nothing for a phase that was never begun, because {@see endPhase()} can be reached
     * for a phase the plan predicted and the run skipped outright, and 0ms would read as work
     * that happened instantly rather than work that did not happen.
     */
    private function recordStageElapsed(ScanPhase $phase): void
    {
        $startedAt = $this->stageStartedAt[$phase->value] ?? null;
        if ($startedAt === null) {
            return;
        }
        $this->stageElapsed[$phase->value] = max(0.0, $this->clock->now() - $startedAt);
        if (isset($this->providerLaneStartedAt[$phase->value])) {
            $this->providerLaneElapsed[$phase->value] = max(0.0, $this->clock->now() - $this->providerLaneStartedAt[$phase->value]);
        }
    }

    /** Ends the lane's open wave-2 pass, adding its time to its lane's when it did any work. */
    private function endLanePass(ScanPhase $phase): void
    {
        $pass = $this->lanePasses[$phase->value] ?? null;
        unset($this->lanePasses[$phase->value]);
        if ($pass === null || !$pass['worked']) {
            return;
        }
        $phase = $pass['phase']->value;
        $this->stageElapsed[$phase] = ($this->stageElapsed[$phase] ?? 0.0) + $this->passSeconds($pass);
        // A pass that only noted its work leaves the row the count it took over, so a finished
        // Sonarr row reads its titles rather than nothing after an owed read pass with no title.
        if ($pass['kept'] !== null && isset($this->lanes[$phase]) && $this->lanes[$phase]['total'] === 0) {
            [$this->lanes[$phase]['done'], $this->lanes[$phase]['total']] = $pass['kept'];
        }
    }

    /** @param array{phase: ScanPhase, startedAt: float, worked: bool, label: string, share: float, kept: array{int, int}|null} $pass */
    private function passSeconds(array $pass): float
    {
        return max(0.0, $this->clock->now() - $pass['startedAt']);
    }

    /**
     * The checklist for a plan whose scan has not started yet.
     *
     * It exists because a scan's first progress line and its first useful checklist are minutes
     * apart. `scan()` opens the reconcile phase and walks the whole tree building a file list
     * before it can report a single unit, which on a large library is several minutes during
     * which the job is running, healthy and emitting nothing. No emit means no checklist written,
     * and the dashboard gates the Monitor button on having one, so the button sat dead for the
     * stretch a worried reader would reach for it. The plan is known before any of that, because
     * {@see ScanPlan} is derived from the gates, so the whole list is published on the run's
     * opening milestone emit.
     *
     * The first phase is reported as active rather than pending. This snapshot is on screen only
     * between the job going running and the scan reporting its first unit, and for all of that
     * window the first phase is what is happening. An all-pending list would describe a scan that
     * had not begun, which is the impression this feature exists to remove.
     */
    public static function pendingSnapshot(ScanPlan $plan): StageSnapshot
    {
        $stages = [];
        foreach ($plan->phases as $index => $phase) {
            $stages[] = self::stageFor($phase, $index === 0 ? StageState::Active : StageState::Pending);
        }

        return new StageSnapshot($stages);
    }

    /**
     * One checklist row for a phase. It is the single place a phase's stage key and label are
     * decided, so the pre-scan list and the live one cannot disagree about which row is which.
     * The key is what `src/Web/Views/partials/task-monitor-stages-modal.php` patches by,
     * so a drift between the two would stop updating a row with no symptom.
     */
    private static function stageFor(ScanPhase $phase, StageState $state, ?int $done = null, ?int $total = null, string $note = '', string $figure = ''): Stage
    {
        return new Stage($phase->value, $phase->laneLabel(), $state, $done, $total, self::capitalized($note), null, $figure);
    }

    private function stateOf(ScanPhase $phase): StageState
    {
        if ($this->inConcurrentGroup() && isset($this->lanes[$phase->value])) {
            // A lane that has closed is done. One held by holdLaneAt() is still active,
            // because the pass that owns its remainder has not run yet.
            return $this->lanes[$phase->value]['closed'] ? StageState::Done : StageState::Active;
        }

        if ($this->phase === $phase) {
            return StageState::Active;
        }

        if (isset($this->skippedPhases[$phase->value])) {
            return StageState::Skipped;
        }

        if (isset($this->finishedPhases[$phase->value])) {
            return StageState::Done;
        }

        // A provider's lane that has counted works before its stage begins.
        if (isset($this->providerLaneCounts[$phase->value], $this->providerLaneShares[$phase->value])) {
            return StageState::Active;
        }

        return StageState::Pending;
    }

    /**
     * @return array{0: ?int, 1: ?int, 2: string, 3: string} [done, total, note, figure]
     */
    private function countsFor(ScanPhase $phase): array
    {
        if ($this->inConcurrentGroup() && isset($this->lanes[$phase->value])) {
            $lane = $this->lanes[$phase->value];
            // A finished lane of several passes counts its first pass, which read the titles
            // the scan found, and its note says what each pass read.
            $byPass = $lane['closed'] ? self::passesRow($phase, $lane) : null;
            if ($byPass !== null) {
                return [$byPass['done'], $byPass['total'], $byPass['note'], ''];
            }
            $counted = $lane['total'] > 0 && $phase->showsUnitCount();
            // A media server's walk inside one library shows its count in the count cell, and the
            // message keeps the pass and the library.
            if (!$counted && !$lane['closed'] && $lane['walk'] !== null) {
                return [null, null, self::laneNote([...$lane, 'note' => $lane['walk']->label]), $lane['walk']->figure()];
            }
            $read = $lane['closed'] && !$counted ? $this->readNote($phase) : '';

            return [
                $counted ? $lane['done'] : null,
                $counted ? $lane['total'] : null,
                // The figure replaces the walk's last note and keeps the pass that read it.
                $read !== '' ? $lane['pass'] : self::laneNote($lane),
                $read,
            ];
        }

        if ($this->phase === $phase) {
            $counted = $this->total > 0 && $phase->showsUnitCount();
            if (!$counted && $this->walk !== null) {
                return [null, null, $this->walk->label, $this->walk->figure()];
            }

            return [
                $counted ? $this->done : null,
                $counted ? $this->total : null,
                $this->detail,
                '',
            ];
        }

        if (isset($this->finishedCounts[$phase->value])) {
            $counts = $this->finishedCounts[$phase->value];
            return [$counts['done'], $counts['total'], $counts['note'], $counts['figure']];
        }

        if (isset($this->providerLaneCounts[$phase->value], $this->providerLaneShares[$phase->value])) {
            [$done, $total] = $this->providerLaneCounts[$phase->value];

            // A lane that has ended its process to wait counts nothing on its row, which then
            // says what it waits for, see waitSentence().
            return isset($this->providerLaneEnded[$phase->value]) ? [null, null, '', ''] : [$done, $total, 'Tabularr asks ' . $phase->laneLabel() . ' about its titles while the other steps run.', ''];
        }

        return [null, null, '', ''];
    }

    /**
     * Opens a group of phases that run at the same time rather than in sequence.
     *
     * Sequential phase brackets cannot express this, because {@see beginPhase()} keeps one
     * current phase and {@see ScanPlan::percentFor()} credits every earlier-ordered phase as
     * finished, so two lanes emitting in turn would drag the bar back and forth. Inside a group
     * the members share one band, spent by time through {@see groupDisplay()}, and the bar only
     * moves forwards.
     *
     * `$parentLane` is the phase this process works itself. `advance()` and `note()` keep meaning
     * this process's own progress and route there, so the phase bodies that already treat this
     * object as a {@see WorkProgressListener} need no changes.
     *
     * A member outside the plan is dropped. When none survive, no group opens and the caller's
     * sequential path stays correct.
     *
     * @param list<ScanPhase> $phases
     */
    public function beginConcurrentGroup(array $phases, ScanPhase $parentLane, string $detail = ''): void
    {
        $members = $this->plan->orderedMembers($phases);
        if ($members === []) {
            return;
        }

        $this->phase = null;
        $this->groupPhases = $members;
        $this->groupTail = '';
        $this->tailWaitsForLanes = false;
        $this->lanes = [];
        foreach ($members as $member) {
            $this->lanes[$member->value] = [
                'done'     => 0,
                'total'    => 0,
                'note'     => '',
                'fraction' => 0.0,
                'ceiling'  => 1.0,
                'closed'   => false,
                'within'   => 0.0,
                'pass'     => '',
                'base'     => 0.0,
                'span'     => 1.0,
                'firstSpan' => 1.0,
                'firstDone' => false,
                'heldSeconds' => 0.0,
                'heldSince' => null,
                'heldUntil' => null,
                'passName' => '',
                'passNumber' => 1,
                'passWorked' => false,
                'workedPasses' => [],
                'passCounts' => [],
                'passNames' => [],
                'walk' => null,
            ];
        }
        foreach ($members as $member) {
            if (isset($this->fillSeconds[$member->value])) {
                $this->holdLaneForFill($member);
            }
        }
        $this->laneWaveOneSeconds = 0.0;
        $this->serverLaneSeconds = 0.0;
        $this->groupStartedAt = $this->clock->now();
        $this->waveOneEndedAt = null;
        $this->closedGroup = [];
        $this->reachedIndex = max($this->reachedIndex, $this->plan->positionOf($members[count($members) - 1]) - 1);
        $this->groupPercent = 0;
        $this->lastEarned = 0.0;
        $this->lastDisplay = 0.0;
        $this->parentLane = in_array($parentLane, $members, true) ? $parentLane : $members[0];
        $this->groupOwnLane = $this->parentLane;
        $this->detail = $detail;
        $this->phaseStartedAt = $this->clock->now();
        $this->lastChangeAt = $this->phaseStartedAt;
        // Every member starts together, because that is what a concurrent group is. A lane
        // spawned as a child process is running from this moment whether or not the parent has
        // heard from it yet.
        foreach ($members as $member) {
            $this->stageStartedAt[$member->value] ??= $this->phaseStartedAt;
            $this->stageChangedAt[$member->value] = $this->phaseStartedAt;
        }
        // A provider's lane starts with the others.
        foreach (array_keys($this->providerLaneShares) as $key) {
            $this->providerLaneStartedAt[$key] ??= $this->phaseStartedAt;
        }
        $this->logMemory($this->parentLane, 'group-begin');
        $this->publishGroup();
    }

    public function inConcurrentGroup(): bool
    {
        return $this->groupPhases !== [];
    }

    /**
     * Caps how much of a phase the current pass may be credited for.
     *
     * A satellite phase is not finished when its wave-1 lane exits, because whatever the lane's
     * scope did not cover is walked afterwards by wave 2 in this process. Without this cap a
     * lane that exited having done nothing is credited its whole slice. On a large music library
     * where wave 1 gets 0 title paths and wave 2 gets all 261, all five lanes read done at 99%
     * for 89 of the scan's 90 minutes while Jellyfin took 31 minutes and Emby 56 minutes walking
     * the music sections underneath.
     *
     * `$ceiling` is the share of the phase's work this pass owns, and it is measured rather than
     * guessed, because both passes' title counts are known when the group opens.
     * {@see setParentLane()} releases it when the owning pass takes over.
     *
     * A held lane has more passes to come, so its row names this one as the first. Their
     * number is not known yet, because wave 2 decides it from what wave 1 leaves. The name says
     * what the lane leaves for later: Lidarr the held albums, a media server its music sections,
     * and Sonarr or Radarr the titles media info adds.
     *
     * `$heldAlbums` sizes the lane's share of the bar: each held album costs the lane's
     * {@see \App\Connections\Registry\ConnectionScanWeights::$heldAlbumMicroseconds} in wave 2,
     * on top of any unsettled libraries {@see sizeFill()} priced.
     */
    public function holdLaneAt(ScanPhase $phase, float $ceiling, int $heldAlbums = 0): void
    {
        if (!isset($this->lanes[$phase->value])) {
            return;
        }
        $ceiling = min(1.0, max(0.0, $ceiling));
        $name = match (true) {
            $phase->syncsMusicAlbums() => 'all but the held albums',
            $phase->mediaServerType() !== null => 'all but music',
            default => 'titles found by the file scan',
        };
        $lane = $this->lanes[$phase->value];
        $lane['ceiling'] = $ceiling;
        $lane['span'] = $ceiling;
        $lane['firstSpan'] = $ceiling;
        $lane['heldSeconds'] = max(0, $heldAlbums) * $phase->scanWeights()->heldAlbumMicroseconds / 1_000_000
            + ($this->fillSeconds[$phase->value] ?? 0.0);
        $lane['passName'] = $name;
        $lane['pass'] = 'pass 1: ' . $name;
        $this->lanes[$phase->value] = $lane;
    }

    /**
     * Holds a media server's first pass short of its end, because its wave-2 pass reads the
     * libraries an earlier scan left unsettled, and gives that pass their time. The split of
     * the lane's fraction is a boundary between the passes and carries no weight, because a
     * scan spent by time weighs the passes by their seconds.
     */
    private function holdLaneForFill(ScanPhase $phase): void
    {
        $name = 'all but the unfinished libraries';
        $lane = $this->lanes[$phase->value];
        $lane['ceiling'] = self::FILL_FIRST_PASS_SHARE;
        $lane['span'] = self::FILL_FIRST_PASS_SHARE;
        $lane['firstSpan'] = self::FILL_FIRST_PASS_SHARE;
        $lane['heldSeconds'] = $this->fillSeconds[$phase->value] ?? 0.0;
        $lane['passName'] = $name;
        $lane['pass'] = 'pass 1: ' . $name;
        $this->lanes[$phase->value] = $lane;
    }

    /**
     * Points `advance()` and `note()` at a different lane for one wave-2 pass. Wave 2 calls it
     * before each pass the parent makes over a phase after the child lanes have finished, still
     * inside the one open group.
     *
     * `$name` names the pass, and the row reads it numbered, as in `pass 2 of 3: music`.
     * `$passesLeft` counts this pass and the ones after it, so the pass owns an even part of the
     * lane's unearned fraction and counts its own work from 0. Production's first scan added
     * each pass's library total to the last, and Jellyfin and Emby read 24 for 8 libraries.
     * `$walksHeldWork` marks the pass that walks what wave 1 held back, which owns all of the
     * unearned fraction, because the held albums are the lane's wave-2 time and the passes
     * after it take seconds. When the lane also reads unsettled libraries, a later pass reads
     * them, and the held albums own only their part of the lane's wave-2 seconds.
     *
     * It releases whatever share {@see holdLaneAt()} held back, because this pass owns it. The
     * lane re-opens when the pass reports work rather than here, so a pass with nothing to do
     * leaves a finished lane as it was. The earned fraction is untouched, because it is
     * monotone and the bar must not rewind when a second pass picks the phase up.
     */
    public function setParentLane(ScanPhase $phase, string $name = '', int $passesLeft = 1, bool $walksHeldWork = false): void
    {
        if (!isset($this->lanes[$phase->value])) {
            return;
        }
        if ($this->parentLane !== null && $this->parentLane !== $phase) {
            $this->endLanePass($this->parentLane);
        }
        $this->openLanePass($phase, $name, $passesLeft, $walksHeldWork);
        $this->parentLane = $phase;
    }

    /**
     * Opens a wave-2 pass over a lane, as {@see setParentLane()} describes, without pointing
     * `advance()` and `note()` at it, because a wave 2 lane in its own process makes the pass and
     * its events arrive through {@see advanceLaneFromChild()} and {@see noteLane()}. A pass the
     * lane had open ends first.
     */
    public function openLanePass(ScanPhase $phase, string $name = '', int $passesLeft = 1, bool $walksHeldWork = false): void
    {
        if (!isset($this->lanes[$phase->value])) {
            return;
        }

        $this->endLanePass($phase);
        $lane = self::withPassNameFinished($this->lanes[$phase->value]);
        $passesLeft = max(1, $passesLeft);
        $number = $lane['passNumber'] + 1;
        $label = $name === '' ? '' : sprintf('pass %d of %d: %s', $number, $number + $passesLeft - 1, $name);
        $lane['passNumber'] = $number;
        $lane['passName'] = $name;
        $lane['ceiling'] = 1.0;
        $lane['heldSince'] ??= $this->clock->now();
        if (isset($this->waitingLanes[$phase->value])) {
            unset($this->waitingLanes[$phase->value]);
            $lane['note'] = '';
        }
        $this->lanes[$phase->value] = $lane;
        $this->lanePasses[$phase->value] = [
            'phase'      => $phase,
            'startedAt'  => $this->clock->now(),
            'worked'     => false,
            'label'      => $label,
            'share'      => $walksHeldWork ? $this->heldAlbumShare($phase, $lane) : 1.0 / $passesLeft,
            'kept'       => null,
        ];
        // A named lane is running again, so the group is no longer in its tail. The pass's
        // liveness counts from its own start, never from the lane's last change in wave 1.
        $this->groupTail = '';
        $this->tailWaitsForLanes = false;
        $this->lastChangeAt = $this->clock->now();
        $this->stageChangedAt[$phase->value] = $this->lastChangeAt;
    }

    /**
     * The part of a held lane's wave-2 seconds its held albums take, which is all of it unless
     * the lane also reads unsettled libraries.
     *
     * @param LaneState $lane
     */
    private function heldAlbumShare(ScanPhase $phase, array $lane): float
    {
        $fill = $this->fillSeconds[$phase->value] ?? 0.0;
        if ($fill <= 0.0 || $lane['heldSeconds'] <= 0.0) {
            return 1.0;
        }

        return max(0.0, $lane['heldSeconds'] - $fill) / $lane['heldSeconds'];
    }

    /**
     * Progress a lane's process reports, which counts toward the lane's open wave-2 pass when it
     * has one, as the scanning process's own progress does, and toward the lane otherwise.
     */
    public function advanceLaneFromChild(ScanPhase $phase, int $done, int $total, string $note = ''): void
    {
        if (isset($this->lanePasses[$phase->value])) {
            $this->advanceLanePass($phase, $done, $total, $note);

            return;
        }
        $this->advanceLane($phase, $done, $total, $note);
    }

    /** Progress from a wave-2 pass, counted on its own once the pass takes its lane over. */
    private function advanceLanePass(ScanPhase $phase, int $done, int $total, string $detail): void
    {
        if ($done <= 0 && $total <= 0) {
            return;
        }

        $this->claimLaneForPass($phase);
        $this->advanceLane($phase, $done, $total, $detail);
    }

    /**
     * Hands the lane to the open wave-2 pass the first time that pass reports work: its own
     * counts from 0, its label on the row, and its slice of what the lane has not yet earned.
     */
    private function claimLaneForPass(ScanPhase $phase): void
    {
        $pass = $this->lanePasses[$phase->value] ?? null;
        if ($pass === null || $pass['worked']) {
            return;
        }
        $lane = $this->lanes[$phase->value];
        $lane['passWorked'] = true;
        $pass['worked'] = true;
        $pass['kept'] = $lane['total'] > 0 ? [$lane['done'], $lane['total']] : null;
        $this->lanePasses[$phase->value] = $pass;

        $lane['closed'] = false;
        $lane['heldUntil'] = null;
        $lane['done'] = 0;
        $lane['total'] = 0;
        $lane['within'] = 0.0;
        $lane['note'] = '';
        $lane['walk'] = null;
        $lane['pass'] = $pass['label'];
        $lane['base'] = $lane['fraction'];
        $lane['span'] = (1.0 - $lane['fraction']) * $pass['share'];
        $this->lanes[$phase->value] = $lane;
    }

    /**
     * Progress for one lane of the open group. It is the forwarding point for a child process's
     * IPC events and for the parent's own lane.
     */
    public function advanceLane(ScanPhase $phase, int $done, int $total, string $note = ''): void
    {
        if (!isset($this->lanes[$phase->value])) {
            return;
        }

        $lane = $this->lanes[$phase->value];
        [$note, $lane['walk']] = self::walkOfAdvance($phase, $done, $total, $note, $lane['walk']);
        $newNote = $note !== '' ? $note : $lane['note'];
        $changed = $done !== $lane['done'] || $newNote !== $lane['note'];

        if ($done !== $lane['done']) {
            $lane['within'] = 0.0;
        }
        $lane['done'] = max(0, $done);
        if ($total > 0) {
            $lane['total'] = $total;
        }
        $lane['note'] = $newNote;
        $lane['passWorked'] = $lane['passWorked'] || $done > 0 || $total > 0 || $note !== '';
        if ($lane['total'] > 0) {
            $lane['passCounts'][$lane['passNumber']] = [$lane['done'], $lane['total']];
        }
        $this->lanes[$phase->value] = $this->recomputeLaneFraction($lane);
        if ($phase === ScanPhase::mediaInfo() && $total > 0) {
            $this->laneWaveOneSeconds = max($this->laneWaveOneSeconds, $total * $this->costs->mediaInfoFileSeconds(false));
        }

        if ($changed) {
            $this->lastChangeAt = $this->clock->now();
            $this->stageChangedAt[$phase->value] = $this->lastChangeAt;
        }
        $this->publishGroup();
    }

    /**
     * Replaces one lane's description without completing any of its units.
     *
     * `$unitFraction` moves the bar within the lane's current unit, which is the only thing that
     * moves while a lane spends half an hour inside one library. It is monotone within the unit
     * for the reason the sequential path's is.
     */
    public function noteLane(ScanPhase $phase, string $note, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        if (!isset($this->lanes[$phase->value])) {
            return;
        }
        // A note from an open wave-2 pass is that pass at work.
        if ($note !== '') {
            $this->claimLaneForPass($phase);
        }
        $lane = $this->lanes[$phase->value];
        $lane['note'] = $note;
        $lane['walk'] = $count;
        $lane['passWorked'] = $lane['passWorked'] || $note !== '';
        $lane['within'] = max($lane['within'], min(1.0, max(0.0, $unitFraction)));
        $this->lanes[$phase->value] = $this->recomputeLaneFraction($lane);
        $this->lastChangeAt = $this->clock->now();
        $this->stageChangedAt[$phase->value] = $this->lastChangeAt;
        $this->publishGroup();
    }

    /**
     * One lane's earned share, from its counts and its within-unit estimate.
     *
     * It is monotone by construction, because a lane that revises its total upward, as the
     * Servarr lane does while it learns its title count in stages, must not shrink the slice it
     * already earned. It is placed in the slice the current pass owns, from `base` across
     * `span`, because the counts are over this pass's scope rather than the whole phase's.
     *
     * @param LaneState $lane
     * @return LaneState
     */
    private function recomputeLaneFraction(array $lane): array
    {
        if ($lane['total'] > 0) {
            $lane['fraction'] = max(
                $lane['fraction'],
                $lane['base'] + min(1.0, ($lane['done'] + $lane['within']) / $lane['total']) * $lane['span'],
            );
        }

        return $lane;
    }

    /**
     * A lane's note, led by its pass when it has several, as in
     * `pass 2 of 3: music, Music: 152,500 of 296,000 tracks`.
     *
     * @param LaneState $lane
     */
    private static function laneNote(array $lane): string
    {
        if ($lane['pass'] === '') {
            return $lane['note'];
        }

        return $lane['note'] === '' ? $lane['pass'] : $lane['pass'] . ', ' . $lane['note'];
    }

    /**
     * A finished lane of several passes as its row shows it: the count of its first pass, which
     * read the titles the scan found, and a note naming what each pass read, as in `Sonarr read
     * 938 titles, then 197 titles not yet answered.`, or null for a lane that counted in fewer
     * than two passes.
     *
     * @param LaneState $lane
     * @return array{done: int, total: int, note: string}|null
     */
    private static function passesRow(ScanPhase $phase, array $lane): ?array
    {
        $byPass = $phase->showsUnitCount() ? self::countsByPass($lane) : '';
        if ($byPass === '') {
            return null;
        }
        ksort($lane['passCounts']);
        $first = reset($lane['passCounts']);
        if ($first === false) {
            return null;
        }
        [$done, $total] = $first;

        return ['done' => $done, 'total' => $total, 'note' => $phase->laneLabel() . ' read ' . $byPass . '.'];
    }

    /**
     * What a pass that names the libraries it reads, rather than what it counts, counted, as each
     * pass name a held first pass takes reads in a finished lane's sentence.
     */
    private const array COUNTED_IN = [
        'all but the unfinished libraries' => 'titles in every library but the unfinished ones',
        'all but the held albums' => 'titles in every library but the held albums',
        'all but music' => 'titles in every library but music',
    ];

    /**
     * What a finished lane counted, pass by pass, as in `35,733 titles found by the file scan,
     * then 8 titles not yet answered`, or '' when fewer than two passes counted. The counts are
     * not summed, because an owed read pass can read titles an earlier pass already counted. A
     * pass named by the libraries it reads says what it counted in them, as in `7 titles in every
     * library but the unfinished ones`.
     *
     * @param LaneState $lane
     */
    private static function countsByPass(array $lane): string
    {
        if (count($lane['passCounts']) < 2) {
            return '';
        }
        ksort($lane['passCounts']);
        $parts = [];
        foreach ($lane['passCounts'] as $number => [$done, $total]) {
            $name = $lane['passNames'][$number] ?? '';
            $count = $done >= $total
                ? CountFormatter::format($total)
                : CountFormatter::format($done) . ' of ' . CountFormatter::format($total);
            $parts[] = $count . ' ' . (self::COUNTED_IN[$name] ?? ($name !== '' ? $name : 'titles'));
        }

        return implode(', then ', $parts);
    }

    /**
     * A pass over a lane finished, and its share is credited in full. That includes a pass that
     * produced no countable units, as an unchanged media server answering from its watermark
     * does, which is the case an unfinished fraction would otherwise strand below the group
     * boundary forever.
     *
     * It credits the pass's share rather than the lane. A lane held back by {@see holdLaneAt()}
     * is credited only up to its ceiling and keeps reporting, because the pass that owns the rest
     * has not run yet. With no hold, which is every scan that has no wave-2 work, this credits
     * the whole slice and reports the lane as done.
     */
    public function endLane(ScanPhase $phase, string $note = ''): void
    {
        $inPass = isset($this->lanePasses[$phase->value]);
        if ($inPass) {
            $this->endLanePass($phase);
        }
        if (!isset($this->lanes[$phase->value])) {
            return;
        }
        $lane = self::withPassNameFinished($this->lanes[$phase->value]);
        // A held lane that ends again with no wave-2 pass open has nothing left to read, so it
        // is credited in full rather than left waiting.
        if (!$inPass && $lane['firstDone']) {
            $lane['ceiling'] = 1.0;
        }
        $ceiling = $lane['ceiling'];
        $lane['fraction'] = max($lane['fraction'], $ceiling);
        $lane['closed'] = $ceiling >= 1.0;
        $lane['firstDone'] = true;
        $lane['walk'] = null;
        if ($lane['closed'] && $lane['heldSince'] !== null) {
            $lane['heldUntil'] = $this->clock->now();
        }
        // A finished row names only the passes that did any work, so one that had nothing to
        // do neither counts nor leaves the row reading as stopped before its last pass.
        if ($lane['closed']) {
            $lane['pass'] = self::finishedPassLabel($lane['workedPasses']);
        }
        $this->lanes[$phase->value] = $lane;
        // The first close records the lane's own run, including a held lane's. A later close
        // ends a wave-2 pass, which added its own time above if it did any work.
        if (!isset($this->stageElapsed[$phase->value])) {
            $this->recordStageElapsed($phase);
        }
        if ($note !== '') {
            $this->lanes[$phase->value]['note'] = $note;
        }
        // A held lane's first pass is over, and the rest of the phase waits for wave 2, which
        // starts after media info and takes one lane at a time.
        if ($ceiling < 1.0) {
            $this->lanes[$phase->value]['note'] = $this->waitingNote();
            $this->waitingLanes[$phase->value] = true;
        }
        if ($phase === $this->groupOwnLane) {
            foreach (array_keys($this->waitingLanes) as $waiting) {
                $this->lanes[$waiting]['note'] = $this->waitingNote();
            }
        }
        // The parent's own pass is over, so what it does next is the group's tail, never this
        // lane's. Production's 3 hour unlisted-file check reported under Emby's name.
        if ($this->parentLane === $phase) {
            $this->parentLane = null;
        }
        $this->noteWaveOneEnd();
        $this->lastChangeAt = $this->clock->now();
        $this->stageChangedAt[$phase->value] = $this->lastChangeAt;
        $this->logMemory($phase, 'lane-end');
        $this->publishGroup();
    }

    /** Records when the last lane finished its first pass, which ends wave 1's time. */
    private function noteWaveOneEnd(): void
    {
        if ($this->waveOneEndedAt !== null) {
            return;
        }
        foreach ($this->lanes as $lane) {
            if (!$lane['firstDone']) {
                return;
            }
        }
        $this->waveOneEndedAt = $this->clock->now();
    }

    /**
     * The lane with its current pass ended, its name kept when the pass did any work.
     *
     * @param LaneState $lane
     * @return LaneState
     */
    private static function withPassNameFinished(array $lane): array
    {
        if ($lane['passWorked']) {
            $lane['workedPasses'][] = $lane['passName'];
        }
        $lane['passNames'][$lane['passNumber']] = $lane['passName'];
        $lane['passWorked'] = false;

        return $lane;
    }

    /**
     * A finished lane's pass label, numbered over the passes that did work: the name alone for
     * one, `pass 2 of 2: music` for two, and '' when the only one had no name.
     *
     * @param list<string> $workedPasses
     */
    private static function finishedPassLabel(array $workedPasses): string
    {
        $count = count($workedPasses);
        $last = $workedPasses[$count - 1] ?? '';
        if ($count < 2 || $last === '') {
            return $last;
        }

        return sprintf('pass %d of %d: %s', $count, $count, $last);
    }

    /**
     * What a waiting lane waits for: the walk of the changed folders while it runs, media info
     * while it runs, then its turn in wave 2.
     */
    private function waitingNote(): string
    {
        $own = $this->groupOwnLane;

        if ($this->walksChangedFolders()) {
            return self::CHANGED_FOLDERS_WAIT;
        }

        return $own !== null && isset($this->lanes[$own->value]) && !$this->lanes[$own->value]['closed']
            ? 'waiting for media info'
            : 'waiting for its turn';
    }

    /**
     * Says that the group's own lane has ended and the scan waits for the lanes still working,
     * which the line names, as in "waiting for Plex and Emby", until the next note or until each
     * has ended.
     */
    public function waitForLanes(): void
    {
        if ($this->groupPhases === []) {
            return;
        }
        $this->groupTail = '';
        $this->tailWaitsForLanes = true;
        $this->lastChangeAt = $this->clock->now();
        $this->publishGroup();
    }

    /** The group's tail as the line shows it, with the lanes a wait for them names as they are now. */
    private function groupTailText(): string
    {
        if (!$this->tailWaitsForLanes) {
            return $this->groupTail;
        }
        $working = [];
        foreach ($this->groupPhases as $phase) {
            if (isset($this->lanes[$phase->value]) && !$this->lanes[$phase->value]['closed']) {
                $working[] = $phase->laneLabel();
            }
        }

        return $working === [] ? '' : 'waiting for ' . ListWords::joined($working);
    }

    /**
     * Closes the group, moving the bar to the last member's boundary. It is the group's
     * equivalent of {@see endPhase()} and the only emit allowed to claim that boundary.
     *
     * The group is torn down before the line goes out, for the reason given on
     * {@see endPhase()}, and it matters more here because on a parallel scan this is the last
     * emit the run makes. Its percent is 100, so it is always a milestone and always flushes,
     * and the checklist it writes is the one the monitor keeps. With the teardown after the
     * publish that checklist was a snapshot of five lanes mid-flight, spinning under a finished
     * job. Nothing later corrects it, because the task's terminal emit reports no news once the
     * scan has torn its reporter down, so that a finished checklist is not overwritten by an
     * empty one.
     */
    public function endConcurrentGroup(): void
    {
        if ($this->groupPhases === []) {
            return;
        }

        $last = $this->groupPhases[count($this->groupPhases) - 1];
        $reported = $this->parentLane ?? $last;
        // Composed while the group still exists, because the sentence carries the group's step
        // range, which is read off $groupPhases.
        $message = $this->groupCompletionMessage();

        // Every member of the group is over and the lane state is about to be discarded, so it
        // is recorded now or the checklist would show five finished phases as pending for the
        // rest of the run.
        // A lane keeps the time it recorded when it closed. Only one that never closed, a lane
        // whose child died before its end event, is timed here.
        foreach ($this->lanePasses as $pass) {
            $this->endLanePass($pass['phase']);
        }
        foreach ($this->groupPhases as $member) {
            $this->finishedPhases[$member->value] = true;
            if (!isset($this->stageElapsed[$member->value])) {
                $this->recordStageElapsed($member);
            }
            $lane = $this->lanes[$member->value] ?? null;
            if ($lane !== null) {
                $byPass = self::passesRow($member, self::withPassNameFinished($lane));
                $this->finishedCounts[$member->value] = $byPass !== null
                    ? [...$byPass, 'figure' => '']
                    : $this->finishedCountsOf($member, $lane['done'], $lane['total'], $lane['note']);
            }
        }

        foreach ($this->groupPhases as $member) {
            $this->closedGroup[$member->value] = true;
        }
        $this->closedGroupSeconds = max(0.0, $this->clock->now() - $this->groupStartedAt);
        $this->groupPhases = [];
        $this->lanes = [];
        $this->waitingLanes = [];
        $this->groupOwnLane = null;
        $this->parentLane = null;
        $this->lanePasses = [];
        $this->waveTwoAtOnce = 1;
        $this->groupTail = '';
        $this->tailWaitsForLanes = false;
        $this->detail = '';

        // Read after the teardown, so a scan spent by time counts the group by its own length.
        $percent = $this->spendsByTime()
            ? $this->timePercent($this->isLastPhase($last))
            : $this->plan->endPercentOf($last);
        $this->listener->onScanProgress($last, $percent, $message);
        $this->logMemory($reported, 'group-end');
    }

    private function publishGroup(): void
    {
        if ($this->groupPhases === []) {
            return;
        }

        $first = $this->groupPhases[0];
        $last = $this->groupPhases[count($this->groupPhases) - 1];

        // The same rule as publish(): approach the boundary and never claim it. Only
        // endConcurrentGroup() may, because only it knows every lane's uncounted tail is done
        // too. A wave 1 that grows mid-run holds the bar rather than rewinding it.
        if ($this->spendsByTime()) {
            $percent = $this->timePercent(false);
        } else {
            $groupEnd = $this->plan->endPercentOf($last);
            $percent = max($this->groupPercent, min(
                max($this->plan->startPercentOf($first), $groupEnd - 1),
                $this->plan->percentForGroupShare($this->groupPhases, $this->groupDisplay()),
            ));
        }
        $this->groupPercent = $percent;

        $reported = $this->parentLane ?? $first;
        $this->listener->onScanProgress($reported, $percent, $this->groupMessage());
        $this->beat();
    }

    /**
     * How far along the open group's band the bar stands, from 0 to 1.
     *
     * Each update spends the band left in proportion to the time earned since the last update
     * over the time now left, both from {@see groupTime()}. With estimates that never change this
     * is the earned share of the whole. When a lane's pace shows more time left than its estimate
     * said, the bar slows rather than holding or rewinding, and it still ends at the band's end.
     */
    private function groupDisplay(): float
    {
        [$earned, $total] = $this->groupTime();
        $gained = $earned - $this->lastEarned;
        $left = $total - $this->lastEarned;
        if ($gained > 0.0 && $left > 0.0) {
            $this->lastDisplay += (1.0 - $this->lastDisplay) * min(1.0, $gained / $left);
        }
        $this->lastEarned = $earned;

        return $this->lastDisplay;
    }

    /**
     * The open group's time earned so far and its whole time, in seconds.
     *
     * The group's time is wave 1, which lasts as long as its slowest member, then each held
     * lane's wave-2 passes in turn. Wave 1 is sized by the media info files at their classes'
     * costs, {@see waveOneSeconds()}, and a held lane by its held albums. A lane's wave-1 pass
     * runs beside media info and adds no time of its own, so a lane that ends early takes no
     * share at once. On production's first scan wave 1 is 6 h 28 min and wave 2 about
     * 1 h 40 min, and the bar spends the group's band in that proportion.
     *
     * On a scan spent by time wave 1 is the time it has run plus its estimate for what is left,
     * and its progress is media info's files at their costs, whatever the lanes' first passes
     * have done, so a wave 1 slower than its estimate grows as it goes and one that is over
     * counts what it took. Media info's reads that are slower than their cost size what is left
     * by their own pace, {@see mediaInfoPacedLeft()}, as they do in a step of their own.
     *
     * A wave-2 lane that has run for {@see SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS} is sized
     * by its own pace instead, and the lanes still to come by their estimates scaled by how far
     * the lanes so far missed theirs, because a slow server slows every lane that talks to it.
     *
     * With neither estimate, as on a scan whose media info had nothing to read and no lane was
     * held, wave 1 and each held lane weigh one unit each.
     *
     * @return array{float, float}
     */
    private function groupTime(): array
    {
        $firstPass = 1.0;
        $mediaInfoPass = null;
        $held = [];
        $spent = 0.0;
        $expected = 0.0;
        $waveOneSeconds = $this->waveOneSeconds();
        $ownLane = $this->groupOwnLane?->value;
        foreach ($this->lanes as $key => $lane) {
            $pass = $key === $ownLane && !$lane['firstDone'] && $this->mediaInfoIsCounted($waveOneSeconds)
                ? min(1.0, $this->mediaInfoSecondsDone / $waveOneSeconds)
                : self::firstPassProgress($lane);
            $firstPass = min($firstPass, $pass);
            if ($key === $ownLane) {
                $mediaInfoPass = $pass;
            }
            if ($lane['firstSpan'] >= 1.0) {
                continue;
            }
            $progress = self::heldPassProgress($lane);
            $elapsed = $this->heldElapsed($lane);
            $held[] = [$lane['heldSeconds'], $progress, $elapsed];
            if ($lane['heldSeconds'] > 0.0 && $progress > 0.0 && $elapsed > 0.0) {
                $spent += $elapsed;
                $expected += $lane['heldSeconds'] * $progress;
            }
        }

        $pace = $expected > 0.0 ? $spent / $expected : 1.0;
        $heldSeconds = 0.0;
        $heldEarned = 0.0;
        $heldProgress = 0.0;
        $heldRuns = [];
        foreach ($held as [$estimate, $progress, $elapsed]) {
            $seconds = $estimate * $pace;
            $earned = $seconds * $progress;
            if ($elapsed > 0.0 && $progress > 0.0) {
                $seconds = $elapsed / $progress;
                $earned = $elapsed;
            } elseif ($elapsed > 0.0) {
                $seconds = max($seconds, $elapsed);
            }
            $heldSeconds += $seconds;
            $heldEarned += $earned;
            $heldProgress += $progress;
            $heldRuns[] = $seconds;
        }
        // Lanes wave 2 runs side by side take as long as the slowest run of them, and the time
        // they earned counts in the same proportion, so the bar spends wave 2 as fast as it goes.
        $sideBySide = self::longestRun($heldRuns, $this->waveTwoAtOnce);
        if ($sideBySide < $heldSeconds && $heldSeconds > 0.0) {
            $heldEarned *= $sideBySide / $heldSeconds;
            $heldSeconds = $sideBySide;
        }

        if ($this->spendsByTime()) {
            // Wave 1 is sized by media info and the forced lanes' first passes, so its progress
            // is the one with the most time left. A plain scan's lane at 0 beside media info
            // would otherwise hold the bar while media info reads.
            $waveOnePass = $mediaInfoPass ?? $firstPass;
            if ($this->waveOneEndedAt !== null) {
                $waveOne = $this->waveOneEndedAt - $this->groupStartedAt;
                $earned = $waveOne;
            } else {
                $elapsed = max(0.0, $this->clock->now() - $this->groupStartedAt);
                [$done, $left] = $this->waveOneWork($waveOnePass, $waveOneSeconds, $elapsed);
                $pacedLeft = $this->mediaInfoPacedLeft($mediaInfoPass, $elapsed);
                if ($pacedLeft > $left) {
                    [$done, $left] = [$elapsed, $pacedLeft];
                }
                $laneLeft = $this->forcedLanesLeft($elapsed);
                if ($laneLeft > $left) {
                    [$done, $left] = [$elapsed, $laneLeft];
                }
                $waveOne = $elapsed + $left;
                $earned = $done + $left > 0.0 ? $waveOne * $done / ($done + $left) : 0.0;
            }

            return [$earned + $heldEarned, $waveOne + $heldSeconds];
        }

        if ($waveOneSeconds + $heldSeconds <= 0.0) {
            return [$firstPass + $heldProgress, 1.0 + count($held)];
        }

        return [$waveOneSeconds * $firstPass + $heldEarned, $waveOneSeconds + $heldSeconds];
    }

    /**
     * Tells the bar how many of wave 2's held lanes run at once, the lanes it starts and the
     * scanning process's own, so their time is the slowest run of them rather than their sum. It
     * may only shorten wave 2's time, which moves the bar on and never back.
     */
    public function waveTwoRunsAtOnce(int $lanes): void
    {
        $this->waveTwoAtOnce = max(1, $lanes);
        $this->publishGroup();
    }

    /**
     * How long `$seconds` take when `$atOnce` of them run side by side, each taken in turn from
     * the longest by the run that is free first.
     *
     * @param list<float> $seconds
     */
    private static function longestRun(array $seconds, int $atOnce): float
    {
        if ($atOnce <= 1 || count($seconds) < 2) {
            return array_sum($seconds);
        }
        rsort($seconds);
        $runs = array_fill(0, min($atOnce, count($seconds)), 0.0);
        foreach ($seconds as $one) {
            $free = array_keys($runs, min($runs), true)[0];
            $runs[$free] += $one;
        }

        return max($runs);
    }

    /**
     * The seconds media info has left in wave 1 at the pace its reads have shown, or 0 until they
     * have shown one. It follows {@see runningSeconds()}'s rule for media info as a step of its
     * own: once the reads have run {@see SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS} and done
     * {@see PACE_AFTER_SHARE} of their files' cost, the rest is priced at their pace, and the
     * caller takes it only when it is more than the estimate, so a fast disk keeps the bar its
     * costs give. Media info's progress is its files at their costs, which needs its own size.
     */
    private function mediaInfoPacedLeft(?float $pass, float $elapsed): float
    {
        if ($pass === null || !$this->mediaInfoIsCounted($this->waveOneSeconds())) {
            return 0.0;
        }
        if ($pass < self::PACE_AFTER_SHARE || $elapsed < SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS) {
            return 0.0;
        }

        return $elapsed * (1.0 - $pass) / $pass;
    }

    /**
     * The seconds the slowest forced lane still running its first pass has left, or 0.
     *
     * A lane has its estimate's unearned share left until it has done
     * {@see PACE_AFTER_SHARE} of its pass, and from then what its own pace says, because a
     * remote server answers at its own speed whatever its type's cost says.
     */
    private function forcedLanesLeft(float $elapsed): float
    {
        $left = 0.0;
        foreach ($this->laneFirstPassSeconds as $key => $seconds) {
            $lane = $this->lanes[$key] ?? null;
            if ($lane === null || $lane['firstDone']) {
                continue;
            }
            $progress = self::firstPassProgress($lane);
            $left = max($left, $progress >= self::PACE_AFTER_SHARE && $elapsed >= SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS
                ? $elapsed * (1.0 - $progress) / $progress
                : (1.0 - $progress) * $seconds);
        }

        return $left;
    }

    /**
     * The time wave 1 is expected to take: media info's size from {@see sizeMediaInfo()}, else
     * the larger of the walk's estimate and the media info lane's file count at the cost of a
     * video file.
     */
    private function waveOneSeconds(): float
    {
        $key = ScanPhase::mediaInfo()->value;
        if (isset($this->sizedByCount[$key])) {
            return $this->estimates[$key] ?? 0.0;
        }

        return max($this->laneWaveOneSeconds, $this->estimates[$key] ?? 0.0);
    }

    /** Whether media info's progress is its counted files' time, which needs its own size. */
    private function mediaInfoIsCounted(float $seconds): bool
    {
        return isset($this->sizedByCount[ScanPhase::mediaInfo()->value]) && $seconds > 0.0;
    }

    /** Whether the bar is spent by time, which a walking scan's is once its walk returns. */
    private function spendsByTime(): bool
    {
        return $this->workload !== null;
    }

    private function isLastPhase(ScanPhase $phase): bool
    {
        return ($this->plan->phases[count($this->plan->phases) - 1] ?? null) === $phase;
    }

    /**
     * The percent of a scan spent by time, which never goes below the last one. `$complete`
     * says the plan's last phase just ended, the one case that reaches 100.
     *
     * Each update spends the band left in proportion to the time earned since the last update
     * over the time now left, both from {@see scanTime()}. With estimates that hold this is the
     * time earned over the time predicted. When a step shows more time left than its estimate
     * said the bar slows rather than rewinding, and when it shows less the bar speeds up.
     *
     * While the walk runs the bar stays within the walk's share of the predicted time, because
     * a walk that finds more files than it was sized for grows that time behind a bar that keeps
     * what it spent. Production's sliced first scan read 85% when its walk ended at a third.
     * Each step still to come keeps its part of the bar, {@see ScanPlan::timeShareCeiling()}, so
     * a step that overruns its estimate holds the bar below the later steps' parts.
     */
    private function timePercent(bool $complete): int
    {
        if ($this->phase === ScanPhase::reconcile()) {
            $this->followTheWalkPace();
        }
        [$earned, $total, $walk] = $this->scanTime();
        $gained = $earned - $this->timeEarned;
        $left = $total - $this->timeEarned;
        if ($gained > 0.0 && $left > 0.0) {
            $this->timeShare += (1.0 - $this->timeShare) * min(1.0, $gained / $left);
        }
        if ($walk > 0.0 && $total > 0.0) {
            $this->timeShare = min($this->timeShare, $walk / $total);
        }
        // The steps still to come keep their part of the bar, which they spend once they begin.
        $this->timeShare = min($this->timeShare, $this->plan->timeShareCeiling($this->reachedIndex + 1));
        $this->timeEarned = $earned;
        $this->timePercent = max($this->timePercent, $this->plan->percentForTimeShare($this->timeShare, $complete));

        return $this->timePercent;
    }

    /**
     * The scan's time earned and its whole predicted time, in seconds.
     *
     * A finished step counts the time it took. The running step counts the time it has run
     * plus its estimate for the work left, and has earned its progress's share of that. The
     * open group counts {@see groupTime()}, and a closed one its own length once, because its
     * members overlap. A step still to come counts its estimate, and one the scan passed
     * without beginning counts nothing. A provider whose lane runs beside the group counts
     * {@see providerLaneLeft()}. The third figure is the walk's time while it runs.
     *
     * @return array{float, float, float}
     */
    private function scanTime(): array
    {
        $earned = 0.0;
        $total = 0.0;
        $walk = 0.0;
        $groupCounted = false;
        // The time the steps before the one counted still take, which a provider's lane runs beside.
        $ahead = 0.0;
        $firstGroupMember = $this->plan->enrichmentPhases()[0] ?? null;
        foreach ($this->plan->phases as $index => $phase) {
            $key = $phase->value;
            if (isset($this->closedGroup[$key]) || ($this->groupPhases !== [] && isset($this->lanes[$key]))) {
                if (!$groupCounted) {
                    $groupCounted = true;
                    [$groupEarned, $groupTotal] = $this->groupPhases !== []
                        ? $this->groupTime()
                        : [$this->closedGroupSeconds, $this->closedGroupSeconds];
                    $earned += $groupEarned;
                    $total += $groupTotal;
                    $ahead += max(0.0, $groupTotal - $groupEarned);
                }
                continue;
            }
            if (isset($this->finishedPhases[$key], $this->stageElapsed[$key])) {
                $earned += $this->stageElapsed[$key];
                $total += $this->stageElapsed[$key];
                continue;
            }
            if ($phase === $this->phase) {
                $progress = $this->runningProgress($phase);
                $ran = max(0.0, $this->clock->now() - ($this->stageStartedAt[$key] ?? $this->phaseStartedAt));
                $predicted = $this->runningSeconds($phase, $progress, $ran);
                $earned += $progress * $predicted;
                $total += $predicted;
                $ahead += (1.0 - $progress) * $predicted;
                if ($phase === ScanPhase::reconcile()) {
                    $walk = $predicted;
                }
                continue;
            }
            if ($index > $this->reachedIndex && isset($this->providerLaneShares[$key])) {
                $left = $this->providerLaneLeft($phase, $ahead);
                $total += $left;
                $ahead += $left;
                continue;
            }
            if ($index > $this->reachedIndex) {
                $total += $this->estimates[$key] ?? 0.0;
                $ahead += $this->estimates[$key] ?? 0.0;
                // Wave 1 lasts as long as the slowest forced lane when that outlasts media info.
                if ($phase === $firstGroupMember) {
                    $total += max(0.0, $this->forcedWaveOneSeconds() - ($this->plan->includes(ScanPhase::mediaInfo()) ? $this->estimates[ScanPhase::mediaInfo()->value] ?? 0.0 : 0.0));
                }
            }
        }

        return [$earned, $total, $walk];
    }

    /**
     * Seconds a provider's stage still to come takes when its lane runs beside the steps before it:
     * its opening reads, and what the lane has left of its pass beyond the `$ahead` seconds those
     * steps still take. A first scan's lanes finish beside media info, so their stages count their
     * opening reads alone.
     */
    private function providerLaneLeft(ScanPhase $phase, float $ahead): float
    {
        $fixed = $this->costs->fixedSeconds($phase);
        $work = max(0.0, ($this->estimates[$phase->value] ?? 0.0) - $fixed);

        return $fixed + max(0.0, $work * (1.0 - $this->providerLaneShares[$phase->value]) - $ahead);
    }

    /**
     * The running step's whole predicted time: the time it has run plus its estimate's share
     * for the work left. A metadata provider that has worked
     * {@see SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS} and {@see PACE_AFTER_SHARE} of
     * its titles is sized by its own pace instead, because only the pass learns which titles are
     * due. Production's Scan & Update of 2026-11-24 found every series due and fetched them all.
     *
     * Media info is sized by its pace by the same rule when that pace is slower than its estimate,
     * because its costs were measured on a fast disk and a read from a slow share takes far
     * longer. On a lab guest at 2 Mbit/s a scan of 400 new files stood at 96% at 70% of its time
     * and then at 96 to 98% while the reads took the rest. A pace faster than the estimate is not
     * used, so a fast disk keeps the bar its costs give.
     */
    private function runningSeconds(ScanPhase $phase, float $progress, float $ran): float
    {
        $estimated = $ran + (1.0 - $progress) * ($this->estimates[$phase->value] ?? 0.0);
        $paced = $progress >= self::PACE_AFTER_SHARE && $ran >= SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS;
        if ($paced && $phase->metadataProviderType() !== null) {
            return $ran / $progress;
        }
        if ($paced && $phase === ScanPhase::mediaInfo()) {
            return max($estimated, $ran / $progress);
        }

        return $estimated;
    }

    /**
     * How far the running sequential step has got, from 0 to 1: the walk's comparison and media
     * info by their files' costs once sized, and any other step by its units.
     */
    private function runningProgress(ScanPhase $phase): float
    {
        $estimate = $this->estimates[$phase->value] ?? 0.0;
        if ($phase === ScanPhase::reconcile() && $estimate > 0.0) {
            return min(1.0, $this->reconcileSecondsDone / $estimate);
        }
        if ($phase === ScanPhase::mediaInfo() && $this->mediaInfoIsCounted($estimate)) {
            return min(1.0, $this->mediaInfoSecondsDone / $estimate);
        }

        return $this->total > 0 ? min(1.0, ($this->done + $this->within) / $this->total) : 0.0;
    }

    /**
     * How long a held lane's wave-2 passes have run, or 0 until that is long enough to say
     * anything about its pace.
     *
     * @param LaneState $lane
     */
    private function heldElapsed(array $lane): float
    {
        if ($lane['heldSince'] === null) {
            return 0.0;
        }
        $elapsed = ($lane['heldUntil'] ?? $this->clock->now()) - $lane['heldSince'];

        return $elapsed >= SettingsRegistry::SCAN_PACE_EVIDENCE_SECONDS ? $elapsed : 0.0;
    }

    /**
     * How far a lane's wave-1 pass has got, from 0 to 1.
     *
     * @param LaneState $lane
     */
    private static function firstPassProgress(array $lane): float
    {
        if ($lane['firstDone']) {
            return 1.0;
        }

        return $lane['firstSpan'] > 0.0 ? min(1.0, $lane['fraction'] / $lane['firstSpan']) : 0.0;
    }

    /**
     * How far a held lane's wave-2 passes have got, from 0 to 1.
     *
     * @param LaneState $lane
     */
    private static function heldPassProgress(array $lane): float
    {
        if ($lane['closed'] || $lane['firstSpan'] >= 1.0) {
            return 1.0;
        }

        return min(1.0, max(0.0, ($lane['fraction'] - $lane['firstSpan']) / (1.0 - $lane['firstSpan'])));
    }

    /**
     * Gives the after-publish hook its turn. See {@see $publishHeartbeat}.
     *
     * It runs last, after the line has gone out rather than before it. The hook lets the lane
     * children get their say alongside this reporter, and anything it publishes lands after the
     * line that prompted it rather than in front of it.
     */
    private function beat(): void
    {
        if ($this->publishHeartbeat !== null) {
            ($this->publishHeartbeat)();
        }
    }

    private function groupMessage(): string
    {
        return $this->compose($this->groupBody(), $this->groupStepSuffix());
    }

    /**
     * Names the group as the settings do, in their MediaInfo and Matching section. A scan leaves
     * the MediaInfo step out while Read MediaInfo in Library Scans is off.
     */
    private function groupCompletionMessage(): string
    {
        $body = in_array(ScanPhase::mediaInfo(), $this->groupPhases, true) ? 'MediaInfo and matching done' : 'Matching done';

        return $this->compose($body, $this->groupStepSuffix());
    }

    /**
     * The step range, as in "steps 2-6 of 6". A group spans several plan positions, so the
     * single-step form would misstate where the scan is.
     *
     * The range is spelled with "of" rather than a slash. Written `steps 2-6/6`, the eye parses
     * it as two numbers over a denominator, and it was reported as unreadable. A range and a
     * fraction cannot share one separator, so the fraction gives it up, and
     * {@see stepSuffix()} spells the single-phase form the same way.
     */
    private function groupStepSuffix(): string
    {
        $first = $this->groupPhases[0];
        $last = $this->groupPhases[count($this->groupPhases) - 1];
        $from = $this->plan->positionOf($first);
        $to = $this->plan->positionOf($last);
        $count = $this->plan->phaseCount();

        if ($count <= 1 || $from < 1) {
            return '';
        }
        if ($from === $to) {
            return sprintf('step %d of %s', $from, CountFormatter::format($count));
        }

        return sprintf('steps %d-%d of %s', $from, $to, CountFormatter::format($count));
    }

    /**
     * One segment per lane, so all of them are visible at once, which is the point of running
     * them together. A lane reports counts when it has them and its note otherwise, and a lane
     * whose passes are all finished says so rather than sitting on its last number.
     *
     * Working lanes are listed first. The dashboard chip shows roughly the first forty-five
     * characters of this line and hides the rest behind a hover title, so segment order decides
     * what a reader can take in at a glance. Four settled lanes in front of the one number still
     * moving clipped the only live figure in the line.
     */
    private function groupBody(): string
    {
        $working = [];
        $finished = [];
        // The group's own tail leads the line, because when it is set every lane has closed and
        // it is the only thing running.
        $tail = $this->groupTailText();
        if ($tail !== '') {
            $working[] = $tail;
        }
        $walk = $this->changedFoldersSegment(true);
        if ($walk !== '') {
            $working[] = $walk;
        }
        foreach ($this->groupPhases as $phase) {
            $lane = $this->lanes[$phase->value];
            $label = $phase->laneLabel();
            if ($lane['closed']) {
                $finished[] = $label . ' done';
                continue;
            }
            $note = $phase === ScanPhase::mediaInfo() && $walk !== '' ? self::CHANGED_FOLDERS_WAIT : self::laneNote($lane);
            if ($lane['total'] > 0 && $phase->showsUnitCount()) {
                $segment = $label . ' ' . $this->count($lane['done']) . '/' . $this->count($lane['total']);
                $working[] = $note !== '' ? $segment . ' ' . $note : $segment;
                continue;
            }
            $working[] = $note !== '' ? $label . ' ' . $note : $label . ' working…';
        }

        return implode('; ', array_merge($working, $finished));
    }

    /**
     * Assembles a published line: what is happening, then how alive it is, then where in the
     * scan it is.
     *
     * The step counter goes last. Leading with it spent the chip's whole visible width on the two
     * things that never change during a phase before reaching the counts, and repeated the word
     * for the enrichment immediately before the lane that says what the enrichment is. The
     * counter is still there for anyone who hovers, and it no longer outranks the numbers.
     */
    private function compose(string $body, string $stepSuffix): string
    {
        $line = $body;
        $liveness = $this->livenessSuffix();
        if ($liveness !== '') {
            $line .= ' ' . $liveness;
        }

        return $stepSuffix === '' ? $line : $line . ', ' . $stepSuffix;
    }

    private function publish(): void
    {
        if ($this->phase === null) {
            return;
        }
        // A service's countable loop may finish before its uncounted tail does, such as a
        // stale sweep, a metadata merge or Lidarr artist resolution. Only endPhase() knows the
        // whole phase is over, so advance() may approach the boundary and never claim it. That
        // matters most for the final phase, whose arithmetic boundary is 100.
        $phaseEnd = $this->plan->endPercentOf($this->phase);
        $percent = $this->spendsByTime() ? $this->timePercent(false) : min(
            max($this->plan->startPercentOf($this->phase), $phaseEnd - 1),
            // `+ $within` makes a coarse unit's interior visible. The cap above is absolute, so
            // a fraction may approach the boundary and never claim it, however close to 1.0 it
            // gets.
            $this->plan->percentForUnits($this->phase, $this->done + $this->within, $this->total),
        );
        $this->listener->onScanProgress($this->phase, $percent, $this->message($this->phase), $this->checkedCount($this->phase));
        $this->beat();
    }

    /**
     * The walk's count of the files it has checked, which the run's results bar shows as "2,550
     * of 3,181 checked", so the walk's line leaves it out, or null for every other step, whose
     * count stays in its line because it is one step's work and not the files the run checked.
     */
    private function checkedCount(ScanPhase $phase): ?ProgressCount
    {
        if ($phase !== ScanPhase::reconcile() || $this->total <= 0) {
            return null;
        }

        return new ProgressCount('', min(max(0, $this->done), $this->total), $this->total, $phase->unit());
    }

    private function message(ScanPhase $phase): string
    {
        return $this->compose($this->body($phase), $this->stepSuffix($phase));
    }

    private function completionMessage(ScanPhase $phase): string
    {
        $body = $phase->label() . ' done';
        if ($this->total > 0 && $phase->showsUnitCount() && $this->checkedCount($phase) === null) {
            $body .= ' (' . $this->count($this->total) . ' ' . $phase->unit() . ')';
        }

        return $this->compose($body, $this->stepSuffix($phase));
    }

    /**
     * The step position, as in "step 2 of 4", when several phases run, so the line says where
     * in the scan the run is rather than only what is happening. It is empty on a single-phase
     * plan, where there is nowhere else to be.
     *
     * It is worded to match {@see groupStepSuffix()}, which cannot use a slash. See the
     * reasoning there.
     */
    private function stepSuffix(ScanPhase $phase): string
    {
        $position = $this->plan->positionOf($phase);
        $count = $this->plan->phaseCount();
        if ($count <= 1 || $position < 1) {
            return '';
        }

        return sprintf('step %d of %s', $position, CountFormatter::format($count));
    }

    private function body(ScanPhase $phase): string
    {
        // The walk runs at the end of media info, whose count is full by then.
        $walk = $this->changedFoldersSegment(false);
        if ($walk !== '') {
            return $walk;
        }
        $label = $phase->label();
        if ($this->checkedCount($phase) !== null) {
            // The results bar counts the walk's files, so the line says only what the walk does.
            return $this->detail !== '' ? $label . ', ' . $this->detail : $label;
        }
        if ($this->total > 0 && $phase->showsUnitCount()) {
            // The count reads as a position, "13,000 of 34,000", rather than as a total. One
            // phase is on screen here, so its label already names the unit when the unit is the
            // interesting part. Where the label does not name it, for titles and libraries, the
            // noun is worth the characters.
            $counts = $label . ' ' . $this->count($this->done) . ' of ' . $this->count($this->total);
            if (!str_ends_with(strtolower($label), $phase->unit())) {
                $counts .= ' ' . $phase->unit();
            }

            return $this->detail !== '' ? $counts . ', ' . $this->detail : $counts;
        }

        return $label . ': ' . ($this->detail !== '' ? $this->detail : 'working…');
    }

    /**
     * The elapsed time of the current step, appended once that step has gone quiet for longer
     * than {@see LIVENESS_AFTER_SECONDS}. The number changes on every emit, which is what makes
     * a phase with no counts visibly alive.
     */
    private function livenessSuffix(): string
    {
        $quietFor = $this->clock->now() - $this->lastChangeAt;
        if ($quietFor < self::LIVENESS_AFTER_SECONDS) {
            return '';
        }

        return '(still working, ' . $this->elapsed($this->clock->now() - $this->phaseStartedAt) . ')';
    }

    /** A time in whole words, to the minute past an hour, because seconds then change the line for nothing. */
    private function elapsed(float $seconds): string
    {
        $whole = max(0, (int) round($seconds));

        return DurationFormatter::words($whole < 3600 ? $whole : $whole - $whole % 60);
    }

    private function count(int $value): string
    {
        return CountFormatter::format($value);
    }
}
