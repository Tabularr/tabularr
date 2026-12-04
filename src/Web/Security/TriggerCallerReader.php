<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Core\Net\IpRange;
use App\Core\Net\ThisMachineNames;
use App\Tasks\Triggers\TriggerCaller;
use App\Web\Http\Request;

/**
 * Reads where a request to a trigger came from, for the health list's count of refused calls.
 *
 * Near is what {@see NetworkAccessGuard} serves as local, and this machine's own addresses. A
 * request whose address may stand for any visitor is nobody's: one an unlisted proxy passed on,
 * one through the container runtime's relay, and one through a relay on this computer. So is a
 * browser's, because a web page anywhere can have a browser on the local network send it.
 */
final readonly class TriggerCallerReader
{
    public function __construct(
        private AuthPolicyFactory $authPolicyFactory,
        private Config            $config,
        private LoopbackRelay     $loopbackRelay,
        private ThisMachineNames  $thisMachine,
    ) {}

    public function read(Request $request): TriggerCaller
    {
        $client = $this->authPolicyFactory->clientAddress($this->authPolicyFactory->current());
        if ($client->ip === '' || $client->forwardedByUntrustedPeer || $client->forwardedAddressUnreadable || $client->relayedByRuntime
            || $this->isBrowser($request) || $this->loopbackRelay->foreignHostOf($request, $client) !== null) {
            return new TriggerCaller();
        }

        $allowed = array_values(array_filter(
            IpRange::parseList($this->config->getSecurityAllowedNetworks()),
            static fn(string $block): bool => !IpRange::coversEveryAddress($block),
        ));

        return new TriggerCaller(
            LoginRateLimiter::bucket($client->ip),
            $client->isLocal() || $client->isInside($allowed) || $this->thisMachine->names($client->ip),
        );
    }

    /**
     * Whether a browser sent the request. A page cannot change the browser's `User-Agent`
     * without a preflight, which the hooks never answer. PowerShell names itself like a
     * browser, and a script in it is a real caller.
     */
    private function isBrowser(Request $request): bool
    {
        if (trim((string) $request->getHeader('Sec-Fetch-Site', '')) !== '' || trim((string) $request->getHeader('Origin', '')) !== '') {
            return true;
        }
        $agent = trim((string) $request->getHeader('User-Agent', ''));

        return str_starts_with($agent, 'Mozilla/') && !str_contains($agent, 'PowerShell/');
    }
}
