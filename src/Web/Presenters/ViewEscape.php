<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Logging\BootError;
use App\Core\Utils\Json;

/** Escapes text and JSON values for HTML text and quoted attributes. */
final class ViewEscape
{
    /** Text for the page, with each byte that is not UTF-8 as U+FFFD. A path the page sends back takes {@see path()}. */
    public static function escape(string|int|float|bool|null $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * A path the page sends back, or an empty string for one that is not UTF-8.
     *
     * A page is UTF-8 and cannot hold such a path, and its {@see escape()} form names another file.
     */
    public static function path(string $path): string
    {
        return htmlspecialchars($path, ENT_QUOTES, 'UTF-8');
    }

    /** The script whose log a failed encode is written to, which is the web server's. */
    private const string LOG_SCRIPT = 'web';

    /** The flags that keep a JSON string from closing the element, script or attribute around it. */
    private const int HEX_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

    /**
     * Encodes a value for a double-quoted attribute through Json, with invalid UTF-8 replaced by U+FFFD.
     *
     * A value JSON cannot hold, such as INF or a recursive array, writes an error through
     * BootError, because a view has no injected logger, and the attribute holds `null`.
     */
    public static function jsonAttribute(
        mixed $value,
        int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    ): string {
        $encoded = Json::encodeValue($value, ($flags | JSON_INVALID_UTF8_SUBSTITUTE) & ~JSON_THROW_ON_ERROR);
        if ($encoded === null) {
            BootError::log('A view attribute could not be encoded as JSON: ' . json_last_error_msg() . '.', self::LOG_SCRIPT);
            $encoded = 'null';
        }

        return self::escape($encoded);
    }

    /**
     * Encode an object for a non-executable JSON element embedded in HTML.
     * Hex escaping prevents user-controlled strings from closing the element.
     * A failed encode logs an error and returns JSON null.
     */
    public static function jsonElement(mixed $value, int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string
    {
        return self::hexEncoded($value, $flags, 'element');
    }

    /**
     * Encodes a JSON value inside an executable inline script.
     * Hex flags prevent strings from closing the script or introducing HTML markup and quotes.
     * A failed encode logs an error and writes JSON null to keep the script value valid.
     */
    public static function jsonScript(mixed $value, int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): string
    {
        return self::hexEncoded($value, $flags, 'script value');
    }

    /** Encodes with the hex flags a raw element or script needs, and logs a failure under the given noun. */
    private static function hexEncoded(mixed $value, int $flags, string $context): string
    {
        $encoded = Json::encodeValue($value, ($flags | self::HEX_FLAGS | JSON_INVALID_UTF8_SUBSTITUTE) & ~JSON_THROW_ON_ERROR);
        if ($encoded === null) {
            BootError::log('A view ' . $context . ' could not be encoded as JSON: ' . json_last_error_msg() . '.', self::LOG_SCRIPT);
            return 'null';
        }

        return $encoded;
    }
}
