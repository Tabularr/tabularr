<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * A file name, or a part of one, that a narrow place breaks where it reads.
 *
 * It may break after a dash or an underscore and before a dot, and its extension stays whole. A
 * word breaks only where it has a line to itself and still does not fit, which the place's
 * `overflow-wrap: anywhere` does.
 */
final class FileNameText
{
    /** The places a name may break: after a dash or an underscore, and before a dot. */
    private const string BREAK = '/(?<=[-_])(?=[^-_\s])|(?<=[^\s.])(?=\.[^\s.])/';

    /** A last part that is an extension. */
    private const string EXTENSION = '/^\.[A-Za-z0-9]{1,5}$/';

    private function __construct() {}

    /**
     * The file name as {@see html()} writes it, inside an isolating `<bdi>` element, so a name in a
     * right-to-left script keeps its own direction and leaves the text beside it in its own.
     */
    public static function name(string $name): string
    {
        return ViewEscape::nameHtml(self::html($name));
    }

    public static function html(string $name): string
    {
        $parts = preg_split(self::BREAK, $name) ?: [$name];
        $last = array_pop($parts);
        $html = '';
        foreach ($parts as $part) {
            $html .= ViewEscape::escape($part) . '<wbr>';
        }

        return preg_match(self::EXTENSION, $last) === 1
            ? $html . '<span class="text-nowrap">' . ViewEscape::escape($last) . '</span>'
            : $html . ViewEscape::escape($last);
    }
}
