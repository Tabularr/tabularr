<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

/**
 * The text of one cue that takes the place of two shown at the same time, in a container that shows
 * one cue at a time. The text placed at the top comes first, because the joined cue shows at the
 * bottom, and the tag that places a text at the top stays only when both had it.
 */
final class JoinedCueText
{
    private const string TOP = '{\an8}';

    public static function of(string $text, string $next): string
    {
        $isTop = str_starts_with($text, self::TOP);
        $nextIsTop = str_starts_with($next, self::TOP);
        [$first, $second] = $nextIsTop && !$isTop ? [$next, $text] : [$text, $next];

        return ($isTop && $nextIsTop ? self::TOP : '') . self::withoutTop($first) . "\n" . self::withoutTop($second);
    }

    private static function withoutTop(string $text): string
    {
        return trim(str_replace(self::TOP, '', $text));
    }
}
