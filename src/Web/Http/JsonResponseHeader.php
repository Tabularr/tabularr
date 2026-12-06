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
}
