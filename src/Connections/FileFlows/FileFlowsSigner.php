<?php

declare(strict_types=1);

namespace App\Connections\FileFlows;

/**
 * Signs a FileFlows API request with the API token, which is never sent itself.
 *
 * The signature is the lower-case hex HMAC-SHA256, keyed by the token, of
 * `{METHOD}:{path}:{timestamp}:{nonce}:{bodyHash}`. The path is URL-decoded and carries no
 * query string. FileFlows refuses a timestamp more than 5 minutes from its own clock and a nonce
 * it has seen, each with a 401 that states the reason. Measured on FileFlows 26.10.9 on
 * 2026-10-28.
 */
final class FileFlowsSigner
{
    /**
     * The three headers that sign a request without a body.
     *
     * @return list<string>
     */
    public static function headers(string $method, string $path, #[\SensitiveParameter] string $token, int $timestamp, string $nonce): array
    {
        $signedPath = rawurldecode(explode('?', $path, 2)[0]);
        $stringToSign = strtoupper($method) . ':' . $signedPath . ':' . $timestamp . ':' . $nonce . ':';

        return [
            'X-Timestamp: ' . $timestamp,
            'X-Nonce: ' . $nonce,
            'X-Signature: ' . hash_hmac('sha256', $stringToSign, $token),
        ];
    }

    /**
     * The headers for a request sent now, with a fresh nonce.
     *
     * @return list<string>
     */
    public static function headersNow(string $method, string $path, #[\SensitiveParameter] string $token): array
    {
        return self::headers($method, $path, $token, time(), bin2hex(random_bytes(16)));
    }
}
