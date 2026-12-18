<?php

declare(strict_types=1);

namespace App\Core\Events;

use App\Core\Files\FileSystemFailureWords;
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
 *
 * A row also says each fact once and leaves the request to the log file. A failed read of a
 * connection carries a brief sentence, such as "Lab Jellyfin did not answer.", whose cause says
 * the same with the address and the reason, and whose request line ends with the method, the
 * address of the request, and the transfer library's or the service's own words, as
 * `ConnectionFailure::requestLine()` writes them. A part whose every word its cause repeats gives
 * way to the cause, and a request's method and address end the part they start, so the row reads
 * "Lab Jellyfin did not answer at 192.168.1.142:8096; nothing is accepting connections there."
 */
final class EventSentences
{
    /** A sentence's last mark, before any closing quotes or brackets. */
    private const string ENDED = '/[.!?…]["\'’”)\]]*$/u';

    /**
     * The request a request line ends with: an HTTP method, a space, and an absolute address,
     * then the transfer library's or the service's words up to the end of the part.
     */
    private const string REQUEST = '/(?:^|\s)(?:GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS) [a-z][a-z0-9+.-]*:\/\/\S.*$/su';

    /**
     * A sentence or the end of one that sends the reader to the Events page, as a Tasks page row
     * writes "The Events page says why." and a failure "..., and the Events page says why.".
     */
    private const string POINTER = '/(?:,? and the (?:log on the )?Events page says why(?=[.!?]|$)| ?The (?:log on the )?Events page says why\.)/u';

    private function __construct() {}

    /**
     * The message as whole sentences, in their order, with each line break kept and each cause
     * after its own space. A message of one line with no cause is returned as it is, because
     * nothing runs into it, but without a request it ends with. A message that is nothing but a
     * request is returned whole, so the row is never empty. A line break inside a double-quoted
     * name, as in a file name that holds one, adds no period, so the name stays as it was.
     */
    public static function of(string $message): string
    {
        if (!str_contains($message, "\n") && !str_contains($message, ResultHandler::CAUSE_JOIN)) {
            $sentence = self::plain($message);

            return $sentence === '' ? $message : $sentence;
        }

        $text = '';
        foreach (explode("\n", $message) as $line) {
            $parts = array_map(self::plain(...), explode(ResultHandler::CAUSE_JOIN, $line));
            foreach ($parts as $index => $part) {
                if ($part === '' || self::repeatedBy($part, $parts[$index + 1] ?? '')) {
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

        return $text === '' ? $message : self::ended($text);
    }

    /**
     * The part as a person reads it on the Events page: without the request a request line ends
     * with, without a sentence that sends the reader to the Events page, where the reader is
     * already, and with a failure in the transfer engine's words said as
     * {@see FileSystemFailureWords} says it, because the log line keeps the engine's words.
     */
    private static function plain(string $part): string
    {
        $part = (string) preg_replace(self::POINTER, '', self::withoutRequest($part));

        return trim(FileSystemFailureWords::inText($part));
    }

    /** The part without the request a request line ends with, trimmed. */
    private static function withoutRequest(string $part): string
    {
        return trim((string) preg_replace(self::REQUEST, '', $part));
    }

    /**
     * Whether the cause after a part says every word of it again, such as "Lab Plex at
     * 10.0.0.5:32400 refused the token." after "Lab Plex refused the token.", so the row keeps
     * the cause, which says more.
     */
    private static function repeatedBy(string $part, string $cause): bool
    {
        if ($cause === '') {
            return false;
        }
        $words = self::words($part);

        return $words !== [] && array_diff($words, self::words($cause)) === [];
    }

    /** @return list<string> the words of a text, lowercased */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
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
