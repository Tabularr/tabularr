<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Utils\Json;

/** Encodes JSON response headers, with each byte that is not UTF-8 as U+FFFD. */
final class JsonResponseHeader
{
    /**
     * Names the events whose rows an answer carries in its body, which app/htmx-trigger-body adds
     * to each event's detail before any listener reads it.
     */
    public const string BODY_HEADER = 'X-Trigger-Body';

    /**
     * Header values travel as bytes that a browser reads as Latin-1, so non-ASCII text goes as
     * `\u` escapes, which keeps a name such as "Amélie" whole when HTMX parses the header.
     */
    private const int FLAGS = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * Omits an unencodable header and logs the failure.
     * An absent header leaves the client alone, while an empty header asks it to parse invalid JSON.
     */
    public static function apply(Response $response, mixed $payload, LoggerInterface $logger, string $name = 'HX-Trigger'): Response
    {
        $encoded = Json::encodeValue($payload, self::FLAGS);
        if ($encoded === null) {
            $logger->error('Could not encode response header ' . LogText::name($name) . ': ' . json_last_error_msg() . '.', LogCategory::forClass(self::class));
            return $response;
        }

        return $response->withHeader($name, $encoded);
    }

    /**
     * An empty answer that fires `$event` after its swap, with the run in the header and the rows
     * in the body.
     *
     * A header that names every file of a selection grows with it, and a proxy in front of
     * Tabularr refuses an answer whose headers pass its buffer, 4 or 8 KB for nginx by default,
     * while a browser refuses one past 256 KB. So `$run` holds only what does not grow with the
     * rows, such as the job ID and a count, and `$rows` the lists of files, names, and folders,
     * which go as JSON in the body. The page swaps nothing from the body, so the dialog closes
     * as it would on an empty answer.
     *
     * @param array<string, mixed> $run
     * @param array<string, mixed> $rows
     */
    public static function withRowsInBody(string $event, array $run, array $rows, LoggerInterface $logger): Response
    {
        return self::eventsWithRowsInBody([$event => $run], [$event => $rows], $logger);
    }

    /**
     * {@see withRowsInBody()} for an answer that fires several events, each named in `$run` with
     * what does not grow with the rows, and in `$rows` with its lists. When the rows cannot be
     * encoded the answer keeps the run, so the page still follows it and the table reads its
     * rows again over its live updates.
     *
     * @param array<string, array<string, mixed>> $run
     * @param array<string, array<string, mixed>> $rows
     */
    public static function eventsWithRowsInBody(array $run, array $rows, LoggerInterface $logger): Response
    {
        $name = 'HX-Trigger-After-Swap';
        $body = Json::encodeDisplayValue($rows);
        if ($body === null) {
            $logger->error('Could not encode the rows of ' . LogText::name(implode(', ', array_keys($rows))) . ': ' . json_last_error_msg() . '.', LogCategory::forClass(self::class));

            return self::apply(Response::html(''), $run, $logger, $name);
        }

        return self::apply(new Response($body, 200, ['Content-Type' => 'application/json; charset=UTF-8', self::BODY_HEADER => implode(', ', array_keys($rows))]), $run, $logger, $name);
    }
}
