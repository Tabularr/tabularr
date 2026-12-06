<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use Override;

/** A server that answers each question from a script, one answer a call. */
final class ScriptedShowOrders implements MediaServerShowOrders
{
    public int $reads = 0;

    /**
     * @param list<bool|null> $updating Whether the server updates, null where it cannot say.
     * @param list<list<ServerEpisode>> $episodes
     */
    public function __construct(private array $updating, private array $episodes) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function updating(Connection $connection, string $baseUrl): Result
    {
        $answer = array_shift($this->updating);

        return $answer === null ? Result::runtimeFailure('No activities.') : Result::successWithBool($answer);
    }

    #[Override]
    public function episodes(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $this->reads++;

        return Result::successWithArray(array_shift($this->episodes) ?? []);
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        return Result::runtimeFailure('Not asked.');
    }

    #[Override]
    public function shows(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        return Result::runtimeFailure('Not asked.');
    }

    #[Override]
    public function fingerprints(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        return Result::runtimeFailure('Not asked.');
    }

    #[Override]
    public function inOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        return Result::runtimeFailure('Not asked.');
    }

    #[Override]
    public function setOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        return Result::runtimeFailure('Not asked.');
    }

    #[Override]
    public function refresh(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        return Result::runtimeFailure('Not asked.');
    }
}
