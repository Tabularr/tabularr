<?php

declare(strict_types=1);

namespace App\Web\Security;

/**
 * The authentication policy in force for one request: method, scope, trusted proxies.
 *
 * Immutable, and built fresh by {@see AuthPolicyFactory} on every request rather than
 * memoized. Under FrankenPHP worker mode the process outlives the request, so a policy
 * cached on a long-lived object would leave a "disable authentication" save unseen by an
 * already-warm worker, which is the state a locked-out owner is in when they make that
 * save.
 */
final readonly class AuthPolicy
{
    /**
     * @param list<string> $trustedProxies CIDR blocks whose forwarded headers are believed.
     * @param int $idleTimeoutMinutes 0 disables the idle timeout entirely.
     * @param int $maxAgeDays 0 disables the absolute lifetime entirely.
     */
    public function __construct(
        public AuthMethod      $method,
        public AuthRequirement $requirement,
        public array           $trustedProxies,
        public int             $idleTimeoutMinutes,
        public int             $maxAgeDays = 0,
        /** Which networks the app serves, which bounds where a local address may skip sign-in. */
        public NetworkAccess   $networkAccess = NetworkAccess::LocalOnly,
    ) {}

    /** Whether authentication gates anything at all. */
    public function isEnabled(): bool
    {
        return $this->method->isEnabled();
    }

    /**
     * Whether every visitor from the network has to sign in.
     *
     * A password that exists while sign-in is off, or while local addresses skip sign-in,
     * leaves a device on the network signed out, so neither counts. A Desktop install
     * serves the network only while this holds. See {@see \App\Config\Deployment\ListenScope}.
     */
    public function networkVisitorsSignIn(): bool
    {
        return $this->isEnabled() && $this->requirement === AuthRequirement::Enabled;
    }

    /**
     * Whether this specific client may skip authentication because of where it is
     * connecting from.
     *
     * Disabled for Local Addresses applies only while Network Access is Local Network Only,
     * and never to a relayed visitor, because a relay's address names no one visitor. A relay
     * is the container runtime's, or `$relayedOnLoopback`, one on this computer that
     * {@see LoopbackRelay} spotted for this request.
     */
    public function allowsWithoutCredentials(ClientAddress $client, bool $relayedOnLoopback = false): bool
    {
        if (!$this->isEnabled()) {
            return true;
        }

        return $this->requirement === AuthRequirement::DisabledForLocalAddresses
            && $this->networkAccess === NetworkAccess::LocalOnly
            && $client->isLocal()
            && !$client->relayedByRuntime
            && !$relayedOnLoopback;
    }
}
