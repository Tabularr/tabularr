<?php

declare(strict_types=1);

namespace PresetSite\GitHub;

use CurlHandle;
use SensitiveParameter;

/**
 * Sends requests with PHP's curl: over HTTPS alone, to the one address asked for, and with a limit
 * on the time and on the size of the answer.
 */
final readonly class CurlTransport implements HttpTransport
{
    private const int CONNECT_SECONDS = 5;

    /**
     * @param int $seconds  How long an answer may take.
     * @param int $maxBytes How large an answer may be.
     */
    public function __construct(
        private int $seconds = 10,
        private int $maxBytes = 262_144,
    ) {}

    public function send(string $method, string $url, #[SensitiveParameter] array $headers, #[SensitiveParameter] string $body): ?HttpReply
    {
        if ($url === '' || $method === '') {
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
            CURLOPT_TIMEOUT        => $this->seconds,
            CURLOPT_WRITEFUNCTION  => function (CurlHandle $curl, string $bytes) use (&$text): int {
                $text .= $bytes;

                // Any other count than the one given stops the transfer.
                return strlen($text) > $this->maxBytes ? -1 : strlen($bytes);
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
