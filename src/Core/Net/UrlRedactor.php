<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * Strips credentials out of a URL before it is written anywhere durable.
 *
 * It is the one authority for a URL that is about to be logged. Secrets reach a URL by
 * design: Servarr accepts `?apikey=` for clients that cannot set a header, through
 * {@see \App\Connections\Servarr\Cover\ServarrCoverClient}, and Plex accepts `?X-Plex-Token=`.
 * A sender may still put an app token in `?token=`, which {@see \App\Web\Api\ApiAuthGuard}
 * refuses. Each of those URLs flows into {@see \App\Core\Http\HttpClient}, which logs the request line, so without
 * redaction a live API key sits in plaintext in `logs/` and repeats on every retry. A backup's
 * download address carries its ticket in `?ticket=`, and the line that names a slow request logs
 * the address a browser asked for, so the ticket is a secret here too. Logs are the artifact an
 * operator pastes into a bug report.
 *
 * Redaction happens at the log call and never at the source, because the URL that goes on
 * the wire keeps its credential and sanitizing it earlier would break the request.
 * `LoggedUrlMustBeRedactedRule` enforces the sink side.
 *
 * The class is static and dependency-free with no DI registration, the same shape as
 * {@see IpRange} and {@see \App\Config\SettingsRegistry}.
 */
final class UrlRedactor
{
    /** What replaces a secret value. Fixed-width so it never looks like a real key. */
    public const string PLACEHOLDER = '[redacted]';

    /**
     * Query-parameter names whose value is a credential, lowercased.
     *
     * A name matches whole rather than as a substring. `key` is here because Servarr and
     * Plex both use it bare, and a substring match would also take `sort_key`, `cache_key`
     * and `rating_key`, which are identifiers that make a log line useful and are not secret.
     *
     * @var list<string>
     */
    private const array SECRET_PARAMS = [
        '_csrf',
        'apikey',
        'api_key',
        'access_token',
        'auth',
        'authorization',
        'key',
        'passwd',
        'password',
        'pwd',
        'secret',
        'session',
        'sig',
        'signature',
        'ticket',
        'token',
        'x-plex-token',
        'x_plex_token',
        'plextoken',
    ];

    /** A JSON key that names a credential, whatever stands around the word. */
    private const string CREDENTIAL_KEY = '[\w-]*(?:api[_-]?key|token|password|passwd|passphrase|secret|jwt)[\w-]*';

    /**
     * What {@see redactText()} looks for, and what it leaves. A JSON value is matched whole and
     * only when it is a string, so a redacted document stays JSON. A value inside a JSON string
     * has its quotes escaped, and group 1 holds how deep.
     *
     * @var array<string, string>
     */
    private const array CREDENTIAL_SHAPES = [
        // Headers.
        '~(?:(?<![a-z0-9_-])|(?<=\\\\[nrt]))((?:Authorization["\']?[ \t]*:[ \t]*["\']?(?:Bearer|Basic|Token)[ \t]+|(?:X-Api-Key|X-(?:Plex|Emby|MediaBrowser)-Token)["\']?[ \t]*:[ \t]*["\']?))(?!\[redacted\])[^\s,;"\'\\\\]+~i' => '$1' . self::PLACEHOLDER,
        '~\b((?:set-)?cookie:[ \t]*)[^\r\n"\\\\]+~i' => '$1' . self::PLACEHOLDER,
        '~\b(Token=)(\\\\*)"(?:(?!\2").)*\2"~i' => '$1$2"' . self::PLACEHOLDER . '$2"',
        // JSON, and JSON inside a JSON string.
        '~"(' . self::CREDENTIAL_KEY . ')"([ \t]*:[ \t]*)"(?:[^"\\\\]|\\\\.)*+"~is' => '"$1"$2"' . self::PLACEHOLDER . '"',
        '~(\\\\+)"(' . self::CREDENTIAL_KEY . ')\1"([ \t]*:[ \t]*)\1"(?:(?!(?<!\\\\)\1").)*+\1"~is' => '$1"$2$1"$3$1"' . self::PLACEHOLDER . '$1"',
        // A pair, and a pair whose value is quoted.
        '~(?<![a-z0-9_%-])((?:api[_-]?key|token|x-(?:plex|emby|mediabrowser)-token|(?:access|auth|refresh|user)[_-]?token|client[_-]?secret|password|passwd|secret)=)(["\'])(?:(?!\2)[^\r\n])*\2~i' => '$1$2' . self::PLACEHOLDER . '$2',
        '~(?<![a-z0-9_%-])((?:api[_-]?key|token|x-(?:plex|emby|mediabrowser)-token|(?:access|auth|refresh|user)[_-]?token|client[_-]?secret|password|passwd|secret)=)[^\s&#<>"\'`\\\\]+~i' => '$1' . self::PLACEHOLDER,
        '~\b(MERCURE_\w*(?:JWT|KEY)\w*=)[^\s"\'\\\\]+~' => '$1' . self::PLACEHOLDER,
        // XML.
        '~(<(?:api_?key|auth_?token|token|password)>)[^<]+~i' => '$1' . self::PLACEHOLDER,
        // A Discord webhook carries its token in the path. An API token of this app and a JWT
        // are recognized by their own shape, whose lengths are bounded so a long line costs little.
        '~(/api(?:\\\\?/v\d+)?\\\\?/webhooks\\\\?/\d+\\\\?/)[\w-]+~i' => '$1' . self::PLACEHOLDER,
        '~\b(tbr_)[A-Za-z0-9_-]{16,}~' => '$1' . self::PLACEHOLDER,
        '~(?<![\w-])(eyJ)[\w-]{8,4096}\.[\w-]{4,8192}\.[\w-]{8,1024}~' => '$1' . self::PLACEHOLDER,
    ];

    /**
     * Returns the URL with every credential-bearing query value, any userinfo password, and
     * any key a path names replaced by {@see PLACEHOLDER}.
     *
     * It rewrites the string in place rather than round-tripping through `parse_url()` and
     * `http_build_query()`, because that pair re-encodes and reorders what it touches. The
     * logged URL stays copy-pasteable and stays identical to the URL that went on the wire.
     */
    public static function redact(string $url): string
    {
        return SecretPath::redact(self::redactQuery(self::redactKeyPath(self::redactUserInfo($url))));
    }

    /**
     * Returns the scheme, host, and port of a URL, without its user information, path, query, or
     * fragment, or an empty string for a URL with no host. A URL with no scheme reads as `http`.
     *
     * A trigger's webhook URL names the trigger in its path, so a sentence that says which
     * address an app called names this rather than the whole URL.
     */
    public static function origin(string $url): string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['host'] ?? '') === '') {
            return '';
        }

        return ($parts['scheme'] ?? 'http') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * Returns the text with every copy of the URL replaced by its {@see origin()}, which is how an
     * app's own words that quote a trigger's webhook URL name only the address. A URL with no host
     * leaves the text as it is.
     */
    public static function originIn(string $text, string $url): string
    {
        $origin = self::origin($url);

        return $origin === '' ? $text : str_replace($url, $origin, $text);
    }

    /** Redacts URL credentials, credential headers, query values and known secrets in diagnostic text. */
    public static function redactText(string $text, #[\SensitiveParameter] string ...$secrets): string
    {
        $redacted = preg_replace_callback(
            '~[a-z][a-z0-9+.-]*:(?://|\\\\/\\\\/)(?:\\\\/|[^\s<>"\'`\\\\])+~i',
            static function (array $match): string {
                $escaped = str_contains($match[0], '\\/');
                $url = str_replace('\\/', '/', $match[0]);
                $safeUrl = self::redact($url);
                return $escaped ? str_replace('/', '\\/', $safeUrl) : $safeUrl;
            },
            $text,
        ) ?? $text;

        $redacted = preg_replace(
            array_keys(self::CREDENTIAL_SHAPES),
            array_values(self::CREDENTIAL_SHAPES),
            $redacted,
        ) ?? $redacted;
        $redacted = SecretPath::redact($redacted);

        $replacements = [];
        foreach ($secrets as $secret) {
            if ($secret === '') {
                continue;
            }
            $replacements[$secret] = self::PLACEHOLDER;
            $replacements[rawurlencode($secret)] = self::PLACEHOLDER;
            $replacements[urlencode($secret)] = self::PLACEHOLDER;
        }

        return strtr($redacted, $replacements);
    }

    /**
     * Redacts diagnostic text with credentials from the request URL and headers.
     * @param array<int, string> $headers
     */
    public static function redactHttpMessage(string $message, string $url, #[\SensitiveParameter] array $headers = []): string
    {
        $secrets = [];
        $parts = parse_url($url);
        if (is_array($parts)) {
            $secrets[] = rawurldecode($parts['pass'] ?? '');
            foreach (explode('&', $parts['query'] ?? '') as $pair) {
                $eq = strpos($pair, '=');
                if ($eq !== false && in_array(strtolower(urldecode(substr($pair, 0, $eq))), self::SECRET_PARAMS, true)) {
                    $secrets[] = urldecode(substr($pair, $eq + 1));
                }
            }
        }

        foreach ($headers as $header) {
            $colon = strpos($header, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtolower(trim(substr($header, 0, $colon)));
            if (!in_array($name, ['x-api-key', 'x-emby-token', ...self::SECRET_PARAMS], true)) {
                continue;
            }
            $value = trim(substr($header, $colon + 1));
            $secrets[] = $value;
            if ($name === 'authorization') {
                if (preg_match('/^Bearer\s+(.+)$/i', $value, $match) === 1) {
                    $secrets[] = $match[1];
                } elseif (preg_match('/\bToken="([^"]*)"/i', $value, $match) === 1) {
                    $secrets[] = $match[1];
                }
            }
        }

        return self::redactText($message, ...$secrets);
    }

    /**
     * Redacts the password half of `scheme://user:password@host`.
     *
     * The username stays intact, because it identifies which account made the call, which is
     * why the line is logged.
     */
    private static function redactUserInfo(string $url): string
    {
        $schemeEnd = strpos($url, '://');
        if ($schemeEnd === false) {
            return $url;
        }

        $authorityStart = $schemeEnd + 3;
        // The authority ends at the first '/', '?' or '#'. An '@' after any of those is
        // inside the path or query and is not userinfo.
        $authorityEnd = strcspn($url, '/?#', $authorityStart) + $authorityStart;
        $at = strrpos(substr($url, $authorityStart, $authorityEnd - $authorityStart), '@');
        if ($at === false) {
            return $url;
        }

        $userInfo = substr($url, $authorityStart, $at);
        $colon = strpos($userInfo, ':');
        if ($colon === false) {
            return $url;
        }

        return substr($url, 0, $authorityStart + $colon + 1)
            . self::PLACEHOLDER
            . substr($url, $authorityStart + $at);
    }

    /** Redacts the API key Jellyfin and Emby take in the path of a delete, `/Auth/Keys/{key}`. */
    private static function redactKeyPath(string $url): string
    {
        return preg_replace('~^([^?#]*/Auth/Keys/)[^/?#]+~i', '${1}' . self::PLACEHOLDER, $url) ?? $url;
    }

    private static function redactQuery(string $url): string
    {
        $queryStart = strpos($url, '?');
        if ($queryStart === false) {
            return $url;
        }

        // A fragment is not part of the query, and everything after '#' stays verbatim.
        $fragmentStart = strpos($url, '#', $queryStart);
        $query = $fragmentStart === false
            ? substr($url, $queryStart + 1)
            : substr($url, $queryStart + 1, $fragmentStart - $queryStart - 1);

        $pairs = explode('&', $query);
        foreach ($pairs as $i => $pair) {
            $eq = strpos($pair, '=');
            if ($eq === false) {
                continue;   // a valueless flag carries nothing to leak
            }
            $name = strtolower(urldecode(substr($pair, 0, $eq)));
            if (in_array($name, self::SECRET_PARAMS, true)) {
                $pairs[$i] = substr($pair, 0, $eq + 1) . self::PLACEHOLDER;
            }
        }

        return substr($url, 0, $queryStart + 1)
            . implode('&', $pairs)
            . ($fragmentStart === false ? '' : substr($url, $fragmentStart));
    }
}
