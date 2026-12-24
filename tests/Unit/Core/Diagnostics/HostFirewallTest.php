<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\FirewallGap;
use App\Core\Diagnostics\HostFirewall;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * The install report's firewall check, against firewalld and ufw answers in the shapes they
 * print. It runs on every host, since the development machine has neither firewall.
 */
final class HostFirewallTest extends TestCase
{
    /** The addresses of a server with a WireGuard VPN, both of which the report prints. */
    private const array LAN_AND_VPN = ['192.168.1.20' => ['interface' => 'eth0', 'prefix' => 24], '10.8.0.1' => ['interface' => 'wg0', 'prefix' => 24]];

    /** firewalld's `public` zone as Fedora 44 and openSUSE print it right after install. */
    private const string PUBLIC_ZONE = <<<'TXT'
    public (default, active)
      target: default
      ingress-priority: 0
      egress-priority: 0
      icmp-block-inversion: no
      interfaces: eth0
      sources:
      services: dhcpv6-client mdns ssh
      ports:
      protocols:
      forward: yes
      masquerade: no
      forward-ports:
      source-ports:
      icmp-blocks:
      rich rules:
    TXT;

    /** A zone no interface is bound to, as `--list-all-zones` lists every zone. */
    private const string HOME_ZONE = <<<'TXT'
    home
      target: default
      interfaces:
      sources:
      services: dhcpv6-client mdns samba-client ssh
      ports:
      protocols:
      rich rules:
    TXT;

    private const string TRUSTED_ZONE = "trusted\n  target: ACCEPT\n  interfaces: \n  sources: \n  services: \n  ports: \n  protocols: \n  rich rules: \n";

    /** firewalld 2.x's own policy, which every Fedora and openSUSE carries. */
    private const string HOST_IPV6_POLICY = <<<'TXT'
    allow-host-ipv6 (active)
      priority: -15000
      target: CONTINUE
      ingress-zones: ANY
      egress-zones: HOST
      services:
      ports:
      protocols:
      masquerade: no
      forward-ports:
      source-ports:
      icmp-blocks:
      rich rules:
    	rule family="ipv6" icmp-type name="redirect" accept
    	rule family="ipv6" icmp-type name="router-advertisement" accept
    TXT;

    private const string SSH_SERVICE = "ssh\n  ports: 22/tcp\n  protocols: \n  source-ports: \n  modules: \n  destination: \n  includes: \n  helpers: \n";
    private const string MDNS_SERVICE = "mdns\n  ports: 5353/udp\n  destination: ipv4:224.0.0.251 ipv6:ff02::fb\n";
    private const string DHCPV6_SERVICE = "dhcpv6-client\n  ports: 546/udp\n  destination: ipv6:fe80::/64\n";
    private const string SAMBA_CLIENT_SERVICE = "samba-client\n  ports: 137/udp 138/udp\n  includes: \n";

    private const string UFW_ACTIVE = <<<'TXT'
    Status: active
    Logging: on (low)
    Default: deny (incoming), allow (outgoing), disabled (routed)
    New profiles: skip

    To                         Action      From
    --                         ------      ----
    %s
    22/tcp (v6)                ALLOW IN    Anywhere (v6)

    TXT;

    private const string UFW_SSH_RULE = '22/tcp                     ALLOW IN    Anywhere';

    /** `iptables -S` with ufw 0.36.2 enabled and ssh allowed, as Debian 13 prints it. */
    private const string UFW_IPTABLES = <<<'TXT'
    -P INPUT DROP
    -P FORWARD DROP
    -P OUTPUT ACCEPT
    -N ufw-after-input
    -N ufw-after-logging-input
    -N ufw-before-input
    -N ufw-before-logging-input
    -N ufw-logging-deny
    -N ufw-not-local
    -N ufw-reject-input
    -N ufw-skip-to-policy-input
    -N ufw-track-input
    -N ufw-user-input
    -N ufw-user-limit
    -N ufw-user-limit-accept
    -A INPUT -j ufw-before-logging-input
    -A INPUT -j ufw-before-input
    -A INPUT -j ufw-after-input
    -A INPUT -j ufw-after-logging-input
    -A INPUT -j ufw-reject-input
    -A INPUT -j ufw-track-input
    -A ufw-after-input -p udp -m udp --dport 137 -j ufw-skip-to-policy-input
    -A ufw-after-input -p tcp -m tcp --dport 445 -j ufw-skip-to-policy-input
    -A ufw-after-input -m addrtype --dst-type BROADCAST -j ufw-skip-to-policy-input
    -A ufw-after-logging-input -m limit --limit 3/min --limit-burst 10 -j LOG --log-prefix "[UFW BLOCK] "
    -A ufw-before-input -i lo -j ACCEPT
    -A ufw-before-input -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT
    -A ufw-before-input -m conntrack --ctstate INVALID -j ufw-logging-deny
    -A ufw-before-input -m conntrack --ctstate INVALID -j DROP
    -A ufw-before-input -p icmp -m icmp --icmp-type 8 -j ACCEPT
    -A ufw-before-input -p udp -m udp --sport 67 --dport 68 -j ACCEPT
    -A ufw-before-input -j ufw-not-local
    -A ufw-before-input -d 224.0.0.251/32 -p udp -m udp --dport 5353 -j ACCEPT
    -A ufw-before-input -j ufw-user-input
    -A ufw-logging-deny -m conntrack --ctstate INVALID -m limit --limit 3/min --limit-burst 10 -j RETURN
    -A ufw-logging-deny -m limit --limit 3/min --limit-burst 10 -j LOG --log-prefix "[UFW BLOCK] "
    -A ufw-not-local -m addrtype --dst-type LOCAL -j RETURN
    -A ufw-not-local -m limit --limit 3/min --limit-burst 10 -j ufw-logging-deny
    -A ufw-not-local -j DROP
    -A ufw-skip-to-policy-input -j DROP
    -A ufw-user-input -p tcp -m tcp --dport 22 -j ACCEPT
    -A ufw-user-limit -j REJECT --reject-with icmp-port-unreachable
    -A ufw-user-limit-accept -j ACCEPT

    TXT;

    /**
     * A reader that answers each full command line from a script. Anything unscripted fails,
     * which is how a missing firewall answers. Each read moves the clock by `$secondsPerRead`,
     * or by its timeout when that is shorter.
     *
     * @param array<string, string> $answers keyed by the command after `timeout -k 1 <n> env LC_ALL=C`
     * @return CommandOutputReader&object{asked: list<string>, timeouts: list<string>}
     */
    private function reader(array $answers, ?SettableMonotonicClock $clock = null, float $secondsPerRead = 0.0): CommandOutputReader
    {
        return new class ($answers, $clock, $secondsPerRead) extends CommandOutputReader {
            /** @var list<string> */
            public array $asked = [];

            /** @var list<string> */
            public array $timeouts = [];

            /** @param array<string, string> $answers */
            public function __construct(
                private readonly array $answers,
                private readonly ?SettableMonotonicClock $clock,
                private readonly float $secondsPerRead,
            ) {}

            public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
            {
                $argv = $command->argv();
                if (array_slice($argv, 0, 3) !== ['timeout', '-k', '1'] || array_slice($argv, 4, 2) !== ['env', 'LC_ALL=C']) {
                    return Result::commandFailure('not wrapped: ' . implode(' ', $argv));
                }
                $this->timeouts[] = $argv[3];
                $key = implode(' ', array_slice($argv, 6));
                $this->asked[] = $key;
                $this->clock?->advance(min($this->secondsPerRead, (float) $argv[3]));

                if ($key === 'firewall-cmd --list-all-policies' && !isset($this->answers[$key]) && in_array(2, $emptyExitCodes, true)) {
                    return Result::successWithString('');
                }

                return isset($this->answers[$key])
                    ? Result::successWithString($this->answers[$key])
                    : Result::commandFailure('exited 252');
            }
        };
    }

    /**
     * A running firewalld whose zones are `$zones`, with Fedora's policy and services.
     *
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function firewalld(string $zones = self::PUBLIC_ZONE . "\n" . self::HOME_ZONE, array $overrides = []): array
    {
        return array_merge([
            'firewall-cmd --state'                        => "running\n",
            'firewall-cmd --get-default-zone'             => "public\n",
            'firewall-cmd --list-all-zones'               => $zones,
            'firewall-cmd --list-all-policies'            => self::HOST_IPV6_POLICY,
            'firewall-cmd --info-service=ssh'             => self::SSH_SERVICE,
            'firewall-cmd --info-service=mdns'            => self::MDNS_SERVICE,
            'firewall-cmd --info-service=dhcpv6-client'   => self::DHCPV6_SERVICE,
            'firewall-cmd --info-service=samba-client'    => self::SAMBA_CLIENT_SERVICE,
        ], $overrides);
    }

    /** `PUBLIC_ZONE` with one field's value replaced. */
    private static function publicWith(string $field, string $value): string
    {
        return (string) preg_replace('/^  ' . preg_quote($field, '/') . ':.*$/m', '  ' . $field . ': ' . $value, self::PUBLIC_ZONE);
    }

    /** `ufw status verbose` with these rule lines above the IPv6 one. */
    private function ufw(string $rules): string
    {
        return sprintf(self::UFW_ACTIVE, $rules);
    }

    private static function ufwRule(string $to, string $action, string $from = 'Anywhere'): string
    {
        // ufw's own format, "%-26s %-12s%s".
        return sprintf('%-26s %-12s%s', $to, $action, $from);
    }

    /** The firewall check, with firewalld's settings file at `$firewalldConf`, missing by default. */
    private function firewall(
        CommandOutputReader $reader,
        HostPlatform $platform = HostPlatform::Linux,
        ?SettableMonotonicClock $clock = null,
        string $firewalldConf = __DIR__ . '/no-such-firewalld.conf',
    ): HostFirewall {
        return new HostFirewall($reader, $platform, $clock ?? new SettableMonotonicClock(), $firewalldConf);
    }

    /**
     * A running ufw with these rule lines, and iptables' filter table as ufw leaves it with
     * `$extra` added to it.
     *
     * @return array<string, string>
     */
    private function ufwAnswers(string $rules, string $extra = ''): array
    {
        return [
            'ufw status verbose' => $this->ufw($rules),
            'iptables -w 2 -S'   => self::UFW_IPTABLES . $extra,
        ];
    }

    /**
     * @param array<string, string> $answers
     * @param list<string>          $interfaces
     * @return list<FirewallGap>
     */
    private function gaps(array $answers, array $interfaces = ['eth0'], int $port = 7676): array
    {
        return $this->firewall($this->reader($answers))->gapsFor($port, self::on(...$interfaces));
    }

    /**
     * One printed address on each interface: the first at 192.168.1.20/24, the next at
     * 192.168.2.20/24, and so on.
     *
     * @return array<string, array{interface: string, prefix: int}>
     */
    private static function on(string ...$interfaces): array
    {
        $addresses = [];
        foreach (array_values($interfaces) as $index => $interface) {
            $addresses['192.168.' . ($index + 1) . '.20'] = ['interface' => $interface, 'prefix' => 24];
        }

        return $addresses;
    }

    public function testNoFirewallMeansNoGap(): void
    {
        self::assertSame([], $this->gaps([]));
    }

    public function testFirewalldsDefaultPublicZoneClosesThePort(): void
    {
        $gaps = $this->gaps($this->firewalld());

        self::assertCount(1, $gaps);
        self::assertSame("firewalld's public zone does not allow port 7676", $gaps[0]->reason);
        self::assertSame(
            ['sudo firewall-cmd --add-port=7676/tcp', 'sudo firewall-cmd --permanent --add-port=7676/tcp'],
            $gaps[0]->commands,
        );
    }

    public function testTheCommandsNameTheConfiguredPort(): void
    {
        $gaps = $this->gaps($this->firewalld(), port: 8080);

        self::assertSame('sudo firewall-cmd --add-port=8080/tcp', $gaps[0]->commands[0]);
    }

    public function testAnOpenedPortLeavesNoGap(): void
    {
        self::assertSame([], $this->gaps($this->firewalld(self::publicWith('ports', '7676/tcp'))));
    }

    /** Fedora Workstation's own zone opens 1025 to 65535 for both protocols. */
    public function testAPortRangeCoversThePort(): void
    {
        $zone = str_replace('public (default, active)', 'FedoraWorkstation (default, active)', self::publicWith('ports', '1025-65535/udp 1025-65535/tcp'));

        self::assertSame([], $this->gaps($this->firewalld($zone, ['firewall-cmd --get-default-zone' => "FedoraWorkstation\n"])));
    }

    public function testAServiceThatCarriesThePortCovers(): void
    {
        $answers = $this->firewalld(self::publicWith('services', 'ssh tabularr'), ['firewall-cmd --info-service=tabularr' => "tabularr\n  ports: 7676/tcp\n"]);

        self::assertSame([], $this->gaps($answers));
    }

    public function testAServiceThatIncludesOneCarryingThePortCovers(): void
    {
        $answers = $this->firewalld(self::publicWith('services', 'ssh media'), [
            'firewall-cmd --info-service=media'    => "media\n  ports: 32400/tcp\n  includes: tabularr\n",
            'firewall-cmd --info-service=tabularr' => "tabularr\n  ports: 7676/tcp\n  includes: media\n",
        ]);

        self::assertSame([], $this->gaps($answers));
    }

    public function testAServiceIncludeLoopEndsAndStaysClosed(): void
    {
        $answers = $this->firewalld(self::publicWith('services', 'ssh a'), [
            'firewall-cmd --info-service=a' => "a\n  ports: 1/tcp\n  includes: b\n",
            'firewall-cmd --info-service=b' => "b\n  ports: 2/tcp\n  includes: a\n",
        ]);

        self::assertCount(1, $this->gaps($answers));
    }

    public function testAServiceWithTheTcpProtocolCovers(): void
    {
        $answers = $this->firewalld(self::publicWith('services', 'ssh all-tcp'), ['firewall-cmd --info-service=all-tcp' => "all-tcp\n  ports: \n  protocols: tcp\n"]);

        self::assertSame([], $this->gaps($answers));
    }

    public function testAServiceItCannotReadCountsAsOpen(): void
    {
        self::assertSame([], $this->gaps($this->firewalld(self::publicWith('services', 'ssh unknown'))));
    }

    public function testAnAcceptingZoneOrTcpProtocolCovers(): void
    {
        self::assertSame([], $this->gaps($this->firewalld(self::publicWith('target', 'ACCEPT'))));
        self::assertSame([], $this->gaps($this->firewalld(self::publicWith('protocols', 'tcp'))));
    }

    /** @return array<string, array{string, bool}> */
    public static function richRuleProvider(): array
    {
        return [
            'accepts the port'          => ['rule family="ipv4" port port="7676" protocol="tcp" accept', true],
            'accepts from a network'    => ['rule family="ipv4" source address="192.168.1.0/24" port port="7676" protocol="tcp" accept', true],
            'accepts a range'           => ['rule port port="7000-8000" protocol="tcp" accept', true],
            'accepts and logs'          => ['rule family="ipv4" port port="7676" protocol="tcp" log prefix="app" level="info" accept limit value="10/m"', true],
            'accepts everything from a network' => ['rule family="ipv4" source address="192.168.1.0/24" accept', true],
            'accepts a service with the port'   => ['rule family="ipv4" service name="tabularr" accept', true],
            'accepts tcp'               => ['rule family="ipv4" source address="10.0.0.0/8" protocol value="tcp" accept', true],
            'accepts to an address'     => ['rule family="ipv4" destination address="192.168.1.20" port port="7676" protocol="tcp" accept', true],
            'rejects another port'      => ['rule family="ipv4" port port="8080" protocol="tcp" reject', false],
            'drops IPv6'                => ['rule family="ipv6" source address="fd00::/8" drop', false],
            'IPv6 only'                 => ['rule family="ipv6" port port="7676" protocol="tcp" accept', false],
            'IPv6 everything'           => ['rule family="ipv6" source address="fd00::/8" accept', false],
            'udp'                       => ['rule family="ipv4" port port="7676" protocol="udp" accept', false],
            'forwards another port'     => ['rule family="ipv4" forward-port port="8080" protocol="tcp" to-port="80"', false],
            'matches the source port'   => ['rule family="ipv4" source-port port="7676" protocol="tcp" accept', false],
            'another port'              => ['rule family="ipv4" port port="8080" protocol="tcp" accept', false],
            'a service without it'      => ['rule family="ipv4" service name="ssh" accept', false],
            'an icmp type'              => ['rule family="ipv4" icmp-type name="echo-request" accept', false],
            'masquerade'                => ['rule family="ipv4" source address="10.0.0.0/8" masquerade', false],
        ];
    }

    #[DataProvider('richRuleProvider')]
    public function testRichRulesCountWhenTheyAcceptThePortFromSomeComputer(string $rule, bool $opens): void
    {
        $zone = self::PUBLIC_ZONE . "\n\t" . $rule . "\n";
        $answers = $this->firewalld($zone, ['firewall-cmd --info-service=tabularr' => "tabularr\n  ports: 7676/tcp\n"]);

        self::assertSame($opens ? 0 : 1, count($this->gaps($answers)));
    }

    /** @return array<string, array{string}> */
    public static function turnsAwayProvider(): array
    {
        return [
            'a rich rule rejecting the port'   => [self::PUBLIC_ZONE . "\n\trule family=\"ipv4\" port port=\"7676\" protocol=\"tcp\" reject\n"],
            'a rich rule dropping a network'   => [self::PUBLIC_ZONE . "\n\trule family=\"ipv4\" source address=\"192.168.1.0/24\" drop\n"],
            'a rich rule rejecting tcp'        => [self::PUBLIC_ZONE . "\n\trule protocol value=\"tcp\" reject type=\"tcp-reset\"\n"],
            'a rich rule forwarding the port'  => [self::PUBLIC_ZONE . "\n\trule family=\"ipv4\" forward-port port=\"7676\" protocol=\"tcp\" to-port=\"80\"\n"],
            'a forward port, one per line'     => [str_replace('  forward-ports:', "  forward-ports:\n\tport=7000-8000:proto=tcp:toport=80:toaddr=", self::PUBLIC_ZONE)],
            'a forward port, firewalld 0.9'    => [self::publicWith('forward-ports', 'port=7676:proto=tcp:toport=:toaddr=192.168.1.9')],
        ];
    }

    /** The port the note would add comes after a rule that rejects or forwards it, so the note keeps quiet. */
    #[DataProvider('turnsAwayProvider')]
    public function testARuleThatTurnsThePortAwayKeepsItQuiet(string $zone): void
    {
        self::assertSame([], $this->gaps($this->firewalld($zone)));
    }

    public function testAForwardOfAnotherPortOrProtocolStillReports(): void
    {
        $zone = str_replace('  forward-ports:', "  forward-ports:\n\tport=80:proto=tcp:toport=8080:toaddr=\n\tport=7676:proto=udp:toport=53:toaddr=", self::PUBLIC_ZONE);

        self::assertCount(1, $this->gaps($this->firewalld($zone)));
    }

    public function testAPolicyThatRejectsAtTheHostKeepsItQuiet(): void
    {
        $policy = str_replace(['allow-host-ipv6', 'target: CONTINUE'], ['block-host', 'target: REJECT'], self::HOST_IPV6_POLICY);
        $fromHome = str_replace('ingress-zones: ANY', 'ingress-zones: home', $policy);

        self::assertSame([], $this->gaps($this->firewalld(overrides: ['firewall-cmd --list-all-policies' => $policy])));
        self::assertCount(1, $this->gaps($this->firewalld(overrides: ['firewall-cmd --list-all-policies' => $fromHome])));
    }

    public function testAnInterfaceInAnotherZoneIsJudgedByThatZone(): void
    {
        $public = str_replace('interfaces: eth0', 'interfaces:', self::PUBLIC_ZONE);
        $home = str_replace("home\n", "home (active)\n", str_replace('  interfaces:', '  interfaces: eth0', self::HOME_ZONE));

        $gaps = $this->gaps($this->firewalld($public . "\n" . $home));

        self::assertSame("firewalld's home zone does not allow port 7676", $gaps[0]->reason);
        self::assertSame(
            ['sudo firewall-cmd --zone=home --add-port=7676/tcp', 'sudo firewall-cmd --permanent --zone=home --add-port=7676/tcp'],
            $gaps[0]->commands,
        );
    }

    public function testAnInterfaceInAnOpenZoneIsOpenThoughTheDefaultIsClosed(): void
    {
        $public = str_replace('interfaces: eth0', 'interfaces:', self::PUBLIC_ZONE);
        $trusted = str_replace('interfaces: ', 'interfaces: eth0', self::TRUSTED_ZONE);

        self::assertSame([], $this->gaps($this->firewalld($public . "\n" . $trusted)));
    }

    /** A VPN's interface in a zone that allows the port lets its computers in, and a container bridge lets in none. */
    public function testFirewalldNamesTheNetworkItClosesWhileAVpnGetsIn(): void
    {
        $vpn = $this->gaps($this->firewalld(self::PUBLIC_ZONE . "\n" . str_replace('interfaces: ', 'interfaces: wg0', self::TRUSTED_ZONE)));
        $containers = $this->gaps($this->firewalld(self::PUBLIC_ZONE . "\n" . str_replace('interfaces: ', 'interfaces: docker0', self::TRUSTED_ZONE)));

        self::assertSame(['192.168.1.0/24'], $vpn[0]->networks);
        self::assertSame("firewalld's public zone does not allow port 7676", $vpn[0]->reason);
        self::assertSame([], $containers[0]->networks);
    }

    public function testEachClosedZoneGetsItsCommands(): void
    {
        $home = str_replace('  interfaces:', '  interfaces: eth1', self::HOME_ZONE);

        $gaps = $this->gaps($this->firewalld(self::PUBLIC_ZONE . "\n" . $home), ['eth0', 'eth1']);

        self::assertSame("firewalld's public and home zones do not allow port 7676", $gaps[0]->reason);
        self::assertSame([
            'sudo firewall-cmd --add-port=7676/tcp',
            'sudo firewall-cmd --permanent --add-port=7676/tcp',
            'sudo firewall-cmd --zone=home --add-port=7676/tcp',
            'sudo firewall-cmd --permanent --zone=home --add-port=7676/tcp',
        ], $gaps[0]->commands);
    }

    public function testAnInterfaceNoZoneListsIsJudgedByTheDefaultZone(): void
    {
        $public = str_replace('interfaces: eth0', 'interfaces:', self::PUBLIC_ZONE);

        self::assertCount(1, $this->gaps($this->firewalld($public . "\n" . self::HOME_ZONE), ['enp1s0']));
    }

    public function testAZoneBoundToSourceAddressesKeepsItQuiet(): void
    {
        $trusted = str_replace('sources: ', 'sources: 192.168.1.0/24', self::TRUSTED_ZONE);

        self::assertSame([], $this->gaps($this->firewalld(self::PUBLIC_ZONE . "\n" . $trusted)));
    }

    public function testAPolicyToTheHostThatAllowsThePortCovers(): void
    {
        $policy = str_replace(['allow-host-ipv6', 'priority: -15000'], ['lan-to-host', 'priority: -100'], self::HOST_IPV6_POLICY);
        $fromPublic = str_replace(['ingress-zones: ANY', '  ports:'], ['ingress-zones: public', '  ports: 7676/tcp'], $policy);
        $fromHome = str_replace('ingress-zones: public', 'ingress-zones: home', $fromPublic);
        $toAnother = str_replace('egress-zones: HOST', 'egress-zones: docker', $fromPublic);

        self::assertSame([], $this->gaps($this->firewalld(overrides: ['firewall-cmd --list-all-policies' => self::HOST_IPV6_POLICY . "\n" . $fromPublic])));
        self::assertCount(1, $this->gaps($this->firewalld(overrides: ['firewall-cmd --list-all-policies' => $fromHome])));
        self::assertCount(1, $this->gaps($this->firewalld(overrides: ['firewall-cmd --list-all-policies' => $toAnother])));
    }

    public function testAFirewalldWithoutPoliciesIsStillRead(): void
    {
        $answers = $this->firewalld();
        unset($answers['firewall-cmd --list-all-policies']);

        self::assertCount(1, $this->gaps($answers));
    }

    public function testZonesItCannotListAreNotReported(): void
    {
        $answers = $this->firewalld();
        unset($answers['firewall-cmd --list-all-zones']);

        self::assertSame([], $this->gaps($answers));
    }

    public function testAJudgingZoneMissingFromTheListingIsNotReported(): void
    {
        self::assertSame([], $this->gaps($this->firewalld(self::HOME_ZONE)));
    }

    public function testAStoppedFirewalldIsNotReported(): void
    {
        self::assertSame([], $this->gaps($this->firewalld(overrides: ['firewall-cmd --state' => "not running\n"])));
    }

    public function testOnlyLinuxAsks(): void
    {
        $reader = $this->reader($this->firewalld());

        self::assertSame([], $this->firewall($reader, HostPlatform::MacOs)->gapsFor(7676, self::on('en0')));
        self::assertSame([], $reader->asked);
    }

    public function testNothingIsAskedWithoutAnAddressForAnotherMachine(): void
    {
        $reader = $this->reader($this->firewalld());

        self::assertSame([], $this->firewall($reader)->gapsFor(7676, []));
        self::assertSame([], $reader->asked);
    }

    public function testEachCommandRunsUnderTheTimeout(): void
    {
        $reader = $this->reader($this->firewalld());
        $this->firewall($reader)->gapsFor(7676, self::on('eth0'));

        self::assertNotSame([], $reader->timeouts);
        self::assertSame(['10'], array_values(array_unique($reader->timeouts)));
    }

    /** A firewalld that answers each command just inside its timeout ends at the budget, quiet. */
    public function testASlowFirewallEndsAtTheBudgetAndSaysNothing(): void
    {
        $clock = new SettableMonotonicClock();
        $reader = $this->reader($this->firewalld(), $clock, 9.0);

        self::assertSame([], $this->firewall($reader, clock: $clock)->gapsFor(7676, self::on('eth0')));
        self::assertSame(['10', '10', '2'], $reader->timeouts);
        self::assertLessThanOrEqual(HostFirewall::BUDGET_SECONDS + 1, $clock->now - 1_000.0);
    }

    public function testUfwsDefaultDenyClosesThePort(): void
    {
        $gaps = $this->gaps($this->ufwAnswers(self::UFW_SSH_RULE));

        self::assertCount(1, $gaps);
        self::assertSame('ufw does not allow port 7676', $gaps[0]->reason);
        self::assertSame(['sudo ufw allow 7676/tcp'], $gaps[0]->commands);
    }

    /** @return array<string, array{string, ?string}> */
    public static function ufwDenyShapeProvider(): array
    {
        $rule = self::ufwRule(...);

        return [
            // fail2ban's ufw action writes `ufw prepend reject from <ip> to any`.
            'a fail2ban ban from outside'    => [$rule('Anywhere', 'REJECT IN', '203.0.113.9'), null],
            'a fail2ban ban on the LAN'      => [$rule('Anywhere', 'REJECT IN', '192.168.1.77'), null],
            'a fail2ban ban for one profile' => [$rule('OpenSSH', 'REJECT IN', '192.168.1.77'), null],
            'a ban of another network'       => [$rule('7676/tcp', 'DENY IN', '10.0.0.0/8'), null],
            'a ban of half the LAN'          => [$rule('7676/tcp', 'DENY IN', '192.168.1.128/25'), null],
            'a ban from one source port'     => [$rule('7676/tcp', 'DENY IN', '192.168.1.0/24 53/tcp'), null],
            // `ufw deny proto tcp from any port 53 to any`, as ufw 0.36.2 prints it.
            'a ban of a source port alone'   => [$rule('Anywhere', 'DENY IN', '53/tcp'), null],
            'a deny to another address'      => [$rule('192.168.1.21 7676/tcp', 'DENY IN'), null],
            'the LAN denied the port'        => [$rule('7676/tcp', 'DENY IN', '192.168.1.0/24'), '7676/tcp DENY IN 192.168.1.0/24'],
            'a wider network denied'         => [$rule('Anywhere', 'DENY IN', '192.168.0.0/16'), 'Anywhere DENY IN 192.168.0.0/16'],
            'the port denied everywhere'     => [$rule('7676/tcp', 'DENY IN'), '7676/tcp DENY IN Anywhere'],
            'a range denied everywhere'      => [$rule('7000:8000/tcp', 'REJECT IN'), '7000:8000/tcp REJECT IN Anywhere'],
            // `ufw deny proto tcp from any to any` and the same from the LAN, as ufw 0.36.2 prints them.
            'every tcp port denied'          => [$rule('Anywhere/tcp', 'DENY IN', 'Anywhere/tcp'), 'Anywhere/tcp DENY IN Anywhere/tcp'],
            'every tcp port denied the LAN'  => [$rule('Anywhere', 'DENY IN', '192.168.1.0/24/tcp'), 'Anywhere DENY IN 192.168.1.0/24/tcp'],
            'every udp port denied the LAN'  => [$rule('Anywhere', 'DENY IN', '192.168.1.0/24/udp'), null],
            'this address denied the port'   => [$rule('192.168.1.20 7676/tcp', 'DENY IN'), '192.168.1.20 7676/tcp DENY IN Anywhere'],
            'denied on this interface'       => [$rule('7676/tcp on eth0', 'DENY IN'), '7676/tcp on eth0 DENY IN Anywhere'],
            // ufw 0.36.2 pads the source to 26 and then prints the rule's logging and its comment.
            // `ufw allow 7676/tcp` updates the first rule in place to an allow, so it must be named.
            'the port denied with logging'   => [$rule('7676/tcp', 'DENY IN', 'Anywhere                   (log)'), '7676/tcp DENY IN Anywhere (log)'],
            'the LAN denied, logged, commented' => [
                $rule('7676/tcp', 'REJECT IN', '192.168.1.0/24             (log-all) # no LAN'),
                '7676/tcp REJECT IN 192.168.1.0/24 (log-all) # no LAN',
            ],
            'a logged ban'                   => [$rule('Anywhere', 'DENY IN', '203.0.113.9                (log)'), null],
            // `ufw deny proto tcp from any to <address>`: the protocol goes on the address.
            'every tcp port to this address' => [$rule('192.168.1.20/tcp', 'DENY IN'), '192.168.1.20/tcp DENY IN Anywhere'],
            'every tcp port to the LAN'      => [$rule('192.168.1.0/24/tcp', 'DENY IN'), '192.168.1.0/24/tcp DENY IN Anywhere'],
            'every tcp port, LAN to here'    => [
                $rule('192.168.1.20/tcp', 'DENY IN', '192.168.1.0/24/tcp'),
                '192.168.1.20/tcp DENY IN 192.168.1.0/24/tcp',
            ],
            'every tcp port to here on eth0' => [$rule('192.168.1.20/tcp on eth0', 'DENY IN'), '192.168.1.20/tcp on eth0 DENY IN Anywhere'],
            'every tcp port to another address' => [$rule('192.168.1.21/tcp', 'DENY IN'), null],
            'every udp port to this address' => [$rule('192.168.1.20/udp', 'DENY IN'), null],
        ];
    }

    /**
     * Each deny ahead of the default. A ban keeps the appended allow, which never goes ahead of
     * it. A deny of the address's whole network is named, with no command that overrides it.
     */
    #[DataProvider('ufwDenyShapeProvider')]
    public function testUfwDenyShapes(string $deny, ?string $named): void
    {
        $gaps = $this->firewall($this->reader($this->ufwAnswers(self::UFW_SSH_RULE . "\n" . $deny) + [
            'ufw app info OpenSSH' => "Profile: OpenSSH\nTitle: Secure shell server\n\nPort:\n  22/tcp\n",
        ]))->gapsFor(7676, self::on('eth0'));

        self::assertCount(1, $gaps);
        if ($named === null) {
            self::assertSame('ufw does not allow port 7676', $gaps[0]->reason);
            self::assertSame(['sudo ufw allow 7676/tcp'], $gaps[0]->commands);
        } else {
            self::assertSame(sprintf('the ufw rule "%s" turns them away from port 7676', $named), $gaps[0]->reason);
            self::assertSame([], $gaps[0]->commands);
        }
    }

    /** @return array<string, array{string, string, list<string>}> the ufw rules, what iptables adds, and the networks the note names */
    public static function whoIsTurnedAwayProvider(): array
    {
        $rule = self::ufwRule(...);
        $denied = $rule('7676/tcp', 'DENY IN', '192.168.1.0/24');

        return [
            'nobody else gets in either' => [$denied, '', []],
            'every other computer gets in' => [$denied . "\n" . $rule('7676/tcp', 'ALLOW IN'), '', ['192.168.1.0/24']],
            'a VPN gets in on its interface' => [$denied . "\n" . $rule('Anywhere on wg0', 'ALLOW IN'), '', ['192.168.1.0/24']],
            'a VPN gets in ahead of ufw' => [$denied, "-A INPUT -i tailscale0 -j ACCEPT\n", ['192.168.1.0/24']],
            'another network gets in' => [$denied . "\n" . $rule('7676/tcp', 'ALLOW IN', '10.8.0.0/24'), '', ['192.168.1.0/24']],
            'an allow the deny comes before' => [$denied . "\n" . $rule('7676/tcp', 'ALLOW IN', '192.168.1.77'), '', []],
            'containers of this host get in' => [$denied . "\n" . $rule('Anywhere on docker0', 'ALLOW IN'), "-A INPUT -i docker0 -j ACCEPT\n", []],
            'a wider network is denied' => [$rule('7676/tcp', 'DENY IN', '192.168.0.0/16') . "\n" . $rule('7676/tcp', 'ALLOW IN'), '', ['192.168.0.0/16']],
            'every computer on this interface is denied' => [$rule('7676/tcp on eth0', 'DENY IN') . "\n" . $rule('Anywhere on wg0', 'ALLOW IN'), '', ['192.168.1.0/24']],
            'every computer is denied first' => [$rule('7676/tcp', 'DENY IN') . "\n" . $rule('Anywhere on wg0', 'ALLOW IN'), '', []],
        ];
    }

    /**
     * A server's own network can be denied while a VPN's computer opens Tabularr, so the note names
     * the networks that are turned away unless the rules turn every computer away.
     *
     * @param list<string> $networks
     */
    #[DataProvider('whoIsTurnedAwayProvider')]
    public function testUfwNamesTheNetworksItTurnsAwayWhileOthersGetIn(string $rules, string $iptables, array $networks): void
    {
        $answers = $this->ufwAnswers($rules);
        $answers['iptables -w 2 -S'] .= $iptables;

        $gaps = $this->firewall($this->reader($answers))->gapsFor(7676, self::on('eth0'));

        self::assertCount(1, $gaps);
        self::assertSame($networks, $gaps[0]->networks);
        self::assertSame([], $gaps[0]->commands);
    }

    /** ufw's default closes the printed address, while a rule lets a VPN's computers in elsewhere. */
    public function testUfwsDefaultNamesTheNetworkItClosesWhileAVpnGetsIn(): void
    {
        $gaps = $this->gaps($this->ufwAnswers(self::ufwRule('Anywhere on wg0', 'ALLOW IN')), ['eth0']);

        self::assertCount(1, $gaps);
        self::assertSame(['192.168.1.0/24'], $gaps[0]->networks);
        self::assertSame('ufw does not let them in on port 7676', $gaps[0]->reason);
        self::assertSame(['sudo ufw allow 7676/tcp'], $gaps[0]->commands);
    }

    /** The prefix decides: a /28 deny holds an address known only by itself, and not its /24. */
    public function testTheAddressesNetworkDecidesWhetherADenyHoldsIt(): void
    {
        $answers = $this->ufwAnswers(self::ufwRule('7676/tcp', 'DENY IN', '192.168.1.0/28'));

        $wide = $this->firewall($this->reader($answers))->gapsFor(7676, ['192.168.1.9' => ['interface' => 'eth0', 'prefix' => 24]]);
        $alone = $this->firewall($this->reader($answers))->gapsFor(7676, ['192.168.1.9' => ['interface' => 'eth0', 'prefix' => 32]]);

        self::assertSame(['sudo ufw allow 7676/tcp'], $wide[0]->commands);
        self::assertSame([], $alone[0]->commands);
    }

    /** One address's network denied and another's closed by the default gives a gap for each. */
    public function testADeniedNetworkBesideOneTheDefaultClosesGivesBoth(): void
    {
        $gaps = $this->gaps($this->ufwAnswers(self::ufwRule('7676/tcp', 'DENY IN', '192.168.1.0/24')), ['eth0', 'eth1']);

        self::assertCount(2, $gaps);
        self::assertSame([], $gaps[0]->commands);
        self::assertSame(['sudo ufw allow 7676/tcp'], $gaps[1]->commands);
    }

    /** @return array<string, array{string, string, list<string>, list<string>}> the ufw rules, the reason, the networks, and the commands */
    public static function deniedBesideAVpnAddressProvider(): array
    {
        $rule = self::ufwRule(...);
        $vpn = $rule('Anywhere on wg0', 'ALLOW IN');
        $says = static fn(string $line): string => 'the ufw rule "' . $line . '" turns them away from port 7676';

        return [
            'a rule denies the own network' => [$rule('7676/tcp', 'DENY IN', '192.168.1.0/24') . "\n" . $vpn, $says('7676/tcp DENY IN 192.168.1.0/24'), ['192.168.1.0/24'], []],
            'a rule denies the interface' => [$rule('7676/tcp on eth0', 'DENY IN') . "\n" . $vpn, $says('7676/tcp on eth0 DENY IN Anywhere'), ['192.168.1.0/24'], []],
            'the VPN is let in first, and a wide rule denies the rest' => [$vpn . "\n" . $rule('7676/tcp', 'DENY IN'), $says('7676/tcp DENY IN Anywhere'), ['192.168.1.0/24'], []],
            'only the default closes it' => [$vpn, 'ufw does not let them in on port 7676', ['192.168.1.0/24'], ['sudo ufw allow 7676/tcp']],
        ];
    }

    /**
     * The report prints the VPN's address as well, and its computers get in, so the note names the network of the
     * other address, as it does where the VPN's address is not printed.
     *
     * @param list<string> $networks
     * @param list<string> $commands
     */
    #[DataProvider('deniedBesideAVpnAddressProvider')]
    public function testUfwNamesTheDeniedNetworkBesideAVpnAddressTheReportPrints(string $rules, string $reason, array $networks, array $commands): void
    {
        $gaps = $this->firewall($this->reader($this->ufwAnswers($rules)))->gapsFor(7676, self::LAN_AND_VPN);

        self::assertCount(1, $gaps);
        self::assertSame([$reason, $networks, $commands], [$gaps[0]->reason, $gaps[0]->networks, $gaps[0]->commands]);
    }

    /** The rule denies a network that the VPN's lies in, whose computers a rule ahead of it lets in, so only the own network is named. */
    public function testADeniedNetworkThatHoldsTheVpnsIsNamedByTheAddressItCloses(): void
    {
        $rules = self::ufwRule('Anywhere on wg0', 'ALLOW IN') . "\n" . self::ufwRule('7676/tcp', 'DENY IN', '10.0.0.0/8');
        $addresses = ['10.0.1.20' => ['interface' => 'eth0', 'prefix' => 24], '10.8.0.1' => ['interface' => 'wg0', 'prefix' => 24]];

        $gaps = $this->firewall($this->reader($this->ufwAnswers($rules)))->gapsFor(7676, $addresses);

        self::assertSame([['10.0.1.0/24']], array_column($gaps, 'networks'));
    }

    /** Two addresses in one network: its computers get in at the one, so nothing says that they are turned away. */
    public function testADeniedInterfaceOfANetworkThatGetsInElsewhereKeepsItQuiet(): void
    {
        $rules = self::ufwRule('7676/tcp on eth0', 'DENY IN') . "\n" . self::ufwRule('7676/tcp on wlan0', 'ALLOW IN');
        $addresses = ['192.168.1.20' => ['interface' => 'eth0', 'prefix' => 24], '192.168.1.21' => ['interface' => 'wlan0', 'prefix' => 24]];

        self::assertSame([], $this->firewall($this->reader($this->ufwAnswers($rules)))->gapsFor(7676, $addresses));
    }

    /** @return array<string, array{string, bool}> */
    public static function ufwRuleProvider(): array
    {
        $rule = self::ufwRule(...);

        return [
            'the port'                  => [$rule('7676/tcp', 'ALLOW IN'), false],
            'the port, any protocol'    => [$rule('7676', 'ALLOW IN'), false],
            'a range'                   => [$rule('7000:8000/tcp', 'ALLOW IN'), false],
            'a list'                    => [$rule('80,443,7676/tcp', 'ALLOW IN'), false],
            'from the LAN'              => [$rule('7676/tcp', 'ALLOW IN', '192.168.1.0/24'), false],
            'limited'                   => [$rule('7676/tcp', 'LIMIT IN'), false],
            'on the interface'          => [$rule('7676/tcp on eth0', 'ALLOW IN'), false],
            'everything from the LAN'   => [$rule('Anywhere', 'ALLOW IN', '192.168.1.0/24'), false],
            'everything on the interface' => [$rule('Anywhere on eth0', 'ALLOW IN'), false],
            'to this address'           => [$rule('192.168.1.20 7676/tcp', 'ALLOW IN'), false],
            'a long destination'        => [$rule('192.168.100.200 7676/tcp on eth0', 'ALLOW IN'), false],
            'with a comment'            => [$rule('7676/tcp', 'ALLOW IN', 'Anywhere                   # tabularr'), false],
            'a profile with the port'   => [$rule('Tabularr', 'ALLOW IN'), false],
            'a profile as verbose prints it' => [$rule('7676/tcp (Tabularr)', 'ALLOW IN'), false],
            'a profile on the interface' => [$rule('7000:8000/tcp (Tabularr) on eth0', 'ALLOW IN'), false],
            'a profile it cannot read'  => [$rule('Mystery App', 'ALLOW IN'), false],
            'on another interface'      => [$rule('7676/tcp on eth9', 'ALLOW IN'), true],
            'udp only'                  => [$rule('7676/udp', 'ALLOW IN'), true],
            'another port'              => [$rule('8080/tcp', 'ALLOW IN'), true],
            'denied first'              => [$rule('7676/tcp', 'DENY IN') . "\n" . $rule('7676/tcp', 'ALLOW IN'), true],
            'rejected first'            => [$rule('Anywhere', 'REJECT IN') . "\n" . $rule('7676/tcp', 'ALLOW IN'), true],
            'IPv6 only'                 => [$rule('7676/tcp (v6)', 'ALLOW IN', 'Anywhere (v6)'), true],
            'from an IPv6 network'      => [$rule('7676/tcp', 'ALLOW IN', '2001:db8::/32'), true],
            'outgoing'                  => [$rule('7676/tcp', 'ALLOW OUT'), true],
            'forwarded'                 => [$rule('7676/tcp', 'ALLOW FWD'), true],
            'from one source port'      => [$rule('Anywhere', 'ALLOW IN', '198.51.100.7 5353/udp'), true],
            'a profile without it'      => [$rule('OpenSSH', 'ALLOW IN'), true],
            'a profile without it, verbose' => [$rule('22/tcp (OpenSSH)', 'ALLOW IN'), true],
            'a profile, IPv6'           => [$rule('7676/tcp (Tabularr (v6))', 'ALLOW IN', 'Anywhere (v6)'), true],
            'a two-word profile, verbose' => [$rule('80,443/tcp (Apache Full)', 'ALLOW IN'), true],
            'with logging'              => [$rule('7676/tcp', 'ALLOW IN', 'Anywhere                   (log)'), false],
            'every tcp port to this address' => [$rule('192.168.1.20/tcp', 'ALLOW IN'), false],
            'every udp port to this address' => [$rule('192.168.1.20/udp', 'ALLOW IN'), true],
            // `ufw allow proto tcp from fe80::/10 to fe80::1` carries no `(v6)` on either side.
            'IPv6 to IPv6, every tcp port' => [$rule('fe80::1/tcp', 'ALLOW IN', 'fe80::/10/tcp'), true],
            'a profile, two words'      => [$rule('Apache Full', 'ALLOW IN'), true],
        ];
    }

    #[DataProvider('ufwRuleProvider')]
    public function testUfwRules(string $rules, bool $blocks): void
    {
        $status = $this->ufw(self::UFW_SSH_RULE . "\n" . $rules);

        self::assertSame($blocks, $this->firewall($this->ufwProfiles())->ufwBlocks($status, 7676, self::on('eth0')));
    }

    /** @return array<string, array{string}> */
    public static function partialUfwDenyProvider(): array
    {
        $rule = self::ufwRule(...);

        return [
            'from one network'          => [$rule('7676/tcp', 'DENY IN', '10.0.0.0/8')],
            'to one address'            => [$rule('10.0.0.5 7676/tcp', 'DENY IN')],
            'on one of two interfaces'  => [$rule('7676/tcp on eth1', 'DENY IN')],
            'from an IPv6 network'      => [$rule('7676/tcp', 'DENY IN', '2001:db8::/32')],
            'a profile it cannot read'  => [$rule('Mystery App', 'DENY IN')],
        ];
    }

    /** A deny that leaves some computers out decides nothing, and the next rule does. */
    #[DataProvider('partialUfwDenyProvider')]
    public function testAPartialUfwDenyLetsTheNextRuleDecide(string $deny): void
    {
        $status = $this->ufw($deny . "\n" . self::ufwRule('7676/tcp', 'ALLOW IN'));

        self::assertFalse($this->firewall($this->ufwProfiles())->ufwBlocks($status, 7676, self::on('eth0', 'eth1')));
    }

    public function testAUfwDenyOnTheOnlyInterfaceCloses(): void
    {
        $status = $this->ufw(self::ufwRule('7676/tcp on eth0', 'DENY IN') . "\n" . self::ufwRule('7676/tcp', 'ALLOW IN'));

        self::assertTrue($this->firewall($this->reader([]))->ufwBlocks($status, 7676, self::on('eth0')));
    }

    public function testUfwAllowingIncomingByDefaultLeavesItOpen(): void
    {
        $status = str_replace('Default: deny (incoming)', 'Default: allow (incoming)', $this->ufw(self::UFW_SSH_RULE));

        self::assertFalse($this->firewall($this->reader([]))->ufwBlocks($status, 7676, self::on('eth0')));
    }

    public function testUfwWithNoRulesClosesThePort(): void
    {
        $status = "Status: active\nLogging: on (low)\nDefault: deny (incoming), allow (outgoing), disabled (routed)\nNew profiles: skip\n";

        self::assertCount(1, $this->gaps(['ufw status verbose' => $status, 'iptables -w 2 -S' => self::UFW_IPTABLES]));
    }

    public function testUfwWithoutItsDefaultPolicyIsNotReported(): void
    {
        self::assertSame([], $this->gaps(['ufw status verbose' => "Status: active
ERROR: problem running iptables
"]));
    }

    public function testAUfwRuleRowItCannotReadKeepsItQuiet(): void
    {
        $status = $this->ufw(self::UFW_SSH_RULE . "
" . 'k3J9 x/ZqP+ 0= ~~');

        self::assertSame([], $this->gaps(['ufw status verbose' => $status]));
    }

    public function testInactiveUfwIsNotReported(): void
    {
        self::assertSame([], $this->gaps(['ufw status verbose' => "Status: inactive\n"]));
    }

    public function testAnAddressWithALabelIsJudgedByItsDevice(): void
    {
        $public = str_replace('interfaces: eth0', 'interfaces:', self::PUBLIC_ZONE);
        $trusted = str_replace('interfaces: ', 'interfaces: eth0', self::TRUSTED_ZONE);

        self::assertSame([], $this->gaps($this->firewalld($public . "\n" . $trusted), ['eth0:1']));
        self::assertSame([], $this->gaps($this->ufwAnswers(self::ufwRule('7676/tcp on eth0', 'ALLOW IN')), ['eth0:1']));
    }

    /** The VPN's zone lets its computers in, and the zone of the own network does not. */
    public function testFirewalldNamesTheClosedNetworkBesideAVpnAddressTheReportPrints(): void
    {
        $trusted = str_replace('interfaces: ', 'interfaces: wg0', self::TRUSTED_ZONE);

        $gaps = $this->firewall($this->reader($this->firewalld(self::PUBLIC_ZONE . "\n" . $trusted)))->gapsFor(7676, self::LAN_AND_VPN);

        self::assertCount(1, $gaps);
        self::assertSame(['192.168.1.0/24'], $gaps[0]->networks);
        self::assertSame("firewalld's public zone does not allow port 7676", $gaps[0]->reason);
        self::assertSame(['sudo firewall-cmd --add-port=7676/tcp', 'sudo firewall-cmd --permanent --add-port=7676/tcp'], $gaps[0]->commands);
    }

    public function testEveryInterfaceInAZoneThatAllowsThePortKeepsItQuiet(): void
    {
        $trusted = str_replace('interfaces: ', 'interfaces: eth0 wg0', self::TRUSTED_ZONE);

        self::assertSame([], $this->firewall($this->reader($this->firewalld(str_replace('interfaces: eth0', 'interfaces: ', self::PUBLIC_ZONE) . "\n" . $trusted)))->gapsFor(7676, self::LAN_AND_VPN));
    }

    /** @return array<string, array{?string, bool}> */
    public static function firewalldBackendProvider(): array
    {
        return [
            'no settings file'       => [null, true],
            'nftables'               => ["# FirewallBackend\nFirewallBackend=nftables\n", true],
            'the default left as is' => ["DefaultZone=public\n#FirewallBackend=iptables\n", true],
            'iptables'               => ["DefaultZone=public\nFirewallBackend=iptables\n", false],
            'set twice, refused'     => ["FirewallBackend=nftables\nFirewallBackend=nftables\n", false],
        ];
    }

    /** The iptables backend shares INPUT with rules the check does not read, so it keeps quiet. */
    #[DataProvider('firewalldBackendProvider')]
    public function testOnlyTheNftablesBackendIsReported(?string $settings, bool $reported): void
    {
        $conf = sys_get_temp_dir() . '/host-firewall-test-' . getmypid() . '.conf';
        if ($settings === null) {
            @unlink($conf);
        } else {
            file_put_contents($conf, $settings);
        }

        try {
            $gaps = $this->firewall($this->reader($this->firewalld()), firewalldConf: $conf)->gapsFor(7676, self::on('eth0'));
        } finally {
            @unlink($conf);
        }

        self::assertSame($reported ? 1 : 0, count($gaps));
    }

    public function testFirewalldSettingsItCannotReadAreNotReported(): void
    {
        self::assertSame([], $this->firewall($this->reader($this->firewalld()), firewalldConf: __DIR__)->gapsFor(7676, self::on('eth0')));
    }

    /** @return array<string, array{string, bool}> */
    public static function iptablesInputProvider(): array
    {
        return [
            'accepts the port'               => ["-A INPUT -p tcp -m tcp --dport 7676 -j ACCEPT\n", false],
            'accepts a range'                => ["-A INPUT -p tcp -m multiport --dports 80,7000:8000 -j ACCEPT\n", false],
            'accepts everything from a network' => ["-A INPUT -s 192.168.1.0/24 -j ACCEPT\n", false],
            'accepts on the interface'       => ["-A INPUT -i eth0 -j ACCEPT\n", false],
            'accepts on a wildcard'          => ["-A INPUT -i eth+ -j ACCEPT\n", false],
            'accepts off loopback'           => ["-A INPUT ! -i lo -p tcp -j ACCEPT\n", false],
            'accepts new connections'        => ["-A INPUT -m conntrack --ctstate NEW -j ACCEPT\n", false],
            'jumps to a chain that accepts'  => ["-N mine\n-A INPUT -j mine\n-A mine -p tcp --dport 7676 -j ACCEPT\n", false],
            'queues to a program'            => ["-A INPUT -p tcp -j NFQUEUE --queue-num 0\n", false],
            'accepts in before.rules'        => ["-A ufw-before-input -p tcp -m tcp --dport 7676 -j ACCEPT\n", false],
            'fail2ban'                       => ["-N f2b-sshd\n-A INPUT -p tcp -m multiport --dports 22 -j f2b-sshd\n-A f2b-sshd -s 203.0.113.9/32 -j REJECT --reject-with icmp-port-unreachable\n-A f2b-sshd -j RETURN\n", true],
            'a chain that only drops'        => ["-N mine\n-A INPUT -j mine\n-A mine -s 203.0.113.0/24 -j DROP\n-A mine -j RETURN\n", true],
            'accepts on loopback'            => ["-A INPUT -i lo -j ACCEPT\n", true],
            'accepts on another interface'   => ["-A INPUT -i virbr0 -p tcp -m tcp --dport 7676 -j ACCEPT\n", true],
            'accepts udp'                    => ["-A INPUT -p udp -m udp --dport 7676 -j ACCEPT\n", true],
            'accepts another port'           => ["-A INPUT -p tcp -m tcp --dport 8080 -j ACCEPT\n", true],
            'accepts established only'       => ["-A INPUT -m state --state RELATED,ESTABLISHED -j ACCEPT\n", true],
            'a loop of chains'               => ["-N a\n-N b\n-A INPUT -j a\n-A a -j b\n-A b -j a\n", true],
        ];
    }

    /** A rule outside ufw's own that may accept the port, in the INPUT chain or one it reaches, keeps it quiet. */
    #[DataProvider('iptablesInputProvider')]
    public function testIptablesRulesBesideUfw(string $extra, bool $reported): void
    {
        self::assertSame($reported ? 1 : 0, count($this->gaps($this->ufwAnswers(self::UFW_SSH_RULE, $extra))));
    }

    public function testIptablesItCannotReadKeepsUfwQuiet(): void
    {
        self::assertSame([], $this->gaps(['ufw status verbose' => $this->ufw(self::UFW_SSH_RULE)]));
        self::assertSame([], $this->gaps(['ufw status verbose' => $this->ufw(self::UFW_SSH_RULE), 'iptables -w 2 -S' => "# Warning: table ip filter is incompatible\n"]));
    }

    /** ufw's stock chains read no further than the status, so they never keep it quiet. */
    public function testUfwsOwnChainsAreNotReadAsAccepting(): void
    {
        $answers = $this->ufwAnswers(self::UFW_SSH_RULE);
        $reader = $this->reader($answers);

        self::assertCount(1, $this->firewall($reader)->gapsFor(7676, self::on('eth0')));
        self::assertContains('iptables -w 2 -S', $reader->asked);
    }

    /** @return array<string, array{string, bool, ?string}> */
    public static function ufwProtocolOnlyProvider(): array
    {
        $rule = self::ufwRule(...);

        return [
            'allow every tcp port'        => [$rule('Anywhere', 'ALLOW IN', '192.168.1.0/24/tcp'), false, null],
            'allow every udp port'        => [$rule('Anywhere/udp', 'ALLOW IN', 'Anywhere/udp'), true, 'sudo ufw allow 7676/tcp'],
            'deny every udp port'         => [$rule('Anywhere/udp', 'DENY IN', 'Anywhere/udp'), true, 'sudo ufw allow 7676/tcp'],
            'allow from a tcp source port' => [$rule('7676/tcp', 'ALLOW IN', 'Anywhere 1024:65535/tcp'), false, null],
        ];
    }

    #[DataProvider('ufwProtocolOnlyProvider')]
    public function testUfwRulesWithAProtocolAndNoPort(string $rules, bool $reported, ?string $command): void
    {
        $gaps = $this->gaps($this->ufwAnswers(self::UFW_SSH_RULE . "\n" . $rules));

        self::assertSame($reported ? 1 : 0, count($gaps));
        if ($command !== null) {
            self::assertSame([$command], $gaps[0]->commands);
        }
    }

    public function testFirewallPortEntries(): void
    {
        self::assertTrue(HostFirewall::firewalldPortCovers('7676/tcp', 7676));
        self::assertTrue(HostFirewall::firewalldPortCovers('7000-8000/tcp', 7676));
        self::assertFalse(HostFirewall::firewalldPortCovers('7676/udp', 7676));
        self::assertFalse(HostFirewall::firewalldPortCovers('76760/tcp', 7676));
        self::assertFalse(HostFirewall::firewalldPortCovers('7677-8000/tcp', 7676));
    }

    public function testUfwPortLists(): void
    {
        self::assertTrue(HostFirewall::ufwPortsCover('7676/tcp', 7676));
        self::assertTrue(HostFirewall::ufwPortsCover('7676', 7676));
        self::assertTrue(HostFirewall::ufwPortsCover('80,443,7000:8000/tcp', 7676));
        self::assertFalse(HostFirewall::ufwPortsCover('7676/udp', 7676));
        self::assertFalse(HostFirewall::ufwPortsCover('7677:8000', 7676));
    }

    /** `ufw app info` answers for three profiles in the shapes ufw 0.36 prints. */
    private function ufwProfiles(): CommandOutputReader
    {
        return $this->reader([
            'ufw app info OpenSSH'     => "Profile: OpenSSH\nTitle: Secure shell server, an rshd replacement\nDescription: OpenSSH is a free implementation of the Secure Shell protocol.\n\nPort:\n  22/tcp\n",
            'ufw app info Apache Full' => "Profile: Apache Full\nTitle: Web Server (HTTP,HTTPS)\nDescription: Apache v2 is the next generation of the omnipresent Apache web\nserver.\n\nPorts:\n  80,443/tcp\n",
            'ufw app info Tabularr'    => "Profile: Tabularr\nTitle: Tabularr\nDescription: Library manager\n\nPorts:\n  32400/tcp\n  7000:8000/tcp\n",
        ]);
    }
}
