<?php

declare(strict_types=1);

namespace FeedbackSite\Inbox;

use CurlHandle;
use SensitiveParameter;

/**
 * Sends requests with PHP's curl: over HTTPS alone, to the one address asked for, and with a limit on
 * the time and on the size of the answer.
 */
final readonly class CurlTransport implements HttpTransport
{
    private const int CONNECT_SECONDS = 5;

    private const int SECONDS = 10;

    private const int MAX_BYTES = 262_144;

    public function send(string $method, string $url, #[SensitiveParameter] array $headers, #[SensitiveParameter] string $body): ?HttpReply
    {
        if ($url === '' || $method === '' || !function_exists('curl_init')) {
            return null;
        }
        $curl = curl_init();
        $text = '';
        curl_setopt_array($curl, [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_PROTOCOLS_STR  => 'https',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY          => '',
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_SECONDS,
            CURLOPT_TIMEOUT        => self::SECONDS,
            CURLOPT_WRITEFUNCTION  => static function (CurlHandle $curl, string $bytes) use (&$text): int {
                $text .= $bytes;

                // Any other count than the one given stops the transfer.
                return strlen($text) > self::MAX_BYTES ? -1 : strlen($bytes);
            },
        ]);
        if ($body !== '') {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $done   = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return $done === false || !is_int($status) ? null : new HttpReply($status, $text);
    }
}
