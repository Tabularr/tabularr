<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use Override;

/**
 * The orders of one series for the Set Episode Order in Media Servers dialog: it answers from the series'
 * kept read where it holds what is asked, asks the server where it does not, and remembers what the
 * server answered, so the dialog keeps it for the next open. A listing of
 * Plex's metadata service is kept at once, because another order of the same show may need it.
 *
 * With `$keptOnly` it answers from the kept read alone: whatever the kept read does not hold is a
 * failure rather than a question to the server, and {@see lacked()} says so, which lets the dialog
 * draw a page from what was kept without asking Plex anything.
 *
 * It only reads. Setting an order through it is refused, because a run reads every series from the
 * server again before it writes, and a kept read must never decide what is set.
 */
final class KeptShowOrders implements MediaServerShowOrders
{
    /** @var list<ServerShow>|null the shows as answered, null before they were asked for */
    private ?array $shows;

    /** @var array<array-key, list<ServerEpisode>> the episodes of each show that were asked for, by its id */
    private array $episodes;

    /** Whether the server answered anything the kept read did not hold. */
    private bool $asked = false;

    /** Whether something was asked that the kept read does not hold, while only the kept read may answer. */
    private bool $lacked = false;

    /**
     * @param KeptOrderRead|null $kept The series' kept read, which still holds, or null to ask the server.
     * @param int $now When a read of the server is made, as a Unix time.
     * @param bool $keptOnly Whether only the kept read answers, and the server is asked nothing.
     */
    public function __construct(
        private readonly MediaServerShowOrders $server,
        private readonly KeptOrderRepository $repository,
        private readonly ResultHandler $resultHandler,
        private readonly int $connectionId,
        private readonly ?KeptOrderRead $kept,
        private readonly int $now,
        private readonly bool $keptOnly = false,
    ) {
        $this->shows = $kept?->shows;
        $this->episodes = $kept === null ? [] : $kept->episodes;
    }

    /** When what it answers was read from the server, as a Unix time. */
    public function readAt(): int
    {
        return $this->kept->readAt ?? $this->now;
    }

    /** Whether it answered from a kept read rather than from the server now. */
    public function isKept(): bool
    {
        return $this->kept !== null;
    }

    /** Whether the server answered something the kept read did not hold, so the read is kept again. */
    public function askedTheServer(): bool
    {
        return $this->asked;
    }

    /** Whether something was asked that the kept read does not hold, while only the kept read may answer. */
    public function lacked(): bool
    {
        return $this->lacked;
    }

    /** @return array<array-key, list<ServerEpisode>> the episodes of each show it holds, by the show's id */
    public function episodesRead(): array
    {
        return $this->episodes;
    }

    #[Override]
    public function types(): array
    {
        return $this->server->types();
    }

    #[Override]
    public function numbersEpisodesByFile(): bool
    {
        return $this->server->numbersEpisodesByFile();
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        return $this->server->serverId($connection, $baseUrl);
    }

    #[Override]
    public function shows(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        if ($this->shows !== null) {
            return Result::successWithArray($this->shows, '', LogLevel::Debug);
        }
        if ($this->keptOnly) {
            return $this->lacking();
        }
        $read = $this->server->shows($connection, $baseUrl, $remoteIds);
        if ($read->isSuccess()) {
            $this->shows = $read->getValue();
            $this->asked = true;
        }

        return $read;
    }

    #[Override]
    public function fingerprints(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        return $this->server->fingerprints($connection, $baseUrl, $remoteIds);
    }

    #[Override]
    public function episodes(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        if (isset($this->episodes[$show->remoteId])) {
            return Result::successWithArray($this->episodes[$show->remoteId], '', LogLevel::Debug);
        }
        if ($this->keptOnly) {
            return $this->lacking();
        }
        $read = $this->server->episodes($connection, $baseUrl, $show);
        if ($read->isSuccess()) {
            $this->episodes[$show->remoteId] = $read->getValue();
            $this->asked = true;
        }

        return $read;
    }

    #[Override]
    public function inOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        // A series read from the server now reads its listings now too, because one kept in the
        // same second may be the one a person asked to read again.
        $listed = $this->kept === null ? null : $this->repository->listing($this->connectionId, $show->listingKey(), $orderId, $this->kept->readAt)->log($this->resultHandler, __METHOD__);
        if ($listed !== null && $listed->isSuccess() && $listed->getValue() !== []) {
            return $listed;
        }
        if ($this->keptOnly) {
            return $this->lacking();
        }
        $read = $this->server->inOrder($connection, $baseUrl, $show, $orderId);
        if ($read->isSuccess()) {
            // A listing that is not kept is only asked for again at the next open.
            $this->repository->keepListing($this->connectionId, $show->listingKey(), $orderId, $this->now, $read->getValue())->log($this->resultHandler, __METHOD__);
        }

        return $read;
    }

    /**
     * What a question the kept read cannot answer gets while only the kept read may answer.
     *
     * @return Result<never>
     */
    private function lacking(): Result
    {
        $this->lacked = true;

        return Result::invalidArgumentFailure('The kept read of the series does not hold this.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    #[Override]
    public function setOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        return Result::invalidArgumentFailure('A kept read of a series sets no order.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
    }

    #[Override]
    public function updating(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        return Result::invalidArgumentFailure('A kept read of a series cannot say whether the server updates.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    #[Override]
    public function refresh(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        return Result::invalidArgumentFailure('A kept read of a series asks for no refresh.', LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
    }
}
