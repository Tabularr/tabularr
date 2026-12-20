<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Hears how each request the app's one HTTP client sent ended, for a reader that decides over many
 * requests what no single one of them says, such as whether a service answered any of them well.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
interface HttpAnswerListener
{
    /**
     * A request ended. `$sink` is the stream a streamed answer was written to, whose body the
     * response leaves empty, and a listener that reads it leaves it at the position it had.
     *
     * @param array<int, string> $headers the headers the request was sent with
     * @param HttpResponse $response
     * @param resource|null $sink
     */
    public function heard(string $method, string $url, #[\SensitiveParameter] array $headers, array $response, $sink = null): void;
}
