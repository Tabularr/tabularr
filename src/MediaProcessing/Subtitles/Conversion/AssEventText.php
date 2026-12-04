<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

/** Turns an SRT cue's text into the text of an ASS event. */
final class AssEventText
{
    public const string TOP_TAG = '{\an8}';

    /**
     * SRT's italic, bold and underline tags become ASS overrides, and a font tag is dropped.
     * Any other `<` is text, such as "I <3 you", so only these tags are matched. A `{\an8}`
     * anywhere moves to the front, and each line break becomes `\N`.
     */
    public static function fromSrt(string $source): string
    {
        $top = str_contains($source, self::TOP_TAG);

        return ($top ? self::TOP_TAG : '') . implode('\N', self::rows($source));
    }

    /**
     * The rows of an SRT cue's text as ASS text, without the `{\an8}` tag.
     *
     * @return list<string>
     */
    public static function rows(string $source): array
    {
        $source = str_replace(self::TOP_TAG, '', $source);
        $source = preg_replace_callback(
            '/<(\/?)([ibu])>/i',
            static fn(array $m): string => '{\\' . strtolower($m[2]) . ($m[1] === '' ? '1' : '0') . '}',
            $source,
        ) ?? $source;
        $source = preg_replace('/<font\b[^>]*>|<\/font>/i', '', $source) ?? $source;

        return explode("\n", str_replace(["\r\n", "\r"], "\n", $source));
    }
}
