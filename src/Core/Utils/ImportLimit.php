<?php

declare(strict_types=1);

namespace App\Core\Utils;

/**
 * The most bytes a file a person imports may hold, which every Import from File shares: the tag
 * sets', and the column, filter, style, and tracks builders', with a collection of presets among
 * them. The dialog refuses a larger file by its size before it reads it and a larger pasted text
 * before it sends it, because a box of tens of megabytes stops the browser tab, and the server
 * refuses a larger text by its size before it decodes it. A page carries the limit to the dialog's
 * script as `data-most-bytes`, which `app/import-limit` reads, so both refuse at the same size.
 */
final class ImportLimit
{
    /** The most bytes of an imported text, 2 MB. */
    public const int MOST_BYTES = 2 * 1024 * 1024;

    /**
     * The most bytes of a request that carries an import beside other fields, 3 MB. Such a request,
     * as the tracks builder's Import sends with the ids of the files Edit Tracks has open, is
     * refused past this size before it is decoded, and the import inside it is then held to
     * {@see MOST_BYTES} by its own size, so the other fields never count against the file.
     */
    public const int MOST_REQUEST_BYTES = self::MOST_BYTES + 1024 * 1024;

    private function __construct() {}

    /**
     * The bytes of an imported text with LF line ends. A browser sends each line end of a form's
     * text as CRLF, so a text the dialog measured at the limit arrives larger and is measured here
     * at the size it had in the dialog.
     */
    public static function bytesOf(string $text): int
    {
        return strlen($text) - substr_count($text, "\r\n");
    }

    /**
     * Why an imported text of this many bytes is refused, or null when it is not. `$what` names
     * what was imported, as "tag set" gives "The tag set is 3.00 MB, and a tag set takes at most
     * 2.00 MB." The limit is written to the same two decimals as the size, because a text one byte
     * past it would otherwise read as "2.00 MB" beside a limit of "2 MB", which looks the same.
     */
    public static function refusal(int $bytes, string $what): ?string
    {
        if ($bytes <= self::MOST_BYTES) {
            return null;
        }
        $formatter = new ByteFormatter();

        return 'The ' . $what . ' is ' . $formatter->format($bytes) . ', and a ' . $what . ' takes at most ' . $formatter->format(self::MOST_BYTES) . '.';
    }
}
