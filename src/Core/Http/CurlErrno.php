<?php

declare(strict_types=1);

namespace App\Core\Http;

/**
 * Reads a cURL error number for whether the remote host was ever reached.
 *
 * A name that did not resolve, a proxy that did not resolve, a refused connection, a TLS
 * handshake that never completed and a transfer that timed out before anything came back
 * are all the network rather than the server. A connection to the internet would fix each.
 *
 * Every other number happened after the host answered, or was this app's own decision, and
 * says nothing about reachability. `CURLE_ABORTED_BY_CALLBACK` is the one that matters most:
 * it is how a byte cap stops a body, and reading that as an outage would blame the network
 * for an answer that was too large. A certificate that fails verification is also excluded,
 * because the host answered and a connection would not change its certificate.
 */
final class CurlErrno
{
    /** The numbers that mean no server answered. */
    private const array UNREACHED = [
        CURLE_COULDNT_RESOLVE_HOST,
        CURLE_COULDNT_RESOLVE_PROXY,
        CURLE_COULDNT_CONNECT,
        CURLE_SSL_CONNECT_ERROR,
        CURLE_OPERATION_TIMEDOUT,
    ];

    /** The numbers that mean the host answered with a certificate that did not pass its check. */
    private const array CERTIFICATE_REFUSED = [
        CURLE_SSL_PEER_CERTIFICATE,
        CURLE_SSL_CACERT,
        CURLE_SSL_CACERT_BADFILE,
    ];

    /** Whether this cURL error number means the host was never reached. */
    public static function meansUnreached(int $errno): bool
    {
        return in_array($errno, self::UNREACHED, true);
    }

    /**
     * Whether this cURL error number means the host's certificate was refused, which a wrong
     * clock on this computer causes as well as a certificate that is not the host's own.
     */
    public static function meansCertificateRefused(int $errno): bool
    {
        return in_array($errno, self::CERTIFICATE_REFUSED, true);
    }
}
