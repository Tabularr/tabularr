<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlan;
use App\MediaServer\EpisodeOrders\KeptOrderSummary;
use App\MediaServer\EpisodeOrders\OrderResult;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShownAs;
use App\MediaServer\EpisodeOrders\ShowOrder;

/**
 * One series in the Set Episode Order dialog, as its media server and the metadata service answered,
 * now or at an earlier open whose read still holds.
 *
 * The dialog reads no account's watch history, because a server with dozens of accounts takes a
 * request for each, so what it says of watch marks comes from the plan alone: the files whose marks
 * would mix or move if an account had watched them. Set Order reads the history of the series it
 * saves.
 */
final readonly class OrderPreview
{
    /**
     * What Order Now says under an order Plex marks Deprecated, which Plex still offers but gets no
     * new data for, in the words the In Plex column of a season table uses.
     */
    public const string DEPRECATED_NOTE = EpisodeOrderLine::NOT_UPDATED;

    /**
     * @param list<ServerShow> $shows The series in each library, none when Plex did not answer.
     * @param string|null $orderId The order the wish means, '' for the library's, null for none.
     * @param string $problem Why the order cannot be set, or why there is nothing to show.
     * @param EpisodeOrderPlan|null $plan What the change does, null where no order is chosen.
     * @param string $best The TMDB order with every file at its own number, where Plex does not offer it.
     * @param bool $groupsMissing Whether TMDB has orders of the series and Plex lists none.
     * @param int|null $readAt When Plex was asked about the series, as a Unix time, null when it did not answer.
     * @param bool $kept Whether the answer is a kept read of an earlier open rather than Plex's answer now.
     * @param string $server The type of the media server the series is read from, such as Plex or Jellyfin, which the dialog names.
     * @param bool $goesOn Whether a provider says the series goes on, so new episodes still come, which says whether an order
     *                     Plex gets no new data for costs the series anything.
     */
    public function __construct(
        public int $titleId,
        public string $name,
        public array $shows,
        public ?string $orderId,
        public string $problem,
        public ?EpisodeOrderPlan $plan,
        public string $best = '',
        public bool $groupsMissing = false,
        public ?int $readAt = null,
        public bool $kept = false,
        public string $server = 'Plex',
        public bool $goesOn = false,
    ) {}

    /**
     * What the order chosen costs the series where Plex marks it Deprecated and the series has not
     * ended: Plex gets no new data from TVDB, so new episodes do not reach Plex in that order. '' for
     * every other order and for a series that ended.
     */
    public function deprecatedCost(DateFormatter $dates): string
    {
        $show = $this->shows[0] ?? null;

        return $show !== null && $this->goesOn && $this->orderId !== null && $show->noLongerUpdated($this->orderId)
            ? EpisodeOrderLine::tvdbContinuingCost($dates)
            : '';
    }

    /** Whether the read is older than {@see SettingsRegistry::EPISODE_ORDER_READ_STALE_SECONDS}, so the dialog marks it. */
    public function isStale(int $now): bool
    {
        return $this->readAt !== null && $now - $this->readAt > SettingsRegistry::EPISODE_ORDER_READ_STALE_SECONDS;
    }

    /** What the dialog counts its filters from and sends while the series' page is not shown. */
    public function summary(): KeptOrderSummary
    {
        return new KeptOrderSummary($this->wish(), $this->plan?->notRight() ?? 0, $this->marksCanMove(), $this->preservesWatchHistory(), !$this->canBeSet());
    }

    /** Whether Set Order has something to do. */
    public function canBeSet(): bool
    {
        return $this->problem === '' && $this->plan !== null && !$this->plan->isSame();
    }

    /**
     * Whether the change can move watch marks, so the dialog offers to save them first and put
     * back what moved: an episode changes season, a file's marks would mix with another's if an
     * account had watched it, or the series is in a second library, where its marks sit on the wrong
     * episodes until Plex refreshes it there. An order that keeps every episode in its season leaves
     * them alone, which is why Pin to TVDB, which moves no episode, saves nothing for a series in one
     * library. It is decided from the plan alone, so no account is read for it.
     */
    public function preservesWatchHistory(): bool
    {
        if (!$this->canBeSet() || $this->plan === null) {
            return false;
        }

        return count($this->plan->shows) > 1 || $this->plan->movesSeason() || $this->mixes() > 0;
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
     * The orders to choose from, Library Default last on a server that has a library order. Jellyfin
     * and Emby list their Aired order under the empty ID, which on Plex is Library Default, so there
     * Aired stands in its place. Each order has the name the server lists it by, so an order Plex
     * marks Deprecated says so as it does in Plex.
     *
     * @return list<array{value: string, label: string, selected: bool}>
     */
    public function choices(): array
    {
        $choices = [];
        foreach ($this->shows === [] ? [] : $this->shows[0]->orders as $order) {
            // Jellyfin and Emby list Aired under the empty ID, which a wish names as the library's order.
            $choices[] = ['value' => $order->id === '' ? 'library' : 'order:' . $order->id, 'label' => $order->name, 'selected' => $order->id === $this->orderId];
        }
        if (!$this->listsUnset()) {
            $choices[] = ['value' => 'library', 'label' => 'Library Default', 'selected' => $this->orderId === ''];
        }

        return $choices;
    }

    /**
     * The options of the New Order list, which a combobox draws: the orders to choose from, after
     * Choose… while the series has no order Tabularr knows. The order that fixes the files the
     * server shows as the wrong episode carries its tag, as Closest does on an Episode Matching card.
     *
     * The card reads the orders the server lists from its last sync, so where this answer of the
     * server does not list that order, it is added under its name, and the dialog reads it when chosen.
     *
     * @param string $fixes The value of the order that fixes them, '' for none.
     * @param string $fixesName The name of that order, which an order the answer does not list is shown by.
     * @return list<array{value: string, label: string, badge?: string, badgeTone?: string}>
     */
    public function comboOptions(string $fixes = '', string $fixesName = ''): array
    {
        $options = $this->orderId === null ? [['value' => '', 'label' => 'Choose…']] : [];
        $tagged = false;
        foreach ($this->choices() as $choice) {
            $fixing = $fixes !== '' && $choice['value'] === $fixes;
            $tagged = $tagged || $fixing;
            $options[] = $fixing
                ? ['value' => $choice['value'], 'label' => $choice['label'], 'badge' => EpisodeOrderFix::TAG, 'badgeTone' => 'success']
                : ['value' => $choice['value'], 'label' => $choice['label']];
        }
        if ($fixes !== '' && !$tagged && $fixesName !== '') {
            $options[] = ['value' => $fixes, 'label' => $fixesName, 'badge' => EpisodeOrderFix::TAG, 'badgeTone' => 'success'];
        }

        return $options;
    }

    /** The option the New Order list opens on: the series' order, or the first option when no option is its order. */
    public function comboValue(): string
    {
        foreach ($this->choices() as $choice) {
            if ($choice['selected']) {
                return $choice['value'];
            }
        }

        return $this->comboOptions()[0]['value'] ?? '';
    }

    /** Whether the server lists an order of its own under the empty ID, as Jellyfin and Emby list Aired. */
    private function listsUnset(): bool
    {
        return $this->shows !== [] && $this->shows[0]->unsetOrder() !== null;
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
     * How many episodes the strip over the list says the series has in one library. A server whose
     * episodes take their numbers from their files, Jellyfin and Emby, counts on its series item the
     * episodes of every folder it matched to the same show, so there the count is the episodes the
     * dialog read of the series' own files, as the list shows them. A Plex series holds only its own
     * episodes, so its figure stands, as it does where the dialog has read no episodes yet.
     */
    public function episodeCount(ServerShow $show): int
    {
        return $show->numbersByFile && $this->plan !== null ? count($this->episodesOf($show)) : $show->episodes;
    }

    /**
     * How many episodes of each library every filter of the dialog shows, by the filter and then by
     * the library's remote id. The list shows one library at a time, chosen in the toolbar, so a
     * filter's count is that library's. `shown` counts the files the server shows as the wrong
     * episode or as none in the order it shows the series in now, which the list on that order
     * filters by.
     *
     * @return array{'': array<string, int>, change: array<string, int>, wrong: array<string, int>, mix: array<string, int>, shown: array<string, int>}
     */
    public function filterCounts(): array
    {
        $counts = ['' => [], 'change' => [], 'wrong' => [], 'mix' => [], 'shown' => []];
        foreach ($this->plan->shows ?? [] as $show) {
            $episodes = $this->episodesOf($show);
            $counts[''][$show->remoteId] = count($episodes);
            $counts['change'][$show->remoteId] = count(array_filter($episodes, static fn(PlannedEpisode $episode): bool => $episode->changes()));
            $counts['wrong'][$show->remoteId] = count(array_filter($episodes, static fn(PlannedEpisode $episode): bool => $episode->result->notRight()));
            $counts['mix'][$show->remoteId] = count(array_filter($episodes, $this->marksCanMoveOn(...)));
            $counts['shown'][$show->remoteId] = count(array_filter($episodes, self::shownWrong(...)));
        }

        return $counts;
    }

    /**
     * Whether the dialog shows the order the server shows the series in now, which Set Order has
     * nothing to do on, so the list says what the server shows of each file rather than what a
     * change would do.
     */
    public function showsOrderNow(): bool
    {
        return $this->problem === '' && $this->plan !== null && $this->plan->isSame();
    }

    /** Whether the server shows the file as another episode than the one it holds, or as no episode, now. */
    public static function shownWrong(PlannedEpisode $episode): bool
    {
        return $episode->shownNow === ShownAs::Another || $episode->shownNow === ShownAs::Unmatched;
    }

    /**
     * How many files the server shows as the wrong episode or as none now, each file once by its
     * path, as an Episode Matching card counts them. Two libraries over one folder list the same
     * file twice, and an episode the server names no file of counts by its own id.
     */
    public function shownWrongCount(): int
    {
        return $this->plan?->files(self::shownWrong(...)) ?? 0;
    }

    /** What the Shown As column says of what the server shows of a file now. */
    public static function shownText(ShownAs $shown): string
    {
        return match ($shown) {
            ShownAs::Right     => 'Right episode',
            ShownAs::Another   => 'Wrong episode',
            ShownAs::Unmatched => 'No episode',
            ShownAs::Unknown   => 'Not known',
        };
    }

    /**
     * How many files would have their watch marks mix with another file's, or move to another file,
     * if an account had watched them, leaving out the files {@see moves()} counts.
     */
    public function mixes(): int
    {
        return $this->plan?->files(fn(PlannedEpisode $episode): bool => $episode->mixes() && !$this->movesUntilRefresh($episode)) ?? 0;
    }

    /** How many files of other libraries would have a mark that moves until Plex refreshes the series there, if an account had watched them. */
    public function moves(): int
    {
        return $this->plan?->files($this->movesUntilRefresh(...)) ?? 0;
    }

    /** How many files would mix or move their watch marks if an account had watched them, which the Watch History Mixes filter shows. */
    public function marksCanMove(): int
    {
        return $this->plan?->files($this->marksCanMoveOn(...)) ?? 0;
    }

    /**
     * Whether Emby is asked to show the series in its Absolute order while the files carry more
     * than one season. Emby keeps a watched mark on the episode number, so the files of a later
     * season take season one's numbers and their marks, and Emby hides them as duplicates. Setting
     * Aired again brings them back (lab, 2026-12-07).
     */
    public function absoluteMovesMarks(): bool
    {
        $show = $this->shows[0] ?? null;
        if ($this->server !== 'Emby' || $this->plan === null || $show === null) {
            return false;
        }
        $order = array_find($show->orders, fn(ShowOrder $one): bool => $one->id === $this->orderId);
        $seasons = array_unique(array_map(static fn(PlannedEpisode $episode): int => $episode->now->season, array_filter($this->plan->all(), static fn(PlannedEpisode $episode): bool => $episode->now->season > 0)));

        return $order?->tvdb === 'absolute' && count($seasons) > 1;
    }

    /**
     * The sentence that says how many files Tabularr cannot tell the place of in the order chosen and
     * why, which the dialog shows over the list, '' for none and for the order the server shows the
     * series in now. See {@see EpisodeOrderPlan::unlistedText()}.
     */
    public function unlistedText(): string
    {
        return $this->plan === null || $this->plan->isSame() ? '' : $this->plan->unlistedText();
    }

    /** Whether the file's watch marks would mix or move if an account had watched it. */
    public function marksCanMoveOn(PlannedEpisode $episode): bool
    {
        return $episode->mixes() || $this->movesUntilRefresh($episode);
    }

    /**
     * The one chip the list of several series gives a series in its Episodes column: how many files of
     * every library are not right afterward and of how many, else how many are not known, else that
     * every file is right. The chip holds the whole count, so nothing stands beside it.
     *
     * @return array{text: string, tone: BadgeTone}|null
     */
    public function episodesLine(): ?array
    {
        if ($this->plan === null) {
            return null;
        }
        if ($this->plan->isSame()) {
            return ['text' => 'No Change', 'tone' => BadgeTone::Neutral];
        }
        $total = $this->plan->files();
        $of = ' of ' . CountFormatter::format($total);
        $notRight = $this->plan->notRight();
        if ($notRight > 0) {
            return ['text' => CountFormatter::format($notRight) . $of . ' not right', 'tone' => BadgeTone::Danger];
        }
        $unknown = $this->plan->files(static fn(PlannedEpisode $episode): bool => $episode->result === OrderResult::Unknown);
        if ($unknown > 0) {
            return ['text' => CountFormatter::format($unknown) . $of . ' not known', 'tone' => BadgeTone::Neutral];
        }

        return ['text' => $total === 1 ? 'The file is right' : 'All ' . CountFormatter::format($total) . ' right', 'tone' => BadgeTone::Success];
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
        $badges = [];
        foreach ($this->plan->countsByLibrary() as $library => $counts) {
            $in = $library === '' ? '' : ' in ' . $library;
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
                    $badges[] = ['text' => CountFormatter::withNoun($count, $one, $many) . $in, 'tone' => $tone];
                }
            }
        }

        return $badges;
    }

    /**
     * What the change can do to watch marks, counted from the plan, because the dialog reads no
     * account's history: each badge says that the marks of its files mix or move only if an account
     * watched them.
     *
     * @return list<array{text: string, tone: BadgeTone}>
     */
    public function markBadges(): array
    {
        if ($this->plan === null || $this->plan->isSame()) {
            return [];
        }
        $badges = [];
        if ($this->mixes() > 0) {
            $badges[] = ['text' => CountFormatter::withNoun($this->mixes(), 'file would mix its watch marks if an account watched it', 'files would mix their watch marks if an account watched them'), 'tone' => BadgeTone::Warning];
        }
        if ($this->moves() > 0) {
            $badges[] = ['text' => CountFormatter::withNoun($this->moves(), 'file would move its watch marks until the refresh if an account watched it', 'files would move their watch marks until the refresh if an account watched them'), 'tone' => BadgeTone::Warning];
        }

        return $badges === [] ? [['text' => 'No watch marks can move', 'tone' => BadgeTone::Neutral]] : $badges;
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

    /** Whether the file is in another library than the one the order is set through, and a mark on it would move until Plex refreshes the series there. */
    private function movesUntilRefresh(PlannedEpisode $episode): bool
    {
        if ($this->plan === null || count($this->plan->shows) < 2 || !$episode->now->matched() || !$episode->changes()) {
            return false;
        }

        return !array_any($this->plan->of(), static fn(PlannedEpisode $of): bool => $of->now->remoteId === $episode->now->remoteId);
    }
}
