<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaServer\EpisodeOrders\ShowOrder;

/**
 * Which other media servers that read `.plexmatch` files lose the help of the hints Tabularr wrote
 * for a series when Set Episode Order sets another order on one server.
 *
 * Plex reads the hints of a series' folder in the order it shows the series in, and a Set to
 * another order empties them, see {@see PlexmatchOrderChange::emptyFor()}, so a second Plex server
 * that reads the same folder and still shows the series in the order of the hints then shows the
 * files the hints number as the wrong episode. It reads only what Tabularr stored, so the dialog
 * asks no server.
 */
class PlexmatchSharedFolder
{
    public function __construct(
        private readonly PlexmatchRepository $records,
        private readonly PlexmatchDisk $disk,
        private readonly PlexmatchSeriesRepository $series,
        private readonly PlexmatchReaders $readers,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The names of the other servers that read `.plexmatch` files, hold the series, and show it in
     * the order of Tabularr's hints, with how many files the hints number, where setting `$orderId`
     * on the connection `$connectionKey` empties those hints, which it does for every order but the
     * hints' own as {@see PlexmatchOrderChange::emptyFor()} names it. None where the connection reads
     * no such file, the order is the hints' own, or Tabularr wrote no hints for the series that are
     * still its own.
     *
     * @return Result<array{servers: list<string>, files: int}>
     */
    public function leftWrong(int $titleId, string $connectionKey, string $connectionType, string $orderId): Result
    {
        $none = Result::successWithArray(['servers' => [], 'files' => 0], '', LogLevel::Debug);
        if ($this->readers->forType($connectionType) === null) {
            return $none;
        }
        $records = $this->records->ofTitle($titleId);
        if ($records->isFailure()) {
            return $records;
        }
        $record = array_find($records->getValue(), static fn(PlexmatchRecord $one): bool => $one->state === PlexmatchState::Written && $one->lines !== [] && $one->order !== $orderId);
        if ($record === null) {
            return $none;
        }
        $owner = $this->disk->owner($record->folder, $record)->log($this->resultHandler, __METHOD__);
        if ($owner->isFailure() || $owner->getValue() !== PlexmatchOwner::App) {
            return $owner->isFailure() ? $owner : $none;
        }
        $elsewhere = $this->series->ordersElsewhere($titleId, $connectionKey);
        if ($elsewhere->isFailure()) {
            return $elsewhere->withCategory(LogCategory::forClass(self::class));
        }
        $servers = array_values(array_map(
            static fn(array $server): string => $server['name'],
            array_filter($elsewhere->getValue(), fn(array $server): bool => $this->readers->forType($server['type']) !== null && $server['order'] !== '' && self::sameOrder($server['order'], $record->order)),
        ));

        return Result::successWithArray(['servers' => $servers, 'files' => $servers === [] ? 0 : count($record->lines)], '', LogLevel::Debug);
    }

    /** Whether two of Plex's ids name one order, as a library's Alternate names TheTVDB's aired order. */
    private static function sameOrder(string $one, string $other): bool
    {
        return (ShowOrder::LIBRARY_ORDERS[$one] ?? $one) === (ShowOrder::LIBRARY_ORDERS[$other] ?? $other);
    }
}
