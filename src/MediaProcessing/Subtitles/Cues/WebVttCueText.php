<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cues;

use App\MediaProcessing\Subtitles\CueTime;

/**
 * The text of a WebVTT cue as a person edits it, and the same text as the file writes it.
 *
 * WebVTT writes an ampersand and a less-than sign as character references, and an arrow or an
 * empty line inside the text would end the cue, so the two texts differ. A person sees an
 * ampersand, the signs, and an empty line as themselves, and types them as themselves. A tag
 * such as `<i>` or `<v Name>` and a character reference such as `&lrm;` show as the file writes
 * them, because they say how the text is drawn.
 *
 * A sign that would read as a tag or a reference when it is shown as itself therefore keeps its
 * reference, so `&lt;i&gt;` shows as `&lt;i>`. This makes the way back certain: a tag is written as a
 * tag when WebVTT knows it or the cue held it, and any other less-than sign becomes text the
 * player shows. The same rules run in the browser, in app/subtitle-cue-text, and one list of
 * examples in tests/Fixtures/webvtt-cue-text.json holds the two to each other.
 */
final class WebVttCueText
{
    /** What follows an ampersand that opens a character reference. */
    private const string REFERENCE_REST = '(?:[A-Za-z][A-Za-z0-9]*|#[0-9]+|#[xX][0-9A-Fa-f]+);';

    /** What follows a less-than sign that opens a tag of any name, or a time inside the cue. */
    private const string TAG_REST = '\/?(?:[A-Za-z][^<>\n]*|\d[\d:.]*)>';

    private const string KNOWN_REFERENCE = '/\A&(?:amp|lt|gt|nbsp|lrm|rlm|#[0-9]+|#[xX][0-9A-Fa-f]+);\z/';

    private const string KNOWN_TAG = '/\A<(?:\/?(?:c|i|b|u|ruby|rt|v|lang)(?:[.\s][^<>\n]*)?|(?:\d{2,}:)?\d{2}:\d{2}\.\d{3})>\z/';

    /** A time inside a cue's text, which shows the words after it from that time on. */
    private const string TIME = '/<((?:\d+:)?\d{2}:\d{2}\.\d{3})>/';

    /** The text a person edits. */
    public static function shown(string $written): string
    {
        $text = preg_replace('/(?<=\n)&nbsp;(?=\n)/', '', $written) ?? $written;
        $text = str_replace('&gt;', '>', $text);
        $text = preg_replace('/&lt;(?!' . self::TAG_REST . ')/', '<', $text) ?? $text;

        return preg_replace('/&amp;(?!' . self::REFERENCE_REST . ')/', '&', $text) ?? $text;
    }

    /**
     * The text as the file writes it. `$before` is the text the person was shown, whose tags and
     * references stay what they were, and an empty string for a cue the person inserted.
     */
    public static function written(string $shown, string $before = ''): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $shown), "\n");
        $text = preg_replace_callback(
            '/<(?:' . self::TAG_REST . ')?/',
            static fn(array $match): string => self::isKept($match[0], $before, self::KNOWN_TAG) ? $match[0] : '&lt;' . substr($match[0], 1),
            $text,
        ) ?? $text;
        $text = preg_replace_callback(
            '/&(?:' . self::REFERENCE_REST . ')?/',
            static fn(array $match): string => self::isKept($match[0], $before, self::KNOWN_REFERENCE) ? $match[0] : '&amp;' . substr($match[0], 1),
            $text,
        ) ?? $text;
        $text = str_replace('-->', '--&gt;', $text);

        return preg_replace('/(?<=\n)[ \t]*(?=\n)/', '&nbsp;', $text) ?? $text;
    }

    /**
     * The text with each time inside it moved by `$move`, which takes and returns milliseconds.
     *
     * @param callable(int): int $move
     */
    public static function withTimes(string $text, callable $move): string
    {
        return preg_replace_callback(
            self::TIME,
            static fn(array $match): string => '<' . CueTime::like($match[1], max(0, $move(CueTime::toMs($match[1])))) . '>',
            $text,
        ) ?? $text;
    }

    private static function isKept(string $markup, string $before, string $known): bool
    {
        return preg_match($known, $markup) === 1 || (strlen($markup) > 1 && str_contains($before, $markup));
    }
}
