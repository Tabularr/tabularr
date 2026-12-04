<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Config\Config;
use App\Core\Net\IpRange;
use App\Web\Http\Request;

/**
 * Says whether this request reached the app unencrypted from outside the local network.
 *
 * Such a visitor sends its password and session cookie across networks nobody here controls.
 * A local visitor, one inside `security_allowed_networks` and a tailnet visitor are left out,
 * because their path is the operator's own network or already encrypted. A request a proxy
 * nobody listed relayed is left out too, since its own health row names that proxy. It reads
 * the policy fresh on every call, for the reason {@see AuthPolicy} gives.
 */
final readonly class PlainHttpVisitor
{
    public function __construct(
        private AuthPolicyFactory $authPolicyFactory,
        private Config            $config,
    ) {}

    /** Whether this request arrived over HTTPS, directly or through a trusted proxy. */
    public function requestIsEncrypted(): bool
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;

        return ForwardedProto::isHttps($server, $this->authPolicyFactory->current()->trustedProxies);
    }

    /**
     * The scheme, host, and port this browser opened Tabularr at, from the request's Host header,
     * or '' when the request names no host.
     */
    public function browserAddress(Request $request): string
    {
        $host = trim((string) $request->getHeader('Host', ''));

        return $host === '' ? '' : ($this->requestIsEncrypted() ? 'https://' : 'http://') . $host;
    }

    /** Whether this request came from outside the local network over plain HTTP. */
    public function servesThisRequestInClear(): bool
    {
        $policy = $this->authPolicyFactory->current();

        return self::servesInClearUnder(
            $policy,
            $this->authPolicyFactory->clientAddress($policy),
            $this->config->getSecurityAllowedNetworks(),
        );
    }

    /**
     * The same answer for a caller that already holds this request's policy and client, so
     * it reads nothing twice.
     */
    public static function servesInClearUnder(AuthPolicy $policy, ClientAddress $client, string $allowedNetworks): bool
    {
        /** @var array<string, mixed> $server */
        $server = $_SERVER;

        return self::isOutsideInClear(
            $client,
            ForwardedProto::isHttps($server, $policy->trustedProxies),
            IpRange::parseList($allowedNetworks),
        );
    }

    /**
     * The rule itself, on explicit values.
     *
     * @param list<string> $allowedNetworks
     */
    public static function isOutsideInClear(ClientAddress $client, bool $encrypted, array $allowedNetworks): bool
    {
        if ($encrypted || $client->forwardedByUntrustedPeer || $client->forwardedAddressUnreadable || $client->ip === '' || $client->isLocal()) {
            return false;
        }

        // A block covering every address is ignored, as NetworkAccessGuard ignores it.
        $allowedNetworks = array_values(array_filter(
            $allowedNetworks,
            static fn(string $block): bool => !IpRange::coversEveryAddress($block),
        ));

        return !$client->isInside([...$allowedNetworks, IpRange::TAILSCALE_BLOCK]);
    }
}
