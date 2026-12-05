<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\OrderMarks;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\WatchHistory\UnreadWatchAccount;

/**
 * One series in the Set Episode Order in Plex dialog, as Plex and its metadata service answered,
 * now or at an earlier open whose read still holds.
 */
final readonly class OrderPreview
{
    /**
     * @param list<ServerShow> $shows The series in each library, none when Plex did not answer.
     * @param string|null $orderId The order the wish means, '' for the library's, null for none.
     * @param string $problem Why the order cannot be set, or why there is nothing to show.
     * @param EpisodeOrderPlan|null $plan What the change does, null where no order is chosen.
     * @param OrderMarks|null $marks The watch marks on the series, null when they could not be read.
     * @param string $best The TMDB order with every file at its own number, where Plex does not offer it.
     * @param bool $groupsMissing Whether TMDB has orders of the series and Plex lists none.
     * @param int|null $readAt When Plex was asked about the series, as a Unix time, null when it did not answer.
     * @param bool $kept Whether the answer is a kept read of an earlier open rather than Plex's answer now.
     */
    public function __construct(
        public int $titleId,
        public string $name,
        public array $shows,
        public ?string $orderId,
        public string $problem,
        public ?EpisodeOrderPlan $plan,
        public ?OrderMarks $marks,
        public string $best = '',
        public bool $groupsMissing = false,
        public ?int $readAt = null,
        public bool $kept = false,
    ) {}

    /** Whether the read is older than {@see SettingsRegistry::EPISODE_ORDER_READ_STALE_SECONDS}, so the dialog marks it. */
    public function isStale(int $now): bool
    {
        return $this->readAt !== null && $now - $this->readAt > SettingsRegistry::EPISODE_ORDER_READ_STALE_SECONDS;
    }

    /** What the dialog counts its filters from and sends while the series' page is not shown. */
    public function summary(): KeptOrderSummary
    {
        return new KeptOrderSummary($this->wish(), $this->plan?->notRight() ?? 0, $this->mixes() + $this->moves(), $this->preservesWatchHistory(), !$this->canBeSet());
    }

    /** Whether Set Order has something to do. */
    public function canBeSet(): bool
    {
        return $this->problem === '' && $this->plan !== null && !$this->plan->isSame();
    }

    /**
     * Whether the change can move watch marks, so the dialog offers to save them first and put
     * back what moved: an episode changes season, a file's marks would mix with another's, or
     * the series is in a second library, where its marks sit on the wrong episodes until Plex
     * refreshes it there. An order that keeps every episode in its season leaves them alone.
     *
     * A kept read holds the watch marks as they were when it was read, and an account may have
     * watched an episode since, so it counts every file whose marks would move or mix if it had
     * one. The watch marks of a kept read never decide that history goes unsaved.
     */
    public function preservesWatchHistory(): bool
    {
        if (!$this->canBeSet() || $this->plan === null) {
            return false;
        }
        $mixes = $this->kept
            ? array_any($this->plan->all(), static fn(PlannedEpisode $episode): bool => $episode->mixes())
            : $this->mixes() > 0;

        return count($this->plan->shows) > 1 || $this->plan->movesSeason() || $mixes || $this->moves() > 0;
    }

    /** The value the dialog sends for the order it shows. */
    public function wish(): string
    {
        return match (true) {
            $this->orderId === null => '',
            $this->orderId === ''   => 'library',
            default                 => 'order:' . $this->orderId,
        };
    }

    /**
     * The orders to choose from, Library Default last.
     *
     * @return list<array{value: string, label: string, selected: bool}>
     */
    public function choices(): array
    {
        $choices = [];
        foreach ($this->shows === [] ? [] : $this->shows[0]->orders as $order) {
            $choices[] = ['value' => 'order:' . $order->id, 'label' => $order->name, 'selected' => $order->id === $this->orderId];
        }
        $choices[] = ['value' => 'library', 'label' => 'Library Default', 'selected' => $this->orderId === ''];

        return $choices;
    }

    /** @return list<string> the names of the libraries that hold it */
    public function libraries(): array
    {
        return array_map(static fn(ServerShow $show): string => $show->libraryName, $this->shows);
    }

    /** @return list<PlannedEpisode> the episodes of one library, none where no order is chosen */
    public function episodesOf(ServerShow $show): array
    {
        return $this->plan === null ? [] : $this->plan->of($show);
    }

    /**
     * How many episodes of each library every filter of the dialog shows, by the filter and then by
     * the library's remote id. The list shows one library at a time, chosen in the toolbar, so a
     * filter's count is that library's.
     *
     * @return array{'': array<string, int>, change: array<string, int>, wrong: array<string, int>, mix: array<string, int>}
     */
    public function filterCounts(): array
    {
        $counts = ['' => [], 'change' => [], 'wrong' => [], 'mix' => []];
        foreach ($this->plan->shows ?? [] as $show) {
            $episodes = $this->episodesOf($show);
            $counts[''][$show->remoteId] = count($episodes);
            $counts['change'][$show->remoteId] = count(array_filter($episodes, static fn(PlannedEpisode $episode): bool => $episode->changes()));
            $counts['wrong'][$show->remoteId] = count(array_filter($episodes, static fn(PlannedEpisode $episode): bool => $episode->result->notRight()));
            $counts['mix'][$show->remoteId] = count(array_filter($episodes, fn(PlannedEpisode $episode): bool => $this->markNote($episode) !== ''));
        }

        return $counts;
    }

    public function mixes(): int
    {
        return $this->plan === null || $this->marks === null ? 0 : $this->marks->mixes($this->plan);
    }

    /** How many files of other libraries have a mark that moves until Plex refreshes the series there. */
    public function moves(): int
    {
        return $this->plan === null ? 0 : count(array_filter(
            $this->plan->all(),
            fn(PlannedEpisode $episode): bool => $this->movesUntilRefresh($episode),
        ));
    }

    /**
     * The one line the list of several series gives a series in its Episodes column: how many files of every
     * library are not right afterward and of how many, else how many are not known, else that every
     * file is right. The badge holds the count and `of` the total beside it, empty when it says all.
     *
     * @return array{text: string, tone: BadgeTone, of: string}|null
     */
    public function episodesLine(): ?array
    {
        if ($this->plan === null) {
            return null;
        }
        if ($this->plan->isSame()) {
            return ['text' => 'No Change', 'tone' => BadgeTone::Neutral, 'of' => ''];
        }
        $total = count($this->plan->all());
        $of = 'of ' . CountFormatter::format($total);
        $notRight = $this->plan->notRight();
        if ($notRight > 0) {
            return ['text' => CountFormatter::format($notRight) . ' not right', 'tone' => BadgeTone::Danger, 'of' => $of];
        }
        $unknown = $this->plan->counts()[OrderResult::Unknown->value] ?? 0;
        if ($unknown > 0) {
            return ['text' => CountFormatter::format($unknown) . ' not known', 'tone' => BadgeTone::Neutral, 'of' => $of];
        }

        return ['text' => $total === 1 ? 'The file is right' : 'All ' . CountFormatter::format($total) . ' right', 'tone' => BadgeTone::Success, 'of' => ''];
    }

    /** @return list<array{text: string, tone: BadgeTone}> */
    public function badges(): array
    {
        if ($this->plan === null) {
            return [];
        }
        if ($this->plan->isSame()) {
            return [['text' => 'No Change', 'tone' => BadgeTone::Neutral]];
        }
        $counts = $this->plan->counts();
        $badges = [];
        foreach ([
            [OrderResult::StaysRight, 'stays right', 'stay right', BadgeTone::Neutral],
            [OrderResult::BecomesRight, 'becomes right', 'become right', BadgeTone::Success],
            [OrderResult::BecomesWrong, 'becomes wrong', 'become wrong', BadgeTone::Danger],
            [OrderResult::BecomesUnmatched, 'becomes unmatched', 'become unmatched', BadgeTone::Danger],
            [OrderResult::StaysWrong, 'stays wrong', 'stay wrong', BadgeTone::Warning],
            [OrderResult::StaysUnmatched, 'stays unmatched', 'stay unmatched', BadgeTone::Warning],
            [OrderResult::Unknown, 'is not known', 'are not known', BadgeTone::Neutral],
        ] as [$result, $one, $many, $tone]) {
            $count = $counts[$result->value] ?? 0;
            if ($count > 0) {
                $badges[] = ['text' => CountFormatter::withNoun($count, $one, $many), 'tone' => $tone];
            }
        }

        return $badges;
    }

    /** @return list<array{text: string, tone: BadgeTone}> */
    public function markBadges(): array
    {
        if ($this->plan === null || $this->plan->isSame()) {
            return [];
        }
        if ($this->marks === null) {
            return [['text' => 'Watch history not read', 'tone' => BadgeTone::Warning]];
        }
        $badges = [];
        if ($this->mixes() > 0) {
            $badges[] = ['text' => CountFormatter::withNoun($this->mixes(), 'watch mark would mix', 'watch marks would mix'), 'tone' => BadgeTone::Warning];
        }
        if ($this->moves() > 0) {
            $badges[] = ['text' => CountFormatter::withNoun($this->moves(), 'moves until the refresh', 'move until the refresh'), 'tone' => BadgeTone::Warning];
        }

        return $badges === [] ? [['text' => 'No watch marks mix', 'tone' => BadgeTone::Neutral]] : $badges;
    }

    /** The words of a result, with the tone of its badge. */
    public static function resultText(OrderResult $result): string
    {
        return match ($result) {
            OrderResult::StaysRight       => 'Stays right',
            OrderResult::BecomesRight     => 'Becomes right',
            OrderResult::BecomesWrong     => 'Becomes wrong',
            OrderResult::BecomesUnmatched => 'Becomes unmatched',
            OrderResult::StaysWrong       => 'Stays wrong',
            OrderResult::StaysUnmatched   => 'Stays unmatched',
            OrderResult::Unknown          => 'Not known',
        };
    }

    public static function resultTone(OrderResult $result): BadgeTone
    {
        return match ($result) {
            OrderResult::BecomesRight                                  => BadgeTone::Success,
            OrderResult::BecomesWrong, OrderResult::BecomesUnmatched   => BadgeTone::Danger,
            OrderResult::StaysWrong, OrderResult::StaysUnmatched       => BadgeTone::Warning,
            OrderResult::StaysRight, OrderResult::Unknown              => BadgeTone::Neutral,
        };
    }

    /** The accounts with a mark on a file, such as "Robin, Sam". */
    public function accountsOn(PlannedEpisode $episode): string
    {
        return $this->marks === null ? '' : implode(', ', array_map(
            fn(int|string $id): string => $this->marks->names[$id] ?? '',
            array_keys($this->marks->on($episode->now->remoteId)),
        ));
    }

    /** What the change does to a file's marks in one line, '' where they stay. */
    public function markNote(PlannedEpisode $episode): string
    {
        return implode('. ', $this->markNotes($episode));
    }

    /**
     * What the change does to a file's marks, each as a short badge of the Watch History column,
     * such as "Joins the mark of S01E14". None where they stay.
     *
     * @return list<string>
     */
    public function markNotes(PlannedEpisode $episode): array
    {
        if ($this->marks === null || $this->plan === null) {
            return [];
        }
        if ($this->movesUntilRefresh($episode)) {
            $to = $this->holderOf($episode);

            return ['Moves ' . ($to === '' ? '' : 'to ' . $to . ' ') . 'until the refresh'];
        }
        if (!$this->marks->mixOn($episode)) {
            return [];
        }
        $own = $episode->now->remoteId;
        $joining = array_values(array_filter($episode->origins, fn(string $id): bool => $id !== $own && $this->marks->on($id) !== []));
        $notes = [];
        if (!in_array($own, $episode->origins, true) && $this->marks->on($own) !== []) {
            $to = array_find($this->plan->all(), static fn(PlannedEpisode $other): bool => in_array($own, $other->origins, true));
            $notes[] = $to === null ? 'Moves to another file' : 'Moves to ' . $to->now->code();
        }
        if ($joining !== []) {
            $codes = array_map(fn(string $id): string => $this->codeOf($id), $joining);
            $notes[] = 'Joins the ' . CountFormatter::noun(count($codes), 'mark', 'marks') . ' of ' . ListWords::joined($codes);
        }

        return $notes;
    }

    /** @return list<string> the accounts whose marks cannot be put back */
    public function unread(): array
    {
        return $this->marks === null ? [] : array_map(static fn(UnreadWatchAccount $account): string => $account->name, $this->marks->unread);
    }

    /** Whether the file is in another library than the one the order is set through, and has a mark Plex moves until it refreshes there. */
    private function movesUntilRefresh(PlannedEpisode $episode): bool
    {
        if ($this->plan === null || $this->marks === null || count($this->plan->shows) < 2 || !$episode->now->matched() || !$episode->changes()) {
            return false;
        }
        $first = array_any($this->plan->of(), static fn(PlannedEpisode $of): bool => $of->now->remoteId === $episode->now->remoteId);

        return !$first && $this->marks->on($episode->now->remoteId) !== [];
    }

    /** The number of the file that shows the episode this one becomes, in its own library. */
    private function holderOf(PlannedEpisode $episode): string
    {
        $guid = $episode->then->guid ?? '';
        foreach ($this->plan->episodes ?? [] as $library) {
            if (array_any($library, static fn(PlannedEpisode $of): bool => $of->now->remoteId === $episode->now->remoteId)) {
                return array_find($library, static fn(PlannedEpisode $of): bool => $of->now->guid === $guid)?->now->code() ?? '';
            }
        }

        return '';
    }

    private function codeOf(string $remoteId): string
    {
        return array_find($this->plan === null ? [] : $this->plan->all(), static fn(PlannedEpisode $of): bool => $of->now->remoteId === $remoteId)?->now->code() ?? '';
    }
}
