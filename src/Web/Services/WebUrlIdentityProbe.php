<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Connections\Registry\ConnectionWebIdentityRegistry;
use App\Connections\Registry\WebUrlIdentityVerdict;

/**
 * Asks whether a Web URL leads to the KIND of service the connection says it is.
 *
 * This is advisory and never blocks a save. {@see WebUrlValidator} checks the one thing
 * that is always knowable, that a browser could follow the string, and that check is the
 * enforcement. This one calls the URL, so its failures are not authoritative. The Web URL
 * is the address the user reaches the service by, and it can resolve only on their LAN,
 * only through a VPN, or only from the machine in front of them. The server this app runs
 * on may have no route to it, and that is not a misconfiguration.
 *
 * So there are three outcomes rather than two.
 *
 *  - Confirmed: it answered, and it answered as the right service.
 *  - Mismatch: it answered, and it is something else. This is the finding worth having,
 *    because an Emby connection whose Web URL points at Jellyfin produces links that open
 *    the wrong server and nothing else in the app notices.
 *  - Unknown: it could not be reached, or answered in a way that names nothing. It is said
 *    plainly as a failure to check from here, and never as a fault.
 *
 * A 401 or 403 counts as reached. The service is there and wants a credential this probe
 * was not given, because a web URL is routinely behind a proxy that authenticates, and this
 * probe must not call something the wrong service from an auth response.
 *
 * Each type's request and reading of the answer is its adapter's
 * {@see \App\Connections\Registry\ConnectionWebIdentity}.
 */
class WebUrlIdentityProbe
{
    public function __construct(
        private readonly ConnectionWebIdentityRegistry $identities,
    ) {}

    /**
     * @return array{verdict: WebUrlIdentityVerdict, message: string}
     */
    public function check(string $webUrl, string $type, #[\SensitiveParameter] string $apiKey = ''): array
    {
        $url = rtrim(trim($webUrl), '/');
        $type = strtolower(trim($type));
        $identity = $this->identities->forType($type);
        if ($url === '' || $identity === null) {
            // A type with no identity check has nothing to compare against, so this says
            // nothing rather than inventing a verdict.
            return ['verdict' => WebUrlIdentityVerdict::Unknown, 'message' => ''];
        }

        return $identity->check($type, $url, trim($apiKey));
    }
}
