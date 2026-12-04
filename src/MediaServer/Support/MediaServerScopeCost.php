<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionScopeCosts;

/**
 * The figures {@see MediaServerScopeDispatch} weighs before fetching titles by id: the cost of
 * one fetched item and of one walked file on this server type, the item ceiling, and each
 * library's size. Library sizes are read only when a decision needs them.
 */
final readonly class MediaServerScopeCost
{
    /**
     * @param \Closure(list<string>): array<array-key, int> $libraryFiles the files a walk of each
     *        library reads, keyed by remote library id, for the ids it is given
     */
    public function __construct(
        public int       $targetedItemMicroseconds,
        public int       $walkFileMicroseconds,
        public int       $maxTargetedItems,
        private \Closure $libraryFiles,
    ) {}

    /**
     * A media server type's measured costs, with the registry's item ceiling and a
     * connection's library sizes.
     *
     * @param \Closure(list<string>): array<array-key, int> $libraryFiles
     */
    public static function measured(ConnectionScopeCosts $costs, \Closure $libraryFiles): self
    {
        return new self(
            $costs->targetedItemMicroseconds,
            $costs->walkFileMicroseconds,
            SettingsRegistry::MEDIASERVER_MAX_TARGETED_ITEMS,
            $libraryFiles,
        );
    }

    /**
     * @param list<string> $libraryIds
     * @return array<array-key, int>
     */
    public function libraryFiles(array $libraryIds): array
    {
        return $libraryIds === [] ? [] : ($this->libraryFiles)($libraryIds);
    }

    /**
     * Whether searching for `$titles` titles by name costs more than any walk, which it does when
     * the searches and the reads of what they find, two fetched items for each title, pass the
     * item ceiling. A pass then walks every library that holds the titles' folders.
     */
    public function searchesPassTheCeiling(int $titles): bool
    {
        return $titles * 2 > $this->maxTargetedItems;
    }

    /**
     * Whether walking one server library of `$files` files costs no more than searching for the
     * `$titles` titles whose folders it holds, so the library is walked and its titles are not
     * searched for. A title is priced at two fetched items, one for its search and one for the
     * read of what the search finds, and a walk at its files and one fetched item for the count
     * that opens it. Equal prices walk, because a walk also stores the library's size and
     * position, which the next scan reads. The caller gives the size an earlier read stored, or
     * the count of the files Tabularr indexes in the library's folders when no read stored one.
     */
    public function walkCostsLess(int $titles, int $files): bool
    {
        return $titles * 2 * $this->targetedItemMicroseconds >= $files * $this->walkFileMicroseconds + $this->targetedItemMicroseconds;
    }
}
