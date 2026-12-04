<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

/**
 * The messages as a CSV file a spreadsheet opens as text.
 *
 * The file starts with UTF-8's byte order mark, which is how Excel knows the encoding and keeps every
 * accent. A cell that starts with a character a spreadsheet reads as the start of a formula gets an
 * apostrophe before it, so it opens as text and never runs.
 *
 * Excel on a computer whose list separator is a semicolon, as in much of Europe, splits each line at
 * every semicolon and every line break, even inside quotation marks, so each part of a cell after one
 * becomes a cell of its own. Such a part that starts a formula gets the apostrophe too.
 */
final class Csv
{
    /** UTF-8's byte order mark. */
    public const string BOM = "\u{FEFF}";

    public const array HEADINGS = ['Received (UTC)', 'Kind', 'Reply address', 'Tabularr Details', 'Message'];

    /**
     * What starts a formula in Excel, LibreOffice, or Google Sheets, after any spaces and quotation marks:
     * the four marks, their full-width forms, and a tab or a carriage return.
     */
    private const string FORMULA = '/^[\s\x{00A0}\x{3000}"]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]|^[\t\r]/u';

    /**
     * The place after a semicolon or a line break where a part starts a formula, after any spaces on the
     * same line and any quotation marks. A carriage return before a line break is one break with it.
     */
    private const string PART_FORMULA = '/(?:(?<=[;\n])|(?<=\r)(?!\n))(?=(?:[^\S\r\n]|[\x{00A0}\x{3000}"])*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}])/u';

    /** @param list<string> $cells */
    public static function row(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells)) . "\r\n";
    }

    public static function message(Message $message): string
    {
        return self::row([$message->receivedAt, $message->kind->label(), $message->reply, $message->app, $message->message]);
    }

    /** One cell, quoted, with each quotation mark doubled. A byte that is not UTF-8 becomes a question mark. */
    public static function cell(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (preg_match(self::FORMULA, $text) === 1 ? "'" : '') . (string) preg_replace(self::PART_FORMULA, "'", $text);

        return '"' . str_replace('"', '""', $text) . '"';
    }
}
