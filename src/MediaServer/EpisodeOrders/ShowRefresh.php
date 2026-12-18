<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;

/**
 * Asks a media server to fetch a series' metadata again, which is when Plex adds the orders TMDB
 * offers for it, and forgets the series' kept read, so Set Episode Order in Media Servers reads it from
 * the server again.
 */
readonly class ShowRefresh
{
    public function __construct(
        private OrderServerFactory $servers,
        private OrderTargetRepository $targets,
        private EpisodeOrderPlanner $planner,
        private ConnectionRepository $connections,
        private KeptOrderRepository $kept,
    ) {}

    /** The end of the refusal for a series the server does not hold. */
    private const string NOT_HELD = 'does not hold this series.';

    /**
     * Whether `$refreshed` is the refusal for a series the server does not hold.
     *
     * @param Result<mixed> $refreshed
     */
    public static function isNotHeld(Result $refreshed): bool
    {
        return $refreshed->isFailure() && str_ends_with($refreshed->getMessage(), ' ' . self::NOT_HELD);
    }

    /**
     * Asks the server to refresh the series and forgets its kept read.
     *
     * @return Result<null>
     */
    public function refresh(Connection $connection, int $titleId): Result
    {
        $server = $this->servers->create($connection);
        $targets = $this->targets->targets($connection, [$titleId]);
        if ($targets->isFailure()) {
            return $targets;
        }
        $target = $targets->getValue()[0] ?? null;
        if ($server === null || $target === null) {
            return Result::invalidArgumentFailure(LogText::name($connection->name) . ' ' . self::NOT_HELD, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $shows = $this->planner->shows($server, $target);
        if ($shows->isFailure()) {
            return self::named($target, $shows);
        }
        $asked = $server->orders->refresh($connection, $server->baseUrl, $shows->getValue()[0]);
        if ($asked->isFailure()) {
            return self::named($target, $asked);
        }
        $forgotten = $this->forget($connection, [$titleId]);

        return $forgotten->isFailure() ? $forgotten : Result::success('', LogLevel::Debug);
    }

    /**
     * Forgets the kept reads of these series, so the next read asks the server.
     *
     * @param list<int> $titleIds
     * @return Result<int> how many were forgotten
     */
    public function forget(Connection $connection, array $titleIds): Result
    {
        $rowId = $this->connections->getIdByConfigKey($connection->id);

        return $rowId->isFailure() ? $rowId : $this->kept->forget($rowId->getValue(), $titleIds);
    }

    /**
     * The failure with the series' name before its reason, such as "Bright Moon (2021): Jellyfin
     * matched this series to nothing", because a run over many series says each reason in one sentence.
     *
     * @template T
     * @param Result<T> $failure
     * @return Result<never>
     */
    private static function named(OrderTarget $target, Result $failure): Result
    {
        return Result::dependencyFailure(LogText::name($target->name) . ': ' . ReaderMessage::of($failure), LogLevel::Notice)
            ->withCategory(LogCategory::forClass(self::class))
            ->withCause($failure);
    }
}
