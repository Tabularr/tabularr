<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Waits until a media server shows a series in its new order.
 *
 * The server fetches the episodes by itself after a change and says nothing when it is done, so its
 * episodes are read until each one that was to change did and two reads in a row agree, or until
 * the time is up.
 */
class OrderSettler
{
    /** @var \Closure(int): void */
    private readonly \Closure $sleep;

    /** @param (\Closure(int): void)|null $sleep Waits that many seconds. */
    public function __construct(?\Closure $sleep = null)
    {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /**
     * @param list<PlannedEpisode> $planned
     * @return Result<int> how many files are shown otherwise than the order lists them
     */
    public function wait(OrderServer $server, ServerShow $show, array $planned): Result
    {
        $byId = array_column(array_map(static fn(PlannedEpisode $episode): array => [$episode->now->remoteId, $episode], $planned), 1, 0);
        $waited = 0;
        $before = [];
        do {
            ($this->sleep)(SettingsRegistry::EPISODE_ORDER_SETTLE_POLL_SECONDS);
            $waited += SettingsRegistry::EPISODE_ORDER_SETTLE_POLL_SECONDS;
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
            $stable = $guids === $before;
            $before = $guids;
        } while ((!$stable || $waiting > 0) && $waited < SettingsRegistry::EPISODE_ORDER_SETTLE_MAX_SECONDS);

        return Result::successWithInt($differing, '', LogLevel::Debug);
    }
}
