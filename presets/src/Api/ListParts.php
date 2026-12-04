<?php

declare(strict_types=1);

namespace PresetSite\Api;

/**
 * How the list for the app is cut into parts, which an app fetches together, so that no part grows past what
 * an app reads and no request names one preset.
 *
 * An app reads an answer of 8 MiB at most, and counts its `[` and `{` before it reads it, those in a text
 * included. A part's size is reckoned before its rows are read: each file counts twice, which is more than
 * JSON's escapes make of it, and the rest of an entry a fixed amount, which is more than its longest texts
 * take. Its brackets are counted, each entry's own three and those of its file and texts. The first part
 * also holds the collections and the addresses of the others.
 */
final readonly class ListParts
{
    /** What a part may come to as reckoned, which keeps its JSON under the 8 MiB an app takes. */
    public const int MOST_BYTES = 6_291_456;

    /** What an entry beside its file and its collections comes to at most, with every text at its longest and escaped. */
    public const int ENTRY_BYTES = 6_144;

    /** What one collection an entry names adds to it: the id, its quotation marks, and a comma. */
    public const int MEMBER_BYTES = 11;

    /** What the addresses of the later parts take in the first, for as many as a part's number can be. */
    public const int ADDRESSES_BYTES = 65_536;

    /** The brackets a part may hold, under the 50,000 an app takes in one answer. */
    public const int MOST_BRACKETS = 49_000;

    /** The brackets of an entry beside its texts: the entry, its rating, and its collections. */
    public const int ENTRY_BRACKETS = 3;

    /**
     * @param list<list<string>>          $parts The ids of each part, in the list's order.
     * @param string                      $mark  What changes when a preset joins the list, leaves it, or gets a new
     *                                           version, and when a collection the first part names changes.
     * @param array<string, list<string>> $in    The collections each preset is in, of those the first part names, by preset id.
     */
    private function __construct(
        public array $parts,
        public string $mark,
        public array $in,
    ) {}

    /**
     * A preset whose brackets alone are more than a part may hold is left out, because no app could read its part.
     *
     * @param list<array{id: string, number: int, size: int, brackets: int}> $listed      Each preset of the list with its version, the length of its file, and the brackets of its file and texts, in order.
     * @param list<array{id: string, presets: list<string>, ...}>            $collections The collections the first part names, as it names them.
     */
    public static function of(array $listed, array $collections = []): self
    {
        $in     = self::membersOf($collections);
        $beside = json_encode($collections, PublicApi::JSON_FLAGS);
        // The answer's own brackets: `{`, `[` of the presets, and in the first part `[` of the addresses.
        [$bytes, $brackets] = [strlen($beside) + self::ADDRESSES_BYTES, 3 + self::brackets($beside)];
        $parts = [];
        $part  = [];
        $lines = $beside . "\n";
        foreach ($listed as ['id' => $id, 'number' => $number, 'size' => $size, 'brackets' => $own]) {
            $cost  = 2 * $size + self::ENTRY_BYTES + self::MEMBER_BYTES * count($in[$id] ?? []);
            $count = $own + self::ENTRY_BRACKETS;
            if (2 + $count > self::MOST_BRACKETS) {
                continue;
            }
            $isOver = $bytes + $cost > self::MOST_BYTES || $brackets + $count > self::MOST_BRACKETS;
            // The first part closes without a preset when what it holds beside them leaves no room for one that a later part has.
            if ($isOver && ($part !== [] || $parts === [] && $cost <= self::MOST_BYTES)) {
                $parts[] = $part;
                $part    = [];
                [$bytes, $brackets] = [0, 2];
            }
            $part[] = $id;
            $bytes += $cost;
            $brackets += $count;
            $lines .= $id . ':' . $number . ':' . $size . "\n";
        }

        return new self($part === [] ? $parts : [...$parts, $part], substr(hash('sha256', $lines), 0, 16), $in);
    }

    /**
     * The ids of a part, counted from 1, or null when the list has no such part.
     *
     * @return list<string>|null
     */
    public function part(int $number): ?array
    {
        return $this->parts[$number - 1] ?? null;
    }

    /**
     * The collections each preset is in, in the order they are given, by preset id.
     *
     * @param list<array{id: string, presets: list<string>, ...}> $collections
     * @return array<string, list<string>>
     */
    public static function membersOf(array $collections): array
    {
        $in = [];
        foreach ($collections as $collection) {
            foreach (array_unique($collection['presets']) as $preset) {
                $in[$preset][] = $collection['id'];
            }
        }

        return $in;
    }

    /** The `[` and `{` of a text, as an app counts them. */
    public static function brackets(string $text): int
    {
        return substr_count($text, '[') + substr_count($text, '{');
    }
}
