<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Utils\Cast;

/**
 * Which library database a watch history save was made from, so a restore can tell whether the
 * title and item numbers in the save still name the same titles and files.
 *
 * It is the installation's name, which a new database makes anew, and the newest items the database
 * held then, each with the time it was made. {@see WatchDatabaseIdentityRepository::holds()} reads
 * them again.
 */
final readonly class WatchDatabaseIdentity
{
    /** How many of the newest items a save remembers, so one purged item does not end the match. */
    public const int ANCHORS = 8;

    /**
     * @param string $installation The installation's name, which the library database keeps.
     * @param array<int, string> $items When each of the newest items was made, by its id, newest first.
     */
    public function __construct(
        public string $installation,
        public array $items,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'installation' => $this->installation,
            'items'        => array_map(static fn(int $id, string $made): array => ['id' => $id, 'made' => $made], array_keys($this->items), $this->items),
        ];
    }

    /** @param mixed $row the manifest's field, null for a save that names no database */
    public static function fromArray(mixed $row): ?self
    {
        if (!is_array($row)) {
            return null;
        }
        $installation = Cast::toString($row['installation'] ?? '');
        if ($installation === '') {
            return null;
        }
        $items = [];
        foreach (Cast::toList($row['items'] ?? null) as $item) {
            $item = Cast::toStringKeyedArray($item);
            $id = Cast::toInt($item['id'] ?? 0);
            if ($id > 0) {
                $items[$id] = Cast::toString($item['made'] ?? '');
            }
        }

        return new self($installation, $items);
    }
}
