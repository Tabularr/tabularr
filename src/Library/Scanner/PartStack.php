<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * The names of one folder that stack together at one part index, by part number.
 *
 * {@see MediaPartParser::stacks()} reads it. Two names hold one part number when one spells it
 * as a digit and the other as a letter.
 */
final readonly class PartStack
{
    /**
     * @param int $part The part the file itself is.
     * @param non-empty-array<int, list<string>> $namesByPart The file itself included, in part order.
     */
    public function __construct(
        public int     $part,
        public array   $namesByPart,
        private string $basename,
        private int    $markerOffset,
        private int    $indexOffset,
    ) {}

    /** The `of 2` after an index, with any separators. */
    private const string STATED_COUNT = '/^[ ._-]*of[ ._-]*0?(\d{1,3})(?!\d)/i';

    /** Whether some part number has more than one name. */
    public function holdsOnePartTwice(): bool
    {
        return array_any($this->namesByPart, static fn(array $names): bool => count($names) > 1);
    }

    /** Whether a name such as `cd1 of 2` states fewer parts than there are. */
    public function holdsMoreThanStated(): bool
    {
        $stated = $this->statedCount();

        return $stated !== null && max(array_keys($this->namesByPart)) > $stated;
    }

    /**
     * A video outside the stack whose name differs from the parts' in how the index or the
     * extension is written, such as `cd10`, `CD3`, or `cd3` in another container, or null.
     *
     * @param list<string> $videoNames The folder's videos.
     */
    public function looseSibling(array $videoNames): ?string
    {
        $before = (string) preg_replace('/ *0?$/D', '', substr($this->basename, 0, $this->indexOffset));
        $pattern = '/^' . preg_quote($before, '/') . ' *(?:\d+|[a-z])' . preg_quote($this->afterIndex(), '/') . '\.[^.]+$/iD';
        if (mb_check_encoding($this->basename, 'UTF-8')) {
            $pattern .= 'u';
        }
        $stacked = array_merge(...array_values($this->namesByPart));

        return array_find(
            $videoNames,
            static fn(string $name): bool => !in_array($name, $stacked, true) && preg_match($pattern, $name) === 1,
        );
    }

    /** The first part number missing from 1 to the last part or the stated count, or null when none is. */
    public function missingPart(): ?int
    {
        foreach (range(1, max(max(array_keys($this->namesByPart)), $this->statedCount() ?? 0)) as $part) {
            if (!isset($this->namesByPart[$part])) {
                return $part;
            }
        }

        return null;
    }

    /**
     * The stem the parts share once the part index, its word, and the separator before it are
     * gone, or an empty string when nothing is left.
     *
     * A word that ends a longer word, as in `Depart1`, loses its index alone. Brackets around
     * the marker and a following `of 2` go with it.
     */
    public function joinedStem(): string
    {
        $before = substr($this->basename, 0, $this->markerOffset);
        $marker = substr($this->basename, $this->markerOffset, $this->indexOffset - $this->markerOffset + 1);
        $after = $this->afterIndex();

        if (preg_match('/[a-z]$/', $before) === 1 && preg_match('/^[a-z]/', $marker) === 1) {
            return trim($before . preg_replace('/ *0?.$/', '', $marker) . $after);
        }

        $after = (string) preg_replace(self::STATED_COUNT, '', $after);
        foreach (['(' => ')', '[' => ']', '{' => '}'] as $open => $close) {
            if (str_ends_with($before, $open) && str_starts_with($after, $close)) {
                $before = substr($before, 0, -1);
                $after = substr($after, 1);
            }
        }

        $head = rtrim($before, ' -_.');
        $tail = ltrim($after, ' -_.');
        if ($head === '' || $tail === '') {
            return trim($head . $tail);
        }
        // The separator after the marker stands between the two halves, else the one before it.
        $between = substr($after, 0, strlen($after) - strlen($tail));
        if ($between === '') {
            $between = substr($before, strlen($head));
        }

        return $head . ($between === '' ? ' ' : $between) . $tail;
    }

    private function statedCount(): ?int
    {
        return preg_match(self::STATED_COUNT, $this->afterIndex(), $stated) === 1 ? (int) $stated[1] : null;
    }

    /** What follows the index, without the extension. */
    private function afterIndex(): string
    {
        $dot = strrpos($this->basename, '.');
        $end = $dot === false || $dot < $this->indexOffset ? strlen($this->basename) : $dot;

        return substr($this->basename, $this->indexOffset + 1, $end - $this->indexOffset - 1);
    }
}
