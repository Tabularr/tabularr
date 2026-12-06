<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Waits until a media server shows a series in its new order.
 *
 * The server fetches the episodes by itself after a change. Plex lists that work under its
 * activities until it is done, so a server that says whether it updates is asked every half second,
 * its episodes are read only once it is done, and two equal reads half a second apart in which each
 * episode that was to change did end the wait. A server that cannot say keeps the reads three seconds
 * apart. When the time is up, what the server shows is reported as it is.
 */
class OrderSettler
{
    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /** @param (\Closure(int): void)|null $sleep Waits that many milliseconds. */
    public function __construct(?\Closure $sleep = null)
    {
        $this->sleep = $sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
    }

    /**
     * @param list<PlannedEpisode> $planned
     * @return Result<int> how many files are shown otherwise than the order lists them
     */
    public function wait(OrderServer $server, ServerShow $show, array $planned): Result
    {
        $byId = array_column(array_map(static fn(PlannedEpisode $episode): array => [$episode->now->remoteId, $episode], $planned), 1, 0);
        $limit = SettingsRegistry::EPISODE_ORDER_SETTLE_MAX_SECONDS * 1000;
        $waited = 0;
        $before = null;
        $pause = SettingsRegistry::EPISODE_ORDER_SETTLE_ACTIVITY_POLL_MS;
        while (true) {
            ($this->sleep)($pause);
            $waited += $pause;
            $updating = $server->orders->updating($server->connection, $server->baseUrl);
            $knows = $updating->isSuccess();
            if ($knows && $updating->getValue() === true && $waited < $limit) {
                continue;
            }
            $read = $this->read($server, $show, $byId);
            if ($read->isFailure()) {
                return $read;
            }
            [$differing, $waiting, $guids] = $read->getValue();
            $stable = $guids === $before;
            $before = $guids;
            if (($stable && $waiting === 0) || $waited >= $limit) {
                return Result::successWithInt($differing, '', LogLevel::Debug);
            }
            $pause = $knows ? SettingsRegistry::EPISODE_ORDER_SETTLE_ACTIVITY_POLL_MS : SettingsRegistry::EPISODE_ORDER_SETTLE_POLL_SECONDS * 1000;
        }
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
