<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Json;
use Countable;
use Generator;

/**
 * A media manager's bulk catalog keyed by service path key, each item held as its JSON text
 * and decoded when it is asked for.
 *
 * A decoded item's hash tables cost about five times its text, and a sync reads each item
 * about once. A 39,000-movie Radarr catalog holds 318 MB as arrays and 61 MB as text, and
 * one item decodes in about 8 µs.
 */
final class ServarrCatalog implements Countable
{
    /** @var array<string, string> service path key to the item's JSON text */
    private array $encoded = [];

    /**
     * A catalog of decoded items, for a test or a fake client.
     *
     * @param array<string, array<string, mixed>> $items service path key to item
     */
    public static function fromItems(array $items): self
    {
        $catalog = new self();
        foreach ($items as $pathKey => $item) {
            $catalog->add((string) $pathKey, $item);
        }

        return $catalog;
    }

    /**
     * Stores the item under the key, replacing an item already there. False means the item
     * could not be encoded and nothing was stored.
     *
     * @param array<string, mixed> $item
     */
    public function add(string $pathKey, array $item): bool
    {
        $encoded = Json::encodeValue($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if ($encoded === null) {
            return false;
        }
        $this->encoded[$pathKey] = $encoded;

        return true;
    }

    /**
     * The item stored under the key, decoded, or null when none is. The text is always the
     * encoding of an array {@see add()} accepted, so it cannot fail to decode to one.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $pathKey): ?array
    {
        $encoded = $this->encoded[$pathKey] ?? null;
        if ($encoded === null) {
            return null;
        }
        $item = Json::decodeValue($encoded, $error);

        /** @var array<string, mixed>|null */
        return is_array($item) ? $item : null;
    }

    /**
     * Every key, in the order the items arrived.
     *
     * @return list<string>
     */
    public function pathKeys(): array
    {
        $keys = [];
        foreach ($this->encoded as $pathKey => $encoded) {
            $keys[] = (string) $pathKey;
        }

        return $keys;
    }

    /**
     * Each item decoded in turn and keyed by its service path key, so a walk over the catalog
     * holds one decoded item at a time.
     *
     * @return Generator<string, array<string, mixed>>
     */
    public function items(): Generator
    {
        foreach ($this->pathKeys() as $pathKey) {
            $item = $this->get($pathKey);
            if ($item !== null) {
                yield $pathKey => $item;
            }
        }
    }

    public function count(): int
    {
        return count($this->encoded);
    }
}
