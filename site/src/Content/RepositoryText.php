<?php

declare(strict_types=1);

namespace Site\Content;

/**
 * Holds what a page says about the package repository until the repository is live.
 *
 * A page marks the text with `<!-- repository -->` and `<!-- /repository -->`, each on a line of
 * its own, and may put what it says until then after `<!-- until then -->` inside the pair.
 * `repository` in `releases.yaml` decides which one a reader gets.
 */
final class RepositoryText
{
    public const string OPEN = '<!-- repository -->';

    public const string OTHERWISE = '<!-- until then -->';

    public const string CLOSE = '<!-- /repository -->';

    /**
     * The Markdown with the marked text kept or left out. A line left out stays as a blank line,
     * so a problem found in the result names the line an editor shows.
     */
    public static function apply(string $markdown, bool $live): string
    {
        $inside = false;
        $keep   = true;
        $lines  = explode("\n", $markdown);
        foreach ($lines as $index => $line) {
            $mark = trim($line);
            if ($mark === self::OPEN) {
                [$inside, $keep] = [true, $live];
            } elseif ($inside && $mark === self::OTHERWISE) {
                $keep = !$live;
            } elseif ($inside && $mark === self::CLOSE) {
                [$inside, $keep] = [false, true];
            } elseif ($keep) {
                continue;
            }
            $lines[$index] = '';
        }

        return implode("\n", $lines);
    }

    /**
     * What is wrong with a text's marks: one that opens twice, one that never closes, or one
     * outside a pair.
     *
     * @return list<string>
     */
    public static function problems(string $markdown): array
    {
        $problems = [];
        $open     = null;
        $turned   = false;
        foreach (explode("\n", $markdown) as $index => $line) {
            $mark = trim($line);
            if ($mark === self::OPEN) {
                $turned = false;
                if ($open !== null) {
                    $problems[] = sprintf('line %d opens %s inside another', $index + 1, self::OPEN);
                }
                $open = $index + 1;
            } elseif ($mark === self::CLOSE || $mark === self::OTHERWISE) {
                if ($open === null) {
                    $problems[] = sprintf('line %d has %s outside %s', $index + 1, $mark, self::OPEN);
                } elseif ($mark === self::CLOSE) {
                    $open = null;
                } elseif ($turned) {
                    $problems[] = sprintf('line %d has a second %s in one pair', $index + 1, $mark);
                } else {
                    $turned = true;
                }
            }
        }
        if ($open !== null) {
            $problems[] = sprintf('line %d opens %s and nothing closes it', $open, self::OPEN);
        }

        return $problems;
    }
}
