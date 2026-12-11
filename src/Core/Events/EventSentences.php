<?php

declare(strict_types=1);

namespace App\Core\Events;

use App\Core\Utils\ResultHandler;

/**
 * A warning's or an error's log line as whole sentences for its Events row.
 *
 * A failure's first line is often a summary without its period, such as a file report's "The
 * release group of this file could not be read", and {@see ResultHandler} folds each cause into
 * the line after {@see ResultHandler::CAUSE_JOIN}. A log file keeps both as they are, but the
 * Events page shows a row's lines on one line, so a summary ran into the line after it and the
 * person read the joining text. Here each line and each cause ends a sentence before the next
 * one starts, and a line that ends with a colon leads into the next line instead.
 */
final class EventSentences
{
    /** A sentence's last mark, before any closing quotes or brackets. */
    private const string ENDED = '/[.!?…]["\'’”)\]]*$/u';

    private function __construct() {}

    /**
     * The message as whole sentences, in their order, with each line break kept and each cause
     * after its own space. A message of one line with no cause is returned as it is, because
     * nothing runs into it. A line break inside a double-quoted name, as in a file name that
     * holds one, adds no period, so the name stays as it was.
     */
    public static function of(string $message): string
    {
        if (!str_contains($message, "\n") && !str_contains($message, ResultHandler::CAUSE_JOIN)) {
            return $message;
        }

        $text = '';
        foreach (explode("\n", $message) as $line) {
            foreach (explode(ResultHandler::CAUSE_JOIN, $line) as $index => $part) {
                $part = trim($part);
                if ($part === '') {
                    continue;
                }
                $separator = $index === 0 ? "\n" : ' ';
                $text = match (true) {
                    $text === ''                            => $part,
                    substr_count($text, '"') % 2 === 1      => $text . $separator . $part,
                    str_ends_with($text, ':') && $index === 0 => $text . $separator . $part,
                    default                                 => self::ended($text) . $separator . $part,
                };
            }
        }

        return self::ended($text);
    }

    /**
     * The sentence with its last mark: as it is when it has one, with a period in place of a
     * closing colon, comma, or semicolon, and with a period added otherwise.
     */
    public static function ended(string $sentence): string
    {
        $sentence = rtrim($sentence);
        if ($sentence === '' || preg_match(self::ENDED, $sentence) === 1) {
            return $sentence;
        }

        return rtrim($sentence, ':,;') . '.';
    }
}
