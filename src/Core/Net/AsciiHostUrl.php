<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * Writes a URL's host in its ASCII form, the form libcurl is handed.
 *
 * A connection's address and a webhook's URL are used as typed, so a host such as
 * `plëx.home.arpa` can reach {@see \App\Core\Http\HttpClient}. The Linux runtime's libcurl
 * is built without libidn2, and without a conversion it looks the UTF-8 bytes up as they
 * are, which no DNS server answers. ICU's UTS #46 mapping, which ext-intl carries on every
 * platform, gives the same `xn--` form libidn2 and a browser give.
 *
 * The class is static and dependency-free, the same shape as {@see UrlRedactor}.
 */
final class AsciiHostUrl
{
    /**
     * The URL with its host in ASCII.
     *
     * A percent-encoded host is decoded first, because curl decodes it before its lookup. A URL
     * whose host is already ASCII comes back unchanged, and so do an IPv6 literal and a host
     * ICU refuses, which curl then fails to resolve as it would any other wrong name. Only the
     * host changes. A path, query or userinfo keeps its bytes.
     */
    public static function of(string $url): string
    {
        if (preg_match('/[\x80-\xFF%]/', $url) !== 1) {
            return $url;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || str_starts_with($host, '[')) {
            return $url;
        }
        $name = rawurldecode($host);
        if (preg_match('/[\x80-\xFF]/', $name) !== 1) {
            return $url;
        }
        $ascii = idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        if ($ascii === false) {
            return $url;
        }

        $authority = '~^([A-Za-z][A-Za-z0-9+.-]*://(?:[^@/?#]*@)?)' . preg_quote($host, '~') . '~';
        $converted = preg_replace_callback($authority, static fn(array $match): string => $match[1] . $ascii, $url, 1);

        return $converted ?? $url;
    }

    /**
     * The name curl looks a host up by: percent-decoded, in its ASCII form, in lower case and
     * without a trailing dot. A name ICU refuses comes back decoded and in lower case.
     *
     * A decision about the host a request reaches reads this rather than the host as typed,
     * because `discord%2Ecom` and a fullwidth `ｄiscord.com` both reach discord.com.
     */
    public static function lookupName(string $host): string
    {
        $name = rawurldecode($host);
        if (preg_match('/[\x80-\xFF]/', $name) === 1) {
            $ascii = idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
            if ($ascii !== false) {
                $name = $ascii;
            }
        }

        return rtrim(strtolower($name), '.');
    }
}
