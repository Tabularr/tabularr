<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Utils\Cast;

/**
 * One account's saved state of one item, with what finds the item again: the server's id, the
 * file, and what the app knows the file is.
 */
final readonly class SavedWatchMark
{
    /**
     * @param string $accountId The account's id on the server.
     * @param list<string> $paths The item's files as this app spells them.
     * @param int $part The item's place among the items of its first file, 0 for the first.
     * @param int $parts How many items that file had.
     * @param list<int> $mediaItemIds The app's items of those files.
     * @param array<string, list<string>> $providerIds The episode's ids by provider, from the episode map, sure ones alone.
     * @param string $seriesId The server's id of the series a save of titles read it from, '' in a save of everything.
     * @param string $stateKey What the server kept the item's state under, which names its episode in every library of
     *                         a server that shares one state between them, '' in a save made before it was kept.
     * @param string $libraryId The server's id of the library the item was read from, '' in a save made before it was kept.
     */
    public function __construct(
        public string $accountId,
        public string $remoteId,
        public string $label,
        public int $titleId,
        public array $paths,
        public int $part,
        public int $parts,
        public array $mediaItemIds,
        public array $providerIds,
        public WatchState $state,
        public string $seriesId = '',
        public string $stateKey = '',
        public string $libraryId = '',
    ) {}

    /**
     * The same mark under another title and other items of the library database.
     *
     * @param list<int> $mediaItemIds
     */
    public function renumbered(int $titleId, array $mediaItemIds): self
    {
        return new self($this->accountId, $this->remoteId, $this->label, $titleId, $this->paths, $this->part, $this->parts, $mediaItemIds, $this->providerIds, $this->state, $this->seriesId, $this->stateKey, $this->libraryId);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'account' => $this->accountId,
            'id'      => $this->remoteId,
            'label'   => $this->label,
            'title'   => $this->titleId,
            'paths'   => $this->paths,
            'part'    => [$this->part, $this->parts],
            'items'   => $this->mediaItemIds,
            'ids'     => $this->providerIds,
            'state'   => $this->state->toArray(),
            'series'  => $this->seriesId,
            'key'     => $this->stateKey,
            'lib'     => $this->libraryId,
        ];
    }

    /** @param array<array-key, mixed> $row one line of a save */
    public static function fromArray(array $row): ?self
    {
        $state = $row['state'] ?? null;
        $part = $row['part'] ?? null;
        $accountId = Cast::toString($row['account'] ?? '');
        $paths = Cast::toNonEmptyStringList($row['paths'] ?? null);
        if (!is_array($state) || !is_array($part) || $accountId === '' || $paths === []) {
            return null;
        }

        return new self(
            $accountId,
            Cast::toString($row['id'] ?? ''),
            Cast::toString($row['label'] ?? ''),
            Cast::toInt($row['title'] ?? 0),
            $paths,
            max(0, Cast::toInt($part[0] ?? 0)),
            max(1, Cast::toInt($part[1] ?? 1)),
            Cast::toPositiveIntList($row['items'] ?? null),
            array_map(Cast::toNonEmptyStringList(...), Cast::toStringKeyedArray($row['ids'] ?? null)),
            WatchState::fromArray($state),
            Cast::toString($row['series'] ?? ''),
            Cast::toString($row['key'] ?? ''),
            Cast::toString($row['lib'] ?? ''),
        );
    }
}
