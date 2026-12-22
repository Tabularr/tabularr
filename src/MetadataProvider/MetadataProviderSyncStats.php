<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;

/**
 * What one metadata provider pass did, accumulated as it runs.
 *
 * `$writtenTitleIds` are the titles whose provider row was written, which the scan's final merge
 * covers, and `changed()` counts those whose stored data differs from what the row held. `$endedBy` and `$endMessage` say why a pass stopped early, and `$skipped` why it did
 * not start.
 */
final class MetadataProviderSyncStats
{
    public int $titles = 0;

    public int $fetched = 0;

    public int $failed = 0;

    /** Records refused as another work than the title the media manager names. */
    public int $refused = 0;

    public int $unchanged = 0;

    public int $withoutId = 0;

    /** Requests the pass sent, a change feed's every page and each conversion counted. */
    public int $requests = 0;

    /** Titles the matcher searched for, and what came of them. */
    public int $searched = 0;

    public int $accepted = 0;

    public int $review = 0;

    public int $notFound = 0;

    /** Titles without an id whose media manager or media server has not answered yet. */
    public int $waiting = 0;

    /** Titles a person marked as not on the provider, which are not searched. */
    public int $notOnProvider = 0;

    /** Series whose seasons and episodes were written, fell to Aired, or failed. */
    public int $episodeTitles = 0;

    public int $episodeFellBack = 0;

    public int $episodeFailed = 0;

    /** Days of change feed a refresh read, and the held titles they named. */
    public int $feedDays = 0;

    public int $feedTitles = 0;

    /**
     * Titles a refresh asked whether they changed on the days the provider could not list in full,
     * each title once however many windows it was asked over, and the titles it refetched for those
     * days: the asked ones that changed or gave no answer, and every title of a kind the provider
     * asks none of, such as TMDB's movies or any title of a provider that keeps no change list per
     * title, which counts only among the refetched.
     */
    public int $unlistedDayChecks = 0;

    public int $unlistedDayTitles = 0;

    /** Titles a refresh refetched because their data passed the age limit or a gap in the feed. */
    public int $staleTitles = 0;

    /** Titles a refresh refetched ahead of the age limit, the day's slice of the oldest. */
    public int $agedTitles = 0;

    /** Titles a refresh refetched because they were asked in another language or country. */
    public int $askedOtherwise = 0;

    /** Titles a refresh refetched in the day's slice of those fetched before Tabularr kept new facts. */
    public int $factTitles = 0;

    /** Fetches of a title the pass had already fetched, because a source moved its anchor after. */
    public int $refetched = 0;

    /** Titles that took a new anchor naming the record they hold, which costs no request. */
    public int $reanchored = 0;

    /** @var array<int, true> */
    private array $seen = [];

    /** @var array<int, true> */
    private array $written = [];

    /** @var array<int, true> */
    private array $changed = [];

    /**
     * The titles whose fetch failed and were written as such, which may have lost their data.
     *
     * @var array<int, true>
     */
    private array $failedWrites = [];

    /**
     * The folder and the reason of the first titles the pass could not look up, which its one
     * warning names.
     *
     * @var list<array{path: string, reason: MetadataProviderFailure}>
     */
    private array $firstFailures = [];

    /** How many failed titles the pass's warning names before it counts the rest. */
    public const int FAILURES_NAMED = 5;

    public ?MetadataProviderFailure $endedBy = null;

    public string $endMessage = '';

    public string $skipped = '';

    /** Counts a title the pass works, once however many rounds work it. */
    public function noteTitle(int $titleId): void
    {
        if (!isset($this->seen[$titleId])) {
            $this->seen[$titleId] = true;
            $this->titles++;
        }
    }

    /** Whether a round of the pass worked the title. */
    public function worked(int $titleId): bool
    {
        return isset($this->seen[$titleId]);
    }

    /** Counts a title the pass could not look up, and keeps it for the warning when it is among the first. */
    public function noteFailure(string $titlePath, MetadataProviderFailure $reason): void
    {
        $this->failed++;
        if (count($this->firstFailures) < self::FAILURES_NAMED) {
            $this->firstFailures[] = ['path' => $titlePath, 'reason' => $reason];
        }
    }

    /**
     * The one warning a pass writes about the titles it could not look up, which names the first
     * few with their reasons and counts the rest, or '' when every title was looked up.
     */
    public function failureWarning(string $label): string
    {
        if ($this->failed === 0) {
            return '';
        }
        $named = array_map(static fn(array $failure): string => '"' . $failure['path'] . '" (' . $failure['reason']->shortReason() . ')', $this->firstFailures);
        $rest = $this->failed - count($named);
        if ($rest > 0) {
            $named[] = CountFormatter::format($rest) . ' more';
        }
        $list = count($named) < 3 ? implode(' and ', $named) : implode(', ', array_slice($named, 0, -1)) . ', and ' . $named[count($named) - 1];

        return sprintf(
            '%s could not look up %s in this pass: %s. The task log names each title with the ID that was asked and whether a later scan asks for it again.',
            $label,
            CountFormatter::withNoun($this->failed, 'title', 'titles'),
            $list,
        );
    }

    /** @param list<int> $titleIds */
    public function noteWritten(array $titleIds): void
    {
        foreach ($titleIds as $titleId) {
            $this->written[$titleId] = true;
        }
    }

    /**
     * Notes titles whose stored answer, seasons or episodes changed in this pass.
     *
     * @param list<int> $titleIds
     */
    public function noteChanged(array $titleIds): void
    {
        foreach ($titleIds as $titleId) {
            $this->changed[$titleId] = true;
        }
    }

    /**
     * The titles the pass got an answer for, each once. A last round asks a title again when
     * another source corrected it, so the answers, `fetched` and `unchanged`, can outnumber the
     * titles that could have one, which are the titles less those without an ID, those that
     * failed, and those refused as another work.
     */
    public static function checkedTitles(int $titles, int $fetched, int $unchanged, int $withoutId, int $failed, int $refused): int
    {
        return max(0, min($fetched + $unchanged, $titles - $withoutId - $failed - $refused));
    }

    /** The titles whose stored data changed, so a refetch that got the same answer is not counted. */
    public function changed(): int
    {
        return count($this->changed);
    }

    /** @return list<int> The titles whose stored data changed, which a scan announces. */
    public function changedTitleIds(): array
    {
        return array_keys($this->changed);
    }

    /** @return list<int> */
    public function failedTitleIds(): array
    {
        return array_keys($this->failedWrites);
    }

    /** @param list<int> $titleIds */
    public function noteFailedWrites(array $titleIds): void
    {
        foreach ($titleIds as $titleId) {
            $this->failedWrites[$titleId] = true;
        }
    }

    /** @return list<int> */
    public function writtenTitleIds(): array
    {
        return array_keys($this->written);
    }

    /**
     * Every count and every set of titles, which a scan's provider lane saves when it ends its
     * process to wait, so the lane that starts again hands the final merge the same counts and
     * titles one long lane would.
     *
     * @return array{counts: array<string, int>, seen: list<int>, written: list<int>, changed: list<int>, failedWrites: list<int>, firstFailures: list<array{path: string, reason: string}>, endedBy: ?string, endMessage: string, skipped: string}
     */
    public function toSaved(): array
    {
        return [
            'counts' => [
                'titles' => $this->titles, 'fetched' => $this->fetched, 'failed' => $this->failed,
                'refused' => $this->refused, 'unchanged' => $this->unchanged, 'withoutId' => $this->withoutId,
                'requests' => $this->requests, 'searched' => $this->searched, 'accepted' => $this->accepted,
                'review' => $this->review, 'notFound' => $this->notFound, 'waiting' => $this->waiting,
                'notOnProvider' => $this->notOnProvider, 'episodeTitles' => $this->episodeTitles,
                'episodeFellBack' => $this->episodeFellBack, 'episodeFailed' => $this->episodeFailed,
                'feedDays' => $this->feedDays, 'feedTitles' => $this->feedTitles, 'staleTitles' => $this->staleTitles,
                'agedTitles' => $this->agedTitles, 'askedOtherwise' => $this->askedOtherwise,
                'factTitles' => $this->factTitles, 'refetched' => $this->refetched, 'reanchored' => $this->reanchored,
                'unlistedDayChecks' => $this->unlistedDayChecks, 'unlistedDayTitles' => $this->unlistedDayTitles,
            ],
            'seen' => array_keys($this->seen),
            'written' => array_keys($this->written),
            'changed' => array_keys($this->changed),
            'failedWrites' => array_keys($this->failedWrites),
            'firstFailures' => array_map(
                static fn(array $failure): array => ['path' => $failure['path'], 'reason' => $failure['reason']->name],
                $this->firstFailures,
            ),
            'endedBy' => $this->endedBy?->name,
            'endMessage' => $this->endMessage,
            'skipped' => $this->skipped,
        ];
    }

    /**
     * The stats {@see toSaved()} saved.
     *
     * @param array<array-key, mixed> $saved
     */
    public static function fromSaved(array $saved): self
    {
        $stats = new self();
        $counts = is_array($saved['counts'] ?? null) ? $saved['counts'] : [];
        $count = static fn(string $key): int => max(0, Cast::toInt($counts[$key] ?? 0));
        $stats->titles = $count('titles');
        $stats->fetched = $count('fetched');
        $stats->failed = $count('failed');
        $stats->refused = $count('refused');
        $stats->unchanged = $count('unchanged');
        $stats->withoutId = $count('withoutId');
        $stats->requests = $count('requests');
        $stats->searched = $count('searched');
        $stats->accepted = $count('accepted');
        $stats->review = $count('review');
        $stats->notFound = $count('notFound');
        $stats->waiting = $count('waiting');
        $stats->notOnProvider = $count('notOnProvider');
        $stats->episodeTitles = $count('episodeTitles');
        $stats->episodeFellBack = $count('episodeFellBack');
        $stats->episodeFailed = $count('episodeFailed');
        $stats->feedDays = $count('feedDays');
        $stats->feedTitles = $count('feedTitles');
        $stats->staleTitles = $count('staleTitles');
        $stats->agedTitles = $count('agedTitles');
        $stats->askedOtherwise = $count('askedOtherwise');
        $stats->factTitles = $count('factTitles');
        $stats->unlistedDayChecks = $count('unlistedDayChecks');
        $stats->unlistedDayTitles = $count('unlistedDayTitles');
        $stats->refetched = $count('refetched');
        $stats->reanchored = $count('reanchored');
        $stats->seen = array_fill_keys(Cast::toPositiveIntList($saved['seen'] ?? []), true);
        $stats->written = array_fill_keys(Cast::toPositiveIntList($saved['written'] ?? []), true);
        $stats->changed = array_fill_keys(Cast::toPositiveIntList($saved['changed'] ?? []), true);
        $stats->failedWrites = array_fill_keys(Cast::toPositiveIntList($saved['failedWrites'] ?? []), true);
        $failures = is_array($saved['firstFailures'] ?? null) ? $saved['firstFailures'] : [];
        foreach ($failures as $failure) {
            $reason = is_array($failure) ? MetadataProviderFailure::named(Cast::toString($failure['reason'] ?? '')) : null;
            if ($reason !== null && count($stats->firstFailures) < self::FAILURES_NAMED) {
                $stats->firstFailures[] = ['path' => Cast::toString($failure['path'] ?? ''), 'reason' => $reason];
            }
        }
        $stats->endedBy = MetadataProviderFailure::named(Cast::toString($saved['endedBy'] ?? ''));
        $stats->endMessage = Cast::toString($saved['endMessage'] ?? '');
        $stats->skipped = Cast::toString($saved['skipped'] ?? '');

        return $stats;
    }

    /** The one-line summary the job log keeps. */
    public function summary(string $label): string
    {
        if ($this->skipped !== '') {
            return $label . ' skipped: ' . $this->skipped;
        }
        $line = sprintf(
            '%s: %s, %d fetched, %d unchanged, %d without an ID, %d failed, %d refused as another work, %s.',
            $label,
            CountFormatter::withNoun($this->titles, 'title', 'titles'),
            $this->fetched,
            $this->unchanged,
            $this->withoutId,
            $this->failed,
            $this->refused,
            CountFormatter::withNoun($this->requests, 'request', 'requests'),
        );

        if ($this->searched + $this->waiting + $this->notOnProvider > 0) {
            $line .= sprintf(
                ' Matcher: %d searched, %d accepted, %d to review, %d not found, %d waiting for a source, %d not on the provider.',
                $this->searched,
                $this->accepted,
                $this->review,
                $this->notFound,
                $this->waiting,
                $this->notOnProvider,
            );
        }

        if ($this->refetched + $this->reanchored > 0) {
            $line .= sprintf(
                ' Moved anchors: %d fetched again, %d took a source naming the same record.',
                $this->refetched,
                $this->reanchored,
            );
        }

        if ($this->episodeTitles + $this->episodeFailed > 0) {
            $line .= sprintf(
                NameMark::fromStars(' Episodes: %d series, %d in *Aired* for want of their order, %d failed.'),
                $this->episodeTitles,
                $this->episodeFellBack,
                $this->episodeFailed,
            );
        }

        if ($this->feedDays > 0) {
            $line .= sprintf(
                ' Refresh: %s naming %s, %d past the age limit or a feed gap, %d ahead of the age limit, %d asked in another language or country, %d fetched again for the facts Tabularr started keeping.',
                CountFormatter::withNoun($this->feedDays, 'feed day', 'feed days'),
                CountFormatter::withNoun($this->feedTitles, 'title', 'titles'),
                $this->staleTitles,
                $this->agedTitles,
                $this->askedOtherwise,
                $this->factTitles,
            );
        }
        if ($this->unlistedDayTitles > 0 || $this->unlistedDayChecks > 0) {
            $line .= $this->unlistedDayChecks > 0
                ? sprintf(' Days too long to list: %s asked whether they changed, and %s fetched again.', CountFormatter::withNoun($this->unlistedDayChecks, 'title', 'titles'), CountFormatter::withNoun($this->unlistedDayTitles, 'title', 'titles'))
                : sprintf(' Days too long to list: %s fetched again.', CountFormatter::withNoun($this->unlistedDayTitles, 'title', 'titles'));
        }

        return $this->endedBy === null ? $line : $line . ' The pass ended early: ' . $this->endMessage;
    }
}
