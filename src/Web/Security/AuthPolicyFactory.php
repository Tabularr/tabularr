<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Core\Net\IpRange;

/**
 * Builds the per-request {@see AuthPolicy} from the freshly-hydrated {@see Config}.
 *
 * It is split from the value object so the policy stays a plain constructible value in
 * tests while the half that reads Config is the injectable service. Call {@see current()}
 * per request and never cache its result on a long-lived object. See the note on
 * {@see AuthPolicy}.
 */
final readonly class AuthPolicyFactory
{
    public function __construct(
        private Config          $config,
        private RelayedVisitors $relayedVisitors = new RelayedVisitors(),
    ) {}

    public function current(): AuthPolicy
    {
        return new AuthPolicy(
            method            : AuthMethod::fromSetting($this->config->getSecurityAuthenticationMethod()),
            requirement       : AuthRequirement::fromSetting($this->config->getSecurityAuthenticationRequired()),
            trustedProxies    : IpRange::parseList($this->config->getSecurityTrustedProxies()),
            idleTimeoutMinutes: $this->config->settingInt('security.session_idle_minutes'),
            maxAgeDays        : $this->config->settingInt('security.session_max_age_days'),
            networkAccess     : NetworkAccess::fromSetting($this->config->getSecurityNetworkAccess()),
        );
    }

    /** Whether this request's direct peer is one of the saved trusted proxies, which may forward any host name. */
    public function peerIsTrustedProxy(): bool
    {
        $trusted = IpRange::parseList($this->config->getSecurityTrustedProxies());

        return $trusted !== [] && IpRange::matchesAny($this->clientAddressUnder($trusted)->peerIp, $trusted);
    }

    /** The client address for this request, resolved under the given trust policy. */
    public function clientAddress(AuthPolicy $policy): ClientAddress
    {
        return $this->clientAddressUnder($policy->trustedProxies);
    }

    /**
     * The client address for this request under a trusted-proxy list that may not be saved yet.
     *
     * @param list<string> $trustedProxies
     */
    public function clientAddressUnder(array $trustedProxies): ClientAddress
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;

        $address = ClientAddress::fromGlobals($server, $trustedProxies);

        // The peer, and not the resolved client. Trusting the relay would otherwise let any
        // visitor choose a local address by sending a forwarded header.
        return new ClientAddress(
            $address->ip,
            $address->peerIp,
            $address->forwardedByUntrustedPeer,
            $this->relayedVisitors->isRelayed($address->peerIp),
            $address->forwardedAddressUnreadable,
        );
    }
}
