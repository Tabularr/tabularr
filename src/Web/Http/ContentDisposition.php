<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Utils\VisibleText;

/**
 * The `Content-Disposition` value that offers a response as a file to save.
 *
 * It carries the name twice, as RFC 6266 describes: an ASCII fallback for an old client, and
 * the UTF-8 name a current browser saves under.
 */
final class ContentDisposition
{
    private function __construct() {}

    /** `attachment` under `$name` as {@see VisibleText::validUtf8()} shows it, with every character outside printable ASCII, `"` and `\` made `_` in the fallback. */
    public static function attachment(string $name, string $fallbackName = 'download'): string
    {
        $name = VisibleText::validUtf8($name);
        $fallback = preg_replace('/[^\x20-\x7E]|["\\\\]/u', '_', $name) ?? $fallbackName;

        return sprintf("attachment; filename=\"%s\"; filename*=UTF-8''%s", $fallback, rawurlencode($name));
    }

    /**
     * A file name made of words, such as a series and its order, with its extension. Each character
     * Windows or macOS refuses in a file name becomes a space, runs of spaces become one, the name
     * keeps at most 120 characters, and a name left with nothing takes the fallback, so a browser
     * saves the file under the name it is offered. A format character, such as a right-to-left
     * override, is dropped, because it would show the saved name turned around, with an end
     * that reads as another extension.
     */
    public static function fileName(string $words, string $extension, string $fallback): string
    {
        $name = (string) preg_replace('/\p{Cf}/u', '', VisibleText::validUtf8($words));
        $name = (string) preg_replace('/[<>:"\/\\\\|?*\x00-\x1F\x7F]/u', ' ', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name), ' .');
        $name = rtrim(mb_substr($name, 0, 120), ' .');

        return ($name === '' ? $fallback : $name) . '.' . $extension;
    }
}
