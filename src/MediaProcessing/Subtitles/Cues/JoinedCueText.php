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

    /** The characters that show nothing, which are the ones the browser's `trim()` takes off. */
    public const string SPACES = "\t\n\v\f\r \u{A0}\u{1680}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}\u{FEFF}";

    public static function of(string $text, string $next): string
    {
        $isTop = str_starts_with($text, self::TOP);
        $nextIsTop = str_starts_with($next, self::TOP);
        [$first, $second] = $nextIsTop && !$isTop ? [$next, $text] : [$text, $next];

        return ($isTop && $nextIsTop ? self::TOP : '') . self::withoutTop($first) . "\n" . self::withoutTop($second);
    }

    private static function withoutTop(string $text): string
    {
        return mb_trim(str_replace(self::TOP, '', $text), self::SPACES);
    }
}
