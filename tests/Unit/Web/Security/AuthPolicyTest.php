<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Security;

use App\Web\Security\AuthMethod;
use App\Web\Security\AuthPolicy;
use App\Web\Security\AuthRequirement;
use App\Web\Security\ClientAddress;
use App\Web\Security\NetworkAccess;
use PHPUnit\Framework\TestCase;

/**
 * Parsing of the stored security settings, and the local-address exemption.
 *
 * The parsing tests matter because these values are hand-editable in config.json.
 * that is the documented lockout escape hatch. So a typo must degrade to something
 * safe rather than to whichever enum case happens to be first.
 */
final class AuthPolicyTest extends TestCase
{
    public function testLocalExemptionSettingAcceptsCapitalizationAndWhitespace(): void
    {
        self::assertSame(AuthRequirement::DisabledForLocalAddresses, AuthRequirement::fromSetting('  DISABLED_FOR_LOCAL_ADDRESSES  '));
        self::assertSame(0, (new AuthPolicy(AuthMethod::Forms, AuthRequirement::Enabled, [], 0))->maxAgeDays);
    }

    public function testKnownMethodsParse(): void
    {
        self::assertSame(AuthMethod::Forms, AuthMethod::fromSetting('forms'));
        self::assertSame(AuthMethod::Basic, AuthMethod::fromSetting('basic'));
        self::assertSame(AuthMethod::None, AuthMethod::fromSetting('none'));
    }

    public function testMethodParsingIsCaseAndWhitespaceInsensitive(): void
    {
        self::assertSame(AuthMethod::Forms, AuthMethod::fromSetting('  FORMS '));
        self::assertSame(AuthMethod::Basic, AuthMethod::fromSetting('Basic'));
    }

    /**
     * An unrecognized value must not be a quiet way to change the policy. It resolves
     * to the registry default, not to whatever the enum lists first.
     */
    public function testUnknownMethodFallsBackToTheRegistryDefault(): void
    {
        self::assertSame(AuthMethod::None, AuthMethod::fromSetting('typo'));
        self::assertSame(AuthMethod::None, AuthMethod::fromSetting(''));
    }

    public function testUnknownRequirementFallsBackToTheStricterDefault(): void
    {
        self::assertSame(AuthRequirement::Enabled, AuthRequirement::fromSetting('typo'));
        self::assertSame(AuthRequirement::Enabled, AuthRequirement::fromSetting(''));
        self::assertSame(
            AuthRequirement::DisabledForLocalAddresses,
            AuthRequirement::fromSetting('disabled_for_local_addresses'),
        );
    }

    public function testOnlyNoneIsDisabled(): void
    {
        self::assertTrue(AuthMethod::Forms->isEnabled());
        self::assertTrue(AuthMethod::Basic->isEnabled());
        self::assertFalse(AuthMethod::None->isEnabled());
    }

    /** Only a method with no local exemption makes every visitor from the network sign in. */
    public function testNetworkVisitorsSignInOnlyWithAMethodAndNoLocalExemption(): void
    {
        self::assertTrue((new AuthPolicy(AuthMethod::Forms, AuthRequirement::Enabled, [], 0))->networkVisitorsSignIn());
        self::assertTrue((new AuthPolicy(AuthMethod::Basic, AuthRequirement::Enabled, [], 0))->networkVisitorsSignIn());
        self::assertFalse((new AuthPolicy(AuthMethod::Forms, AuthRequirement::DisabledForLocalAddresses, [], 0))->networkVisitorsSignIn());
        self::assertFalse((new AuthPolicy(AuthMethod::None, AuthRequirement::Enabled, [], 0))->networkVisitorsSignIn());
    }

    public function testDisabledAuthenticationAllowsEveryone(): void
    {
        $policy = new AuthPolicy(AuthMethod::None, AuthRequirement::Enabled, [], 0);

        self::assertTrue($policy->allowsWithoutCredentials($this->addressFor('8.8.8.8')));
        self::assertTrue($policy->allowsWithoutCredentials($this->addressFor('127.0.0.1')));
    }

    public function testRequirementEnabledChallengesEvenLocalClients(): void
    {
        $policy = new AuthPolicy(AuthMethod::Forms, AuthRequirement::Enabled, [], 0);

        self::assertFalse($policy->allowsWithoutCredentials($this->addressFor('192.168.1.4')));
        self::assertFalse($policy->allowsWithoutCredentials($this->addressFor('127.0.0.1')));
    }

    public function testLocalExemptionAppliesOnlyToLocalClients(): void
    {
        $policy = new AuthPolicy(AuthMethod::Forms, AuthRequirement::DisabledForLocalAddresses, [], 0);

        self::assertTrue($policy->allowsWithoutCredentials($this->addressFor('192.168.1.4')));
        self::assertFalse($policy->allowsWithoutCredentials($this->addressFor('203.0.113.9')));
    }

    /**
     * A LAN peer relaying for somebody without being a trusted proxy signs in, as a remote client
     * does.
     */
    public function testLocalExemptionSkipsARelayFromAnUntrustedPeer(): void
    {
        $policy = new AuthPolicy(AuthMethod::Forms, AuthRequirement::DisabledForLocalAddresses, [], 0);
        $relayed = ClientAddress::fromGlobals(['REMOTE_ADDR' => '192.168.1.4', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], []);

        self::assertFalse($policy->allowsWithoutCredentials($relayed));
    }

    /**
     * Under Anywhere every visitor signs in, a local one too, because a relay or a proxy
     * nobody listed would otherwise hand a visitor from the internet a local address.
     */
    public function testLocalExemptionAppliesOnlyUnderLocalNetworkOnly(): void
    {
        $local = new AuthPolicy(AuthMethod::Forms, AuthRequirement::DisabledForLocalAddresses, [], 0, 0, NetworkAccess::LocalOnly);
        $anywhere = new AuthPolicy(AuthMethod::Forms, AuthRequirement::DisabledForLocalAddresses, [], 0, 0, NetworkAccess::Anywhere);

        self::assertTrue($local->allowsWithoutCredentials($this->addressFor('192.168.1.4')));
        self::assertFalse($anywhere->allowsWithoutCredentials($this->addressFor('192.168.1.4')));
        self::assertFalse($anywhere->allowsWithoutCredentials($this->addressFor('127.0.0.1')));
    }

    /** A visitor a relay on this computer carries signs in, though it arrives from loopback. */
    public function testLocalExemptionSkipsAVisitorARelayOnThisComputerCarries(): void
    {
        $policy = new AuthPolicy(AuthMethod::Forms, AuthRequirement::DisabledForLocalAddresses, [], 0);

        self::assertTrue($policy->allowsWithoutCredentials($this->addressFor('127.0.0.1')));
        self::assertFalse($policy->allowsWithoutCredentials($this->addressFor('127.0.0.1'), true));
    }

    /** Sign-in off still lets everyone in, under either Network Access. */
    public function testSignInOffIsUntouchedByNetworkAccess(): void
    {
        $policy = new AuthPolicy(AuthMethod::None, AuthRequirement::DisabledForLocalAddresses, [], 0, 0, NetworkAccess::Anywhere);

        self::assertTrue($policy->allowsWithoutCredentials($this->addressFor('203.0.113.9'), true));
    }

    private function addressFor(string $ip): ClientAddress
    {
        return ClientAddress::fromGlobals(['REMOTE_ADDR' => $ip], []);
    }
}
