<?php

declare(strict_types=1);

namespace App\Connections\Jellyfin\Support;

/**
 * The single authority for how this app authenticates to a Jellyfin-family server, meaning
 * Jellyfin or Emby. The API client, the artwork client and the settings connection tester
 * all build their headers here, so the scheme lives in one place rather than three copies
 * of a subtle string.
 *
 * Jellyfin 12.0 removed `X-Emby-Token`. It deprecated the credential transports inherited
 * from Emby, being `X-Emby-Token` and the `api_key` query parameter, and removed them in
 * 12.0. Measured on 2026-08-08 against Jellyfin 12.0.0, with a key that is still valid:
 *
 * | transport                                | Jellyfin 12.0.0 | Emby 4.9.5.0 |
 * |------------------------------------------|-----------------|--------------|
 * | `X-Emby-Token: <key>`                    | 401             | 200          |
 * | `X-MediaBrowser-Token: <key>`            | 401             | not measured |
 * | `?api_key=<key>`                         | 401             | not measured |
 * | `Authorization: MediaBrowser Token="…"`  | 200             | 200          |
 *
 * An upgrade to 12 therefore turns every Jellyfin request this app makes into a 401, and
 * quietly, because a failed page is counted and retried as a full walk rather than raised.
 *
 * Both headers go out rather than only the new one. `MediaBrowser` is the scheme Jellyfin's
 * own docs have recommended for years, and 12.0 removed only the deprecated alternatives,
 * so it is expected to work on a pre-12 server too. That could not be measured here, because
 * the only pre-12 Jellyfin available had already been upgraded and the development host has
 * no container runtime to stand one up.
 *
 * `Authorization: MediaBrowser` is the authority and the only one 12 and later reads.
 * `X-Emby-Token` is a fallback for any pre-12 Jellyfin and for Emby, which has not
 * deprecated it, since it is that product's native scheme.
 *
 * Sending both is measured harmless: Jellyfin 12.0.0 answers 200 on `/System/Info`,
 * `/Items` and `/Library/VirtualFolders` with both present, because an unread header is
 * ignored, and so does Emby. The fallback may be dropped once no pre-12 Jellyfin can be
 * pointed at this app, and nothing else has to change when it is.
 *
 * Sanitizing is required here. The token reaches this class from the stored connection, whose
 * `api_key` is editable through the connections form, so it is user input on a path that
 * builds raw HTTP headers. A CR or LF in it would inject additional headers, and a `"`
 * would break out of the quoted parameter. Both are stripped rather than escaped, because
 * no legitimate key contains them, Jellyfin's and Emby's alike being 32 hex characters, so
 * removing them cannot damage a valid credential or leave a malformed one behind.
 */
final class JellyfinFamilyAuth
{
    /**
     * The credential headers for a Jellyfin or Emby request, or `[]` when no usable token
     * was supplied. A caller that probes an unauthenticated endpoint relies on that empty
     * case to send no credential rather than an empty one.
     *
     * `Accept` is not included, because it differs per caller, being `application/json` for
     * the API and `image/*` for artwork, and this class owns authentication only.
     *
     * @return list<string>
     */
    public static function headers(#[\SensitiveParameter] string $token): array
    {
        $token = self::sanitize($token);
        if ($token === '') {
            return [];
        }

        return [
            'Authorization: MediaBrowser Token="' . $token . '"',
            'X-Emby-Token: ' . $token,
        ];
    }

    /**
     * The `Authorization` header a client sends to sign in to Jellyfin, which names the app and
     * its device, with the session token once there is one.
     *
     * Quick Connect needs it, because Jellyfin refuses a sign-in that names no client.
     */
    public static function clientHeader(string $client, string $deviceId, string $version, #[\SensitiveParameter] string $token = ''): string
    {
        $fields = sprintf(
            'Authorization: MediaBrowser Client="%s", Device="%s", DeviceId="%s", Version="%s"',
            self::sanitize($client),
            self::sanitize($client),
            self::sanitize($deviceId),
            self::sanitize($version),
        );
        $token = self::sanitize($token);

        return $token === '' ? $fields : $fields . ', Token="' . $token . '"';
    }

    /**
     * Strips whitespace, the quote character that delimits the `Token="…"` parameter, and
     * anything that could start a new header line. See the class docblock for why this is
     * a removal rather than an escape.
     */
    private static function sanitize(#[\SensitiveParameter] string $token): string
    {
        return trim(str_replace(['"', '\\', "\r", "\n"], '', $token));
    }
}
