<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

/** Reads override blocks separately from the text they affect. */
final class AssOverrideBlocks
{
    /** @return list<array{text: string, block: ?string}> */
    public static function parts(string $text, bool $strict = false): array
    {
        $pattern = $strict ? '/(\{\\\\[^}]*})/' : '/(\{[^}]*})/';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if ($parts === false) {
            return [['text' => $text, 'block' => null]];
        }
        return array_map(static fn(string $part): array => [
            'text' => $part,
            'block' => preg_match('/^\{([^}]*)}$/', $part, $match) === 1
                && (!$strict || str_starts_with($part, '{\\')) ? $match[1] : null,
        ], $parts);
    }

    /**
     * Tags inside a parenthesized effect belong to that effect rather than the cue.
     * @return list<string>
     */
    public static function tags(string $block): array
    {
        $tags = [];
        $start = 0;
        $depth = 0;
        for ($i = 0, $length = strlen($block); $i < $length; $i++) {
            if ($block[$i] === '(') {
                $depth++;
            } elseif ($block[$i] === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($block[$i] === '\\' && $depth === 0) {
                if ($i > $start) {
                    $tags[] = substr($block, $start, $i - $start);
                }
                $start = $i + 1;
            }
        }
        if ($start < strlen($block)) {
            $tags[] = substr($block, $start);
        }
        return $tags;
    }
}
