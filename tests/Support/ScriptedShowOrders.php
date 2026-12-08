<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Connections\Registry\Connection;
use App\Core\Models\Result;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\ServerActivity;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use Override;

/** A server that answers each question from a script, one answer a call. */
final class ScriptedShowOrders implements MediaServerShowOrders
{
    public int $reads = 0;

    /** How many times the server was asked what it updates. */
    public int $asks = 0;

    /**
     * @param list<bool|list<ServerActivity>|null> $updating What the server lists at each ask: true
     *        for an update of the show, false for none, the updates themselves, or null where it
     *        cannot say.
     * @param list<list<ServerEpisode>> $episodes
     * @param (\Closure(): void)|null $answering Runs on each question before it is answered, so a test
     *        can move its clock by the time a server takes to answer.
     */
    public function __construct(private array $updating, private array $episodes, private readonly ?\Closure $answering = null) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function numbersEpisodesByFile(): bool
    {
        return false;
    }

    #[Override]
    public function updating(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $this->asks++;
        $this->answering?->__invoke();
        $answer = array_shift($this->updating);

        return match (true) {
            $answer === null  => Result::runtimeFailure('No activities.'),
            $answer === true  => Result::successWithArray([new ServerActivity('u-1', 'Updating Metadata', $show->title . ' S01', true)]),
            $answer === false => Result::successWithArray([]),
            default           => Result::successWithArray($answer),
        };
    }

    #[Override]
    public function episodes(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $this->reads++;
        $this->answering?->__invoke();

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
