<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\NameMark;

/**
 * Whether a connection's optional Web URL is a URL a browser can follow.
 *
 * The field is the base of every link that opens a title in Sonarr, Radarr or Plex, and it
 * is accepted as typed. A bare hostname such as `media-server.example.com`, which is what
 * most people write, goes into an `href` unchanged, and a browser reads a string with no
 * scheme as a relative path. That produces links like
 *
 *     http://localhost:7676/media-server.example.com/movie/127544
 *
 * pointing back into this app, at a route that does not exist. Nothing errors at the point
 * of entry. The field produces a broken link days later, and the connection tests fine
 * throughout, because the test uses the address and port and never touches this value.
 *
 * Only one thing is checked: that a browser could resolve the value, meaning an `http` or
 * `https` scheme and a host. Reachability is not checked here, and this class stays that
 * way, because it is the blocking gate the save runs and blocking a save on reachability
 * refuses a URL that resolves only on the user's LAN, only through a VPN, or only from the
 * machine in front of them. All of those are legitimate and none are the app's business.
 * The message says what is wrong and shows the value with a scheme added, because that is
 * almost always the fix.
 *
 * The advisory half, whether this URL leads to a Radarr rather than a Sonarr, lives in
 * {@see WebUrlIdentityProbe}, which runs beside this one while the user types and can only
 * add a note.
 *
 * Every message names the field. "Add http:// or https://" alone is ambiguous in a dialog
 * holding three address-shaped inputs, Address, Base URL Path and Web URL, and reads as the
 * Address above, which is the one field it does not mean.
 */
final class WebUrlValidator
{
    /** The two schemes a link in a page can carry. */
    private const array SCHEMES = ['http', 'https'];

    /**
     * The problem with `$url`, or null when it is fine. An empty value is fine, because
     * the field is optional and blank falls back to the address and port.
     */
    public static function problemWith(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return NameMark::fromStars('The *Web URL* is not one a browser can open. Use the whole address, e.g. https://sonarr.example.com:8989.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme === '') {
            // By far the commonest mistake, and the one with the least helpful symptom,
            // so the message hands back the corrected string rather than describing it.
            return NameMark::fromStars('The *Web URL* needs http:// or https://, because without it a browser reads the URL as a folder ')
                . 'on Tabularr rather than another server. Did you mean https://' . $url . '?';
        }
        if (!in_array($scheme, self::SCHEMES, true)) {
            return NameMark::fromStars('The *Web URL* has to start with http:// or https://, not ') . $scheme . '://.';
        }
        if (trim((string) ($parts['host'] ?? '')) === '') {
            return NameMark::fromStars('The *Web URL* has no server name in it. Use the whole address, e.g. https://sonarr.example.com:8989.');
        }

        return null;
    }
}
