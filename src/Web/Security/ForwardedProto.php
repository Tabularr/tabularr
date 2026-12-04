<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Core\Net\IpRange;
use App\Core\Utils\Cast;

/**
 * The single authority for whether a request reached the app over TLS.
 *
 * `$_SERVER['HTTPS']` is not enough. Behind a terminating reverse proxy the connection
 * the browser made is https while the connection this process sees is http, and the only
 * surviving evidence is the `X-Forwarded-Proto` header. The answer decides the `secure`
 * attribute on the session cookie in {@see \App\Web\WebKernel} and on the Mercure
 * subscriber cookie in {@see \App\Web\Security\MercureSubscriberCookie}. It is
 * derived rather than pinned on, because a Secure cookie on an http:// origin is dropped
 * and this app is served over plain HTTP.
 *
 * The header needs the gate {@see ClientAddress} puts on `X-Forwarded-For`, because any
 * client can send it. docs/SECURITY.md states the rule for the whole app: a forwarded
 * header is believed only when the peer itself matches `security_trusted_proxies`.
 *
 * An ungated read is bounded rather than harmless. The header can only push the answer
 * from false to true, since direct TLS short-circuits ahead of it, and a true on a
 * plain-HTTP origin marks the cookie `Secure`, which makes the browser discard it. The
 * forger breaks only their own session and cannot make a victim's browser send the
 * header, because `X-Forwarded-Proto` is not CORS-safelisted and a cross-site `fetch`
 * setting it is held at a preflight this app never answers. The gate is here because the
 * next copy of the idiom may land somewhere the direction of the lie matters.
 */
final class ForwardedProto
{
    /**
     * Whether the browser reached the app over TLS, under the trust policy in force.
     *
     * @param array<string, mixed> $server   Normally `$_SERVER`.
     * @param list<string>         $trustedProxies CIDR blocks from `security_trusted_proxies`.
     */
    public static function isHttps(array $server, array $trustedProxies): bool
    {
        if (self::isDirectTls($server)) {
            return true;
        }

        if (!self::peerIsTrustedProxy($server, $trustedProxies)) {
            return false;
        }

        return self::forwardedSaysHttps($server);
    }

    /**
     * The same question, asked without the trusted-proxy list.
     *
     * This is the exception, and it has one caller, `WebKernel::isHttpsRequest()`. The
     * config schema refusal asks it before `Bootstrap::initialize()`, where
     * `security_trusted_proxies` is not readable. The session cookie asks it too, so a
     * deployment that terminates TLS at a proxy it has not listed still marks the cookie
     * `Secure`, which is the configuration the attribute exists for.
     *
     * The residual is bounded by the reasoning in this class's docblock. The header can
     * only turn `secure` on, and a session cookie a client made un-sendable to itself is
     * that client's problem. Anything that needs the header for a decision another party
     * can be made to suffer uses {@see isHttps()} and passes the real list.
     *
     * @param array<string, mixed> $server Normally `$_SERVER`.
     */
    public static function isHttpsBeforeTrustPolicyIsReadable(array $server): bool
    {
        return self::isDirectTls($server) || self::forwardedSaysHttps($server);
    }

    /**
     * TLS terminated by this process, in the two spellings SAPIs use.
     *
     * @param array<string, mixed> $server
     */
    private static function isDirectTls(array $server): bool
    {
        $https = strtolower(Cast::toString($server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }

        return strtolower(Cast::toString($server['REQUEST_SCHEME'] ?? '')) === 'https';
    }

    /**
     * @param array<string, mixed> $server
     * @param list<string>         $trustedProxies
     */
    private static function peerIsTrustedProxy(array $server, array $trustedProxies): bool
    {
        if ($trustedProxies === []) {
            return false;
        }

        $peer = IpRange::normalize(Cast::toString($server['REMOTE_ADDR'] ?? ''));

        return $peer !== null && $peer !== '' && IpRange::matchesAny($peer, $trustedProxies);
    }

    /**
     * The left-most hop is the one the browser spoke, which is the scheme being asked
     * about. `X-Forwarded-For` is the other way round, because its left-hand entries are
     * the forgeable half and the right-most honest hop wins. A chain appears only when
     * proxies are chained, and each appends the scheme it received. The RFC 7239
     * `Forwarded` header's `proto=` is read when no `X-Forwarded-Proto` is sent.
     *
     * @param array<string, mixed> $server
     */
    private static function forwardedSaysHttps(array $server): bool
    {
        $chain = trim(Cast::toString($server['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($chain !== '') {
            return strtolower(trim(explode(',', $chain, 2)[0])) === 'https';
        }

        $firstElement = explode(',', Cast::toString($server['HTTP_FORWARDED'] ?? ''), 2)[0];

        return preg_match('/(?:\A|;)\s*proto\s*=\s*"?https"?\s*(?:;|\z)/i', $firstElement) === 1;
    }
}
