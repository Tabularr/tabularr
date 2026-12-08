<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;

/**
 * Waits until a media server shows a series in its new order.
 *
 * The server fetches the episodes by itself after a change. Plex lists that work under its
 * activities until it is done, so a server that says what it updates is asked every half second, and
 * an update of this series holds the wait, which reads the episodes only once that update is done.
 * Two equal reads half a second apart in which each episode that was to change did end the wait.
 * While the server updates only other items, this series' update may wait behind them, so the wait
 * reads the episodes three seconds apart, as it does on a server that cannot say. When the time is
 * up, what the server shows is reported as it is. The time is read from a monotonic clock, so the
 * seconds a server takes to answer count toward it as the pauses do, because a server that answers
 * slowly would otherwise hold a series for many times the cap.
 */
class OrderSettler
{
    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    private readonly MonotonicClock $clock;

    /**
     * @param (\Closure(int): void)|null $sleep Waits that many milliseconds.
     * @param MonotonicClock|null $clock The clock the wait is measured on, which a test that passes its
     *        own sleep moves with it.
     */
    public function __construct(
        private readonly ResultHandler $resultHandler,
        ?\Closure $sleep = null,
        ?MonotonicClock $clock = null,
    ) {
        $this->sleep = $sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
        $this->clock = $clock ?? new SystemMonotonicClock();
    }

    /**
     * @param list<PlannedEpisode> $planned
     * @return Result<int> how many files are shown otherwise than the order lists them
     */
    public function wait(OrderServer $server, ServerShow $show, array $planned): Result
    {
        $byId = array_column(array_map(static fn(PlannedEpisode $episode): array => [$episode->now->remoteId, $episode], $planned), 1, 0);
        $limit = SettingsRegistry::EPISODE_ORDER_SETTLE_MAX_SECONDS;
        $started = $this->clock->now();
        $before = null;
        $logged = [];
        $pause = SettingsRegistry::EPISODE_ORDER_SETTLE_ACTIVITY_POLL_MS;
        while (true) {
            ($this->sleep)($pause);
            $updating = $server->orders->updating($server->connection, $server->baseUrl, $show);
            $waited = $this->clock->now() - $started;
            $activities = $updating->isSuccess() ? $updating->getValue() : null;
            $own = array_values(array_filter($activities ?? [], static fn(ServerActivity $activity): bool => $activity->ofShow));
            $logged = $this->logHeld($server, $show, $own, $logged);
            if ($own !== [] && $waited < $limit) {
                $pause = SettingsRegistry::EPISODE_ORDER_SETTLE_ACTIVITY_POLL_MS;
                continue;
            }
            $read = $this->read($server, $show, $byId);
            if ($read->isFailure()) {
                return $read;
            }
            [$differing, $waiting, $guids] = $read->getValue();
            $stable = $guids === $before;
            $before = $guids;
            if (($stable && $waiting === 0) || $this->clock->now() - $started >= $limit) {
                return Result::successWithInt($differing, '', LogLevel::Debug);
            }
            $pause = $activities === []
                ? SettingsRegistry::EPISODE_ORDER_SETTLE_ACTIVITY_POLL_MS
                : SettingsRegistry::EPISODE_ORDER_SETTLE_POLL_SECONDS * 1000;
        }
    }

    /**
     * Logs each update of the series the wait holds for once, so a slow run says what it waited on,
     * and gives the keys of every update logged so far.
     *
     * @param list<ServerActivity> $own
     * @param array<string, true> $logged the keys of the updates logged before
     * @return array<string, true>
     */
    private function logHeld(OrderServer $server, ServerShow $show, array $own, array $logged): array
    {
        foreach ($own as $activity) {
            $key = $activity->id !== '' ? $activity->id : $activity->title . "\0" . $activity->subtitle;
            if (isset($logged[$key])) {
                continue;
            }
            $logged[$key] = true;
            Result::success(
                'The wait for ' . LogText::name($show->label()) . ' to show its new order holds while ' . LogText::name($server->connection->name)
                . ' lists the activity ' . LogText::name($activity->title) . ' of ' . LogText::name($activity->subtitle) . '.',
                LogLevel::Info,
            )->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        }

        return $logged;
    }

    /**
     * The series' episodes as the server shows them now: how many differ from the order, how many
     * of those still show the episode they showed before the change, and the GUID of each.
     *
     * @param array<array-key, PlannedEpisode> $byId
     * @return Result<array{int, int, array<string, string>}>
     */
    private function read(OrderServer $server, ServerShow $show, array $byId): Result
    {
        $episodes = $server->orders->episodes($server->connection, $server->baseUrl, $show);
        if ($episodes->isFailure()) {
            return $episodes;
        }
        $differing = 0;
        $waiting = 0;
        $guids = [];
        foreach ($episodes->getValue() as $episode) {
            $guids[$episode->remoteId] = $episode->guid;
            $plan = $byId[$episode->remoteId] ?? null;
            if ($plan !== null && !$episode->isSameAs($plan->then)) {
                $differing++;
                $waiting += $episode->guid === $plan->now->guid ? 1 : 0;
            }
        }

        return Result::successWithArray([$differing, $waiting, $guids], '', LogLevel::Debug);
    }
}
