<?php

declare(strict_types=1);

namespace App\Core\Diagnostics;

use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Utils\ListWords;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;

/**
 * Whether firewalld or ufw on this Linux host turns other computers away from a TCP port.
 *
 * `bin/install-summary.php` asks it before it prints the address another machine opens the app
 * at. firewalld runs by default on Fedora, EL and openSUSE once installed, and its `public`
 * zone allows only a few services, so that address timed out on each of them. The package never
 * opens the port itself, because exposing the app to the network is the user's choice. The
 * report says the port is closed and prints the commands that open it.
 *
 * It reads the runtime state, which is what a connection meets. A gap is reported only when the
 * check can tell that no other computer gets in, because a wrong note costs more than a missing
 * one. A firewall, zone, service or profile it cannot read counts as open, and so do the forms
 * that let some computers in and not others: a firewalld zone bound to source addresses and an
 * interface whose zone allows the port beside one whose zone does not.
 *
 * A printed command never lets in a computer that a rule turns away. ufw's command appends its
 * allow after every rule, so a ban of one address or network stays in force. A ufw deny whose
 * source holds the whole network of a printed address, such as `Anywhere` or the local network,
 * turns away the computers that address is for. The gap then names that rule and prints no
 * command, because only overriding it would let them in.
 *
 * A server often lets a VPN's computers in on an interface the report prints no address for, or
 * denies its own network alone. So a gap says that every computer is turned away only when no
 * rule lets one in on any interface. Otherwise it names the networks whose computers are turned
 * away, the source network of the rule or the network of the printed address. A printed address the
 * rules let computers in at, such as a VPN's, is one of those ways in, and takes nothing from what is
 * said of the others. A bridge of
 * containers or virtual machines on this host carries no other computer.
 *
 * Rules outside the firewall's own accept the port only where they share its chain. firewalld's
 * nftables backend keeps its rules in its own table, and an accept elsewhere, in a direct rule or
 * in a user's own nftables chain, never overrides its reject. Its iptables backend shares the
 * kernel's INPUT chain with them, so the check keeps quiet there. ufw's chains hang off iptables'
 * INPUT chain, so a rule there, or in a chain it reaches, that may accept the port keeps it quiet
 * too. A firewalld rule that rejects or forwards the port keeps it quiet, because the port the
 * commands add comes after that rule.
 *
 * It uses IPv4 alone, as the report's addresses do. Every command runs under `timeout` and the
 * whole check under one budget, so a firewalld that never answers on D-Bus delays the report by
 * seconds rather than holding the install. A check that runs out of time reports nothing.
 * Commands run under `LC_ALL=C`, because ufw translates the words this class reads.
 *
 * @phpstan-type Block array{target: string, interfaces: list<string>, sources: list<string>, services: list<string>, ports: list<string>, protocols: list<string>, includes: list<string>, ingress: list<string>, egress: list<string>, forwards: list<string>, rich: list<string>}
 * @phpstan-type Address array{interface: string, prefix: int}
 */
final class HostFirewall
{
    /** How long one firewall command may run before the report goes on without it. */
    private const int COMMAND_SECONDS = 10;

    /** How long the whole check may run. The worst case adds this plus one second to an install. */
    public const int BUDGET_SECONDS = 20;

    /** How long `timeout` waits after its TERM before it sends KILL. */
    private const string KILL_AFTER_SECONDS = '1';

    private const int UFW_OPEN = 0;
    private const int UFW_CLOSED_BY_POLICY = 1;
    private const int UFW_CLOSED_BY_RULE = 2;

    /** iptables targets that end or mark a packet's walk without accepting it. */
    private const array IPTABLES_NON_ACCEPTING = [
        'DROP', 'REJECT', 'RETURN', 'LOG', 'NFLOG', 'ULOG', 'AUDIT', 'MARK', 'CONNMARK', 'CT',
        'NOTRACK', 'TRACE', 'SET', 'TCPMSS', 'CLASSIFY', 'DSCP', 'TOS', 'TTL', 'HL', 'HMARK',
        'IDLETIMER', 'LED', 'CHECKSUM', 'SECMARK', 'CONNSECMARK', 'RATEEST', 'TEE',
    ];

    /** How the interfaces that carry no other computer are named: loopback, and the bridges of containers and virtual machines. */
    private const array HOST_ONLY_INTERFACES = ['docker', 'br-', 'veth', 'virbr', 'vmnet', 'podman', 'cni', 'lxcbr', 'lxdbr'];

    private readonly HostPlatform $platform;

    private readonly MonotonicClock $clock;

    private float $deadline = 0.0;

    private bool $outOfTime = false;

    /** @var array<string, ?bool> Each ufw application profile read in this check, by name. */
    private array $profiles = [];

    /** @param string $firewalldConf firewalld's own settings file, which names its backend. */
    public function __construct(
        private readonly CommandOutputReader $reader,
        ?HostPlatform $platform = null,
        ?MonotonicClock $clock = null,
        private readonly string $firewalldConf = '/etc/firewalld/firewalld.conf',
    ) {
        $this->platform = $platform ?? HostPlatform::current();
        $this->clock = $clock ?? new SystemMonotonicClock();
    }

    /**
     * Every running firewall that turns other computers away from `$port`, empty when none does.
     *
     * @param array<string, Address> $addresses Each IPv4 address the report prints for another
     *                                          machine, with its interface and network prefix.
     *                                          With none, nothing is asked.
     * @return list<FirewallGap>
     */
    public function gapsFor(int $port, array $addresses): array
    {
        if ($this->platform !== HostPlatform::Linux || $addresses === []) {
            return [];
        }
        $this->startBudget();
        $addresses = self::onDevices($addresses);
        $interfaces = array_values(array_unique(array_column($addresses, 'interface')));

        $gaps = [];
        $firewalld = $this->firewalldGap($port, $interfaces, $addresses);
        if ($firewalld !== null) {
            $gaps[] = $firewalld;
        }
        array_push($gaps, ...$this->ufwGaps($port, $addresses));

        return $this->outOfTime ? [] : $gaps;
    }

    /**
     * The addresses with each interface named by its device. An address with a label, as
     * `eth0:1`, belongs to the device before the colon, and no device name holds one. Both
     * firewalls bind the device.
     *
     * @param array<string, Address> $addresses
     * @return array<string, Address>
     */
    private static function onDevices(array $addresses): array
    {
        foreach ($addresses as $address => $info) {
            $addresses[$address]['interface'] = explode(':', $info['interface'], 2)[0];
        }

        return $addresses;
    }

    /**
     * @param list<string>           $interfaces
     * @param array<string, Address> $addresses
     */
    private function firewalldGap(int $port, array $interfaces, array $addresses): ?FirewallGap
    {
        if (trim($this->firewallCmd('--state') ?? '') !== 'running') {
            return null;
        }
        if ($this->firewalldBackendIsNftables() !== true) {
            return null;
        }
        $defaultZone = trim($this->firewallCmd('--get-default-zone') ?? '');
        $zoneListing = $this->firewallCmd('--list-all-zones');
        // firewalld before 0.9 has no policies and exits 2 on the option.
        $policyListing = $this->run(CommandLine::create('firewall-cmd')->with('--list-all-policies'), [2]);
        if ($defaultZone === '' || $zoneListing === null || $policyListing === null) {
            return null;
        }
        $zones = self::parseListing($zoneListing);
        foreach ($zones as $zone) {
            if ($zone['sources'] !== []) {
                // A zone bound to source addresses judges some computers by other rules.
                return null;
            }
        }

        $judging = [];
        foreach ($interfaces as $interface) {
            $judging[] = self::zoneOfInterface($zones, $interface) ?? $defaultZone;
        }

        // Computers on an interface whose zone allows the port get in, and the others are named by their network.
        $closed = [];
        $policies = self::parseListing($policyListing);
        foreach (array_values(array_unique($judging)) as $zone) {
            if (!isset($zones[$zone])) {
                return null;
            }
            if ($this->blockAllows($zones[$zone], $port) || $this->policyAllows($policies, $zone, $port)) {
                continue;
            }
            // An added port comes after a rule that rejects or forwards it, and would not open it.
            if ($this->blockTurnsAway($zones[$zone], $port) || $this->policyTurnsAway($policies, $zone, $port)) {
                return null;
            }
            $closed[] = $zone;
        }
        $shut = array_filter($addresses, static fn(array $info): bool => in_array(self::zoneOfInterface($zones, $info['interface']) ?? $defaultZone, $closed, true));
        $shut = self::withoutNetworksOf(array_diff_key($addresses, $shut), $shut);
        if ($shut === []) {
            return null;
        }

        // The runtime command opens the port now, and the permanent one keeps it open after a
        // restart. A `--reload` would also drop every runtime-only rule and zone binding.
        $commands = [];
        foreach ($closed as $zone) {
            $zoneOption = $zone === $defaultZone ? '' : '--zone=' . $zone . ' ';
            $commands[] = 'sudo firewall-cmd ' . $zoneOption . '--add-port=' . $port . '/tcp';
            $commands[] = 'sudo firewall-cmd --permanent ' . $zoneOption . '--add-port=' . $port . '/tcp';
        }

        // Another interface, such as a VPN's, whose zone allows the port lets its computers in.
        $networks = [];
        foreach ($zones as $name => $zone) {
            $carriesComputers = array_filter($zone['interfaces'], self::carriesOtherComputers(...)) !== [];
            if ($carriesComputers && !in_array($name, $closed, true)
                && ($this->blockAllows($zone, $port) || $this->policyAllows($policies, $name, $port))) {
                $networks = self::networksOf($shut);
                break;
            }
        }
        if (count($closed) < count(array_unique($judging))) {
            $networks = self::networksOf($shut);
        }
        if ($networks === null) {
            return null;
        }

        return new FirewallGap(
            sprintf(
                "firewalld's %s %s not allow port %d",
                ListWords::joined($closed),
                count($closed) === 1 ? 'zone does' : 'zones do',
                $port,
            ),
            $commands,
            $networks,
        );
    }

    /**
     * The network of each address, such as `192.168.1.0/24`, or null when one of them is known by
     * itself alone, whose computers nothing names.
     *
     * @param array<string, Address> $addresses
     * @return ?list<string>
     */
    private static function networksOf(array $addresses): ?array
    {
        $networks = [];
        foreach ($addresses as $address => $info) {
            $long = ip2long((string) $address);
            if ($long === false || $info['prefix'] < 1 || $info['prefix'] > 31) {
                return null;
            }
            $networks[] = long2ip($long & (0xFFFFFFFF << (32 - $info['prefix'])) & 0xFFFFFFFF) . '/' . $info['prefix'];
        }

        return array_values(array_unique($networks));
    }

    /**
     * The addresses of `$closed` whose network no address of `$open` is in, because the computers of one that is get
     * in there.
     *
     * @param array<string, Address> $open
     * @param array<string, Address> $closed
     * @return array<string, Address>
     */
    private static function withoutNetworksOf(array $open, array $closed): array
    {
        $reached = self::networksOf(array_filter($open, static fn(array $info): bool => $info['prefix'] > 0 && $info['prefix'] < 32)) ?? [];

        return array_filter($closed, static fn(array $info, string $address): bool => array_intersect(self::networksOf([$address => $info]) ?? [], $reached) === [], ARRAY_FILTER_USE_BOTH);
    }

    /** Whether other computers can arrive on an interface, a VPN's included. See {@see HOST_ONLY_INTERFACES}. */
    private static function carriesOtherComputers(string $interface): bool
    {
        return $interface !== 'lo' && array_filter(self::HOST_ONLY_INTERFACES, static fn(string $prefix): bool => str_starts_with($interface, $prefix)) === [];
    }

    /**
     * Whether firewalld keeps its rules in its own nftables table, or null when its settings
     * cannot be read. A missing file means the default, nftables since firewalld 0.6. firewalld
     * refuses a file that sets the backend twice, so that counts as unread.
     */
    private function firewalldBackendIsNftables(): ?bool
    {
        if (!file_exists($this->firewalldConf)) {
            return true;
        }
        $settings = is_file($this->firewalldConf) ? @file_get_contents($this->firewalldConf) : false;
        if (!is_string($settings)) {
            return null;
        }
        $set = preg_match_all('/^\s*FirewallBackend\s*=\s*(\S+)/m', $settings, $matches);
        if ($set > 1) {
            return null;
        }

        return $set === 0 || strtolower($matches[1][0]) !== 'iptables';
    }

    /**
     * Every zone, policy or service in a `firewall-cmd --list-all-zones`, `--list-all-policies`
     * or `--info-service` answer, by name, with the rich rules as one entry per rule.
     *
     * ```
     * public (default, active)
     *   target: default
     *   interfaces: eth0
     *   services: dhcpv6-client mdns ssh
     *   ports: 8000-8100/tcp
     *   rich rules:
     *         rule family="ipv4" port port="7676" protocol="tcp" accept
     * ```
     *
     * @return array<string, Block>
     */
    public static function parseListing(string $listing): array
    {
        $fieldsOf = [];
        $richOf = [];
        $name = null;
        $current = '';
        foreach (preg_split('/\R/', $listing) ?: [] as $line) {
            if (preg_match('/^(\S+)/', $line, $header) === 1) {
                $name = $header[1];
                $fieldsOf[$name] = [];
                $richOf[$name] = [];
                $current = '';
                continue;
            }
            $trimmed = trim($line);
            if ($name === null || $trimmed === '') {
                continue;
            }
            if ($current === 'rich rules' && str_starts_with($trimmed, 'rule ')) {
                $richOf[$name][] = $trimmed;
                continue;
            }
            // firewalld 1.0 and later print each forward port on its own line under the field.
            if ($current === 'forward-ports' && str_starts_with($trimmed, 'port=')) {
                $fieldsOf[$name][$current] = trim(($fieldsOf[$name][$current] ?? '') . ' ' . $trimmed);
                continue;
            }
            if (preg_match('/^([a-z][a-z -]*):\s*(.*)$/', $trimmed, $field) === 1) {
                $current = $field[1];
                $fieldsOf[$name][$field[1]] = trim($field[2]);
            }
        }

        $blocks = [];
        foreach ($fieldsOf as $blockName => $fields) {
            $blocks[$blockName] = [
                'target'     => $fields['target'] ?? '',
                'interfaces' => self::words($fields['interfaces'] ?? ''),
                'sources'    => self::words($fields['sources'] ?? ''),
                'services'   => self::words($fields['services'] ?? ''),
                'ports'      => self::words($fields['ports'] ?? ''),
                'protocols'  => self::words($fields['protocols'] ?? ''),
                'includes'   => self::words($fields['includes'] ?? ''),
                'ingress'    => self::words($fields['ingress-zones'] ?? ''),
                'egress'     => self::words($fields['egress-zones'] ?? ''),
                'forwards'   => self::words($fields['forward-ports'] ?? ''),
                'rich'       => $richOf[$blockName] ?? [],
            ];
        }

        return $blocks;
    }

    /**
     * The zone an interface is bound to, or null when none is and the default zone holds it.
     *
     * @param array<string, Block> $zones
     */
    private static function zoneOfInterface(array $zones, string $interface): ?string
    {
        foreach ($zones as $name => $zone) {
            if (in_array($interface, $zone['interfaces'], true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Whether a policy from any zone, or from `$zone`, to the host lets the port in.
     *
     * @param array<string, Block> $policies
     */
    private function policyAllows(array $policies, string $zone, int $port): bool
    {
        foreach ($policies as $policy) {
            $fromZone = in_array('ANY', $policy['ingress'], true) || in_array($zone, $policy['ingress'], true);
            if ($fromZone && in_array('HOST', $policy['egress'], true) && $this->blockAllows($policy, $port)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a policy from any zone, or from `$zone`, to the host rejects or forwards the port.
     *
     * @param array<string, Block> $policies
     */
    private function policyTurnsAway(array $policies, string $zone, int $port): bool
    {
        foreach ($policies as $policy) {
            $fromZone = in_array('ANY', $policy['ingress'], true) || in_array($zone, $policy['ingress'], true);
            if (!$fromZone || !in_array('HOST', $policy['egress'], true)) {
                continue;
            }
            if (in_array($policy['target'], ['DROP', 'REJECT', '%%REJECT%%'], true) || $this->blockTurnsAway($policy, $port)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a zone or policy holds an IPv4 rule that drops, rejects or forwards a new TCP
     * connection to `$port` from some computer, ahead of any port the note would add.
     *
     * @param Block $block
     */
    private function blockTurnsAway(array $block, int $port): bool
    {
        foreach ($block['forwards'] as $forward) {
            if (preg_match('/^port=(\d+)(?:-(\d+))?:proto=tcp(?::|$)/', $forward, $match) === 1
                && $port >= (int) $match[1] && $port <= (int) ($match[2] ?? $match[1])) {
                return true;
            }
        }
        $read = [];
        foreach ($block['rich'] as $rule) {
            if (str_contains($rule, 'family="ipv6"')) {
                continue;
            }
            if (preg_match('/\sforward-port port="?([0-9-]+)"? protocol="?tcp"?/', $rule, $match) === 1
                && self::firewalldPortCovers($match[1] . '/tcp', $port)) {
                return true;
            }
            if (preg_match('/\s(?:drop|reject)(?:\s|$)/', $rule) === 1 && $this->richRuleCovers($rule, $port, $read)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a zone or policy lets a new TCP connection to `$port` in.
     *
     * @param Block $block
     */
    private function blockAllows(array $block, int $port): bool
    {
        if ($block['target'] === 'ACCEPT' || in_array('tcp', $block['protocols'], true)) {
            return true;
        }
        foreach ($block['ports'] as $spec) {
            if (self::firewalldPortCovers($spec, $port)) {
                return true;
            }
        }
        $read = [];
        foreach ($block['rich'] as $rule) {
            if ($this->richRuleAllows($rule, $port, $read)) {
                return true;
            }
        }
        foreach ($block['services'] as $service) {
            if ($this->serviceAllows($service, $port, $read)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an IPv4 rich rule accepts some computer's TCP connection to `$port`.
     *
     * The element after the source and destination decides. `port` and `service` are read,
     * `protocol` counts for tcp, and a rule with no element accepts every port. A source or
     * destination limit still lets some computer in, so it counts.
     *
     * @param array<string, true> $read The services already read, so an include loop ends.
     */
    public function richRuleAllows(string $rule, int $port, array &$read = []): bool
    {
        return preg_match('/\saccept(?:\s|$)/', $rule) === 1 && $this->richRuleCovers($rule, $port, $read);
    }

    /**
     * Whether an IPv4 rich rule's element matches some computer's TCP connection to `$port`,
     * whatever its action.
     *
     * @param array<string, true> $read
     */
    private function richRuleCovers(string $rule, int $port, array &$read): bool
    {
        if (str_contains($rule, 'family="ipv6"')) {
            return false;
        }
        // ` port port=` is the destination port. `forward-port port=` and `source-port port=`
        // name other ports and fall through to the element check below.
        if (preg_match('/\sport port="?([0-9-]+)"? protocol="?([a-z]+)"?/', $rule, $match) === 1) {
            return $match[2] === 'tcp' && self::firewalldPortCovers($match[1] . '/tcp', $port);
        }
        if (preg_match('/\sservice name="?([^"\s]+)"?/', $rule, $match) === 1) {
            return $this->serviceAllows($match[1], $port, $read);
        }
        if (preg_match('/\sprotocol value="?([a-z0-9]+)"?/', $rule, $match) === 1) {
            return $match[1] === 'tcp' || $match[1] === '6';
        }

        return preg_match('/\s(?:icmp-block|icmp-type|masquerade|forward-port|source-port|tcp-mss-clamp)\b/', $rule) !== 1;
    }

    /**
     * Whether a firewalld service carries the TCP port, through its ports, its protocols or the
     * services it includes. A service it cannot read counts as carrying it.
     *
     * @param array<string, true> $read
     */
    private function serviceAllows(string $service, int $port, array &$read): bool
    {
        if (isset($read[$service])) {
            return false;
        }
        $read[$service] = true;
        $info = $this->firewallCmd('--info-service=' . $service);
        $block = $info === null ? null : (self::parseListing($info)[$service] ?? null);
        if ($block === null) {
            return true;
        }
        if (in_array('tcp', $block['protocols'], true)) {
            return true;
        }
        foreach ($block['ports'] as $spec) {
            if (self::firewalldPortCovers($spec, $port)) {
                return true;
            }
        }
        foreach ($block['includes'] as $included) {
            if ($this->serviceAllows($included, $port, $read)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a firewalld port entry, `7676/tcp` or `8000-8100/tcp`, covers a TCP port. */
    public static function firewalldPortCovers(string $spec, int $port): bool
    {
        if (preg_match('#^(\d+)(?:-(\d+))?/tcp$#', $spec, $match) !== 1) {
            return false;
        }
        $low = (int) $match[1];
        $high = isset($match[2]) ? (int) $match[2] : $low;

        return $port >= $low && $port <= $high;
    }

    /**
     * ufw's gaps: one per rule that turns a printed address's network away, with no command, and
     * one for the addresses its default policy closes, with the allow that opens them.
     *
     * @param array<string, Address> $addresses
     * @return list<FirewallGap>
     */
    private function ufwGaps(int $port, array $addresses): array
    {
        $status = $this->run(CommandLine::create('ufw')->with('status', 'verbose'));
        if ($status === null) {
            return [];
        }
        $verdicts = [];
        foreach ($addresses as $address => $info) {
            $verdicts[$address] = $this->ufwVerdict($status, $port, (string) $address, $info);
        }
        $open = array_filter($addresses, static fn(string $address): bool => $verdicts[$address][0] === self::UFW_OPEN, ARRAY_FILTER_USE_KEY);
        $closed = self::withoutNetworksOf($open, array_diff_key($addresses, $open));
        $byPolicy = [];
        $refusing = [];
        foreach ($closed as $address => $info) {
            [$verdict, $rule, $source] = $verdicts[$address];
            if ($verdict === self::UFW_CLOSED_BY_POLICY) {
                $byPolicy[$address] = $info;
                continue;
            }
            // A rule for every computer, or for a network that holds one whose computers get in, still names only
            // those that arrive at this address.
            $holdsAnOpenOne = array_any($open, static fn(array $openInfo, string $openAddress): bool => self::ipv4Holds($source, $openAddress, $openInfo['prefix']));
            $refusing[$rule] = array_merge($refusing[$rule] ?? [], $source === 'Anywhere' || $holdsAnOpenOne ? self::networksOf([$address => $info]) ?? [] : [$source]);
        }
        $chains = $closed === [] ? null : $this->iptablesChains();
        $interfaces = array_values(array_unique(array_column($closed, 'interface')));
        if ($chains === null || $this->chainMayAccept('INPUT', $chains, $port, $interfaces, [])) {
            return [];
        }
        $othersMayGetIn = $open !== [] || $this->ufwLetsSomeoneIn($status, $port) || $this->chainMayAccept('INPUT', $chains, $port, null, []);

        $gaps = [];
        foreach ($refusing as $rule => $networks) {
            if ($othersMayGetIn && $networks === []) {
                continue;
            }
            $gaps[] = new FirewallGap(
                sprintf('the ufw rule "%s" turns them away from port %d', $rule, $port),
                [],
                $othersMayGetIn ? array_values(array_unique($networks)) : [],
            );
        }
        $networks = $othersMayGetIn ? self::networksOf($byPolicy) : [];
        if ($byPolicy !== [] && $networks !== null) {
            // An appended allow comes after every rule, so each ban ahead of it stays in force.
            $gaps[] = new FirewallGap(
                sprintf($networks === [] ? 'ufw does not allow port %d' : 'ufw does not let them in on port %d', $port),
                [sprintf('sudo ufw allow %d/tcp', $port)],
                $networks,
            );
        }

        return $gaps;
    }

    /**
     * Whether a ufw rule, or its default policy, may let some other computer in on the port, on
     * any interface and at any address of this host, one the report does not print included.
     *
     * A deny of every computer everywhere ends the walk, because no rule after it is asked. An
     * allow counts unless its source lies in a network that a rule ahead of it denies everywhere.
     * A rule this check cannot read may be the one that lets a computer in.
     */
    private function ufwLetsSomeoneIn(string $status, int $port): bool
    {
        $denied = [];
        foreach ($this->ufwRules($status) ?? [null] as $rule) {
            if ($rule === null) {
                return true;
            }
            $covers = $this->ufwDestinationCovers($rule['to'], $port);
            if ($covers === false || str_ends_with($rule['from'], '/udp') || ($rule['interface'] !== '' && !self::carriesOtherComputers($rule['interface']))) {
                continue;
            }
            $source = self::withoutProtocol($rule['from']);
            if ($rule['verb'] === 'ALLOW' || $rule['verb'] === 'LIMIT') {
                $network = explode('/', self::words($source)[0] ?? '', 2);
                $shadowed = array_filter($denied, static fn(string $outer): bool => self::ipv4Holds($outer, $network[0], (int) ($network[1] ?? 32)));
                if ($shadowed === []) {
                    return true;
                }
            } elseif ($covers === true && $rule['interface'] === '' && !self::startsWithAddress($rule['to'])) {
                if ($source === 'Anywhere') {
                    return false;
                }
                $denied[] = $source;
            }
        }

        return preg_match('/^Default: allow \(incoming\)/m', $status) === 1;
    }

    /**
     * Whether `ufw status verbose` turns every IPv4 computer away from `$port` at each address.
     *
     * ```
     * Status: active
     * Default: deny (incoming), allow (outgoing), disabled (routed)
     *
     * To                         Action      From
     * --                         ------      ----
     * 22/tcp                     ALLOW IN    Anywhere
     * 7676/tcp on eth0           ALLOW IN    192.168.1.0/24
     * 22/tcp (v6)                ALLOW IN    Anywhere (v6)
     * ```
     *
     * @param array<string, Address> $addresses
     */
    public function ufwBlocks(string $status, int $port, array $addresses): bool
    {
        $this->startBudget();
        foreach (self::onDevices($addresses) as $address => $info) {
            if ($this->ufwVerdict($status, $port, (string) $address, $info)[0] === self::UFW_OPEN) {
                return false;
            }
        }

        return true;
    }

    /**
     * ufw's answer for the port at one address: open, closed by the default incoming policy, or
     * closed by the rule given beside it.
     *
     * ufw takes the first rule that matches, and its default incoming policy when none does. An
     * allow decides as open even when it names one source network or source port, since some
     * computer gets in. A deny decides as closed when its source holds the address's whole
     * network, because the computers that address is for are then the ones it turns away. A
     * narrower deny, such as a ban of one address, passes on, and an allow appended after it
     * keeps it in force.
     *
     * @param Address $info
     * @return array{int, string, string} The answer, the rule's line, and the rule's source.
     */
    private function ufwVerdict(string $status, int $port, string $address, array $info): array
    {
        // An answer without its status or its default policy is not one this check can read.
        if (preg_match('/^Status: active\s*$/m', $status) !== 1
            || preg_match('/^Default: (allow|deny|reject) \(incoming\)/m', $status, $default) !== 1) {
            return [self::UFW_OPEN, '', ''];
        }

        foreach ($this->ufwRules($status) ?? [null] as $rule) {
            if ($rule === null) {
                // A rule this check cannot read may be the one that opens the port.
                return [self::UFW_OPEN, '', ''];
            }
            ['to' => $to, 'verb' => $verb, 'from' => $from, 'interface' => $interface] = $rule;
            if ($interface !== '' && $interface !== $info['interface']) {
                continue;
            }
            $covers = $this->ufwDestinationCovers($to, $port);
            if ($covers === false || str_ends_with($from, '/udp')) {
                continue;
            }
            if ($verb === 'ALLOW' || $verb === 'LIMIT') {
                return [self::UFW_OPEN, '', ''];
            }
            // A deny to another of this host's addresses leaves this one alone.
            if (self::startsWithAddress($to) && !self::ipv4Holds(self::withoutProtocol(self::words($to)[0]), $address, 32)) {
                continue;
            }
            // A rule with a protocol and no port puts it on its source, as `Anywhere/tcp` or
            // `192.168.1.0/24/tcp`, and a source port alone reads `53/tcp`, which holds nothing.
            $source = self::withoutProtocol($from);
            $refusesTheNetwork = $covers === true
                && ($source === 'Anywhere' || self::ipv4Holds($source, $address, $info['prefix']));
            if ($refusesTheNetwork) {
                return [self::UFW_CLOSED_BY_RULE, $rule['line'], $source];
            }
        }

        return [$default[1] === 'allow' ? self::UFW_OPEN : self::UFW_CLOSED_BY_POLICY, '', ''];
    }

    /**
     * The IPv4 rules for incoming connections in `ufw status verbose`, in ufw's order, or null when
     * a rule is written in a way this check does not know.
     *
     * @return ?list<array{to: string, verb: string, from: string, interface: string, line: string}>
     */
    private function ufwRules(string $status): ?array
    {
        $rules = [];
        $begun = false;
        foreach (preg_split('/\R/', $status) ?: [] as $line) {
            if (!$begun) {
                $begun = preg_match('/^--\s+------\s+----/', $line) === 1;
                continue;
            }
            if (trim($line) === '') {
                continue;
            }
            // `To` is padded to 26 characters and a longer one meets `Action` after one space.
            if (preg_match('/^(.+?)\s+(ALLOW|DENY|REJECT|LIMIT)(?: (IN|OUT|FWD))?\s+(.+)$/', trim($line), $rule) !== 1) {
                return null;
            }
            [, $to, $verb, $direction, $from] = $rule;
            // The source ends with the rule's logging, as `(log)` or `(log-all)`, then its comment.
            $from = trim((string) preg_replace('/\s#.*$/', '', $from));
            $from = trim((string) preg_replace('/\s\((?:log|log-all)\)$/', '', $from));
            if (($direction !== '' && $direction !== 'IN')
                || str_contains($to . $from, '(v6)')
                || self::namesIpv6($to)
                || self::namesIpv6($from)) {
                continue;
            }
            $interface = '';
            if (preg_match('/^(.*) on (\S+)$/', $to, $bound) === 1) {
                [, $to, $interface] = $bound;
            }
            $rules[] = [
                // The verbose status names a profile's ports and then the profile, as `22/tcp (OpenSSH)`.
                'to' => trim((string) preg_replace('/\s+\([^()]*\)$/', '', $to)),
                'verb' => $verb,
                'from' => $from,
                'interface' => $interface,
                'line' => (string) preg_replace('/\s+/', ' ', trim($line)),
            ];
        }

        return $rules;
    }

    /**
     * Whether an IPv4 address or network, as `10.0.0.5` or `10.0.0.0/8`, holds every address of
     * the network `$address/$prefix`. Anything else, such as an address with a source port,
     * holds nothing.
     */
    private static function ipv4Holds(string $outer, string $address, int $prefix): bool
    {
        if (preg_match('#^(\d+\.\d+\.\d+\.\d+)(?:/(\d+))?$#', $outer, $match) !== 1) {
            return false;
        }
        $outerPrefix = isset($match[2]) ? (int) $match[2] : 32;
        $outerLong = ip2long($match[1]);
        $long = ip2long($address);
        if ($outerLong === false || $long === false || $outerPrefix > 32 || $outerPrefix > $prefix) {
            return false;
        }
        $mask = $outerPrefix === 0 ? 0 : (0xFFFFFFFF << (32 - $outerPrefix)) & 0xFFFFFFFF;

        return ($outerLong & $mask) === ($long & $mask);
    }

    /**
     * Whether a ufw rule's destination covers a TCP port, or null for a profile it cannot read.
     *
     * The forms are `7676/tcp`, `7000:8000`, `80,443/tcp`, `Anywhere`, `10.0.0.5`,
     * `10.0.0.5/tcp`, `10.0.0.5 7676/tcp` and an application profile's name, such as
     * `Apache Full`, which the verbose status prints only for a profile it cannot resolve itself.
     */
    public function ufwDestinationCovers(string $destination, int $port): ?bool
    {
        $words = self::words($destination);
        // An address carries the protocol of a rule with no port, as `10.0.0.5/udp`.
        if (self::startsWithAddress($destination) && str_ends_with((string) array_shift($words), '/udp')) {
            return false;
        }
        // With no port, the verbose status puts the protocol on `Anywhere`, as `Anywhere/udp`.
        if ($words === [] || $words === ['Anywhere'] || $words === ['Anywhere/tcp']) {
            return true;
        }
        if ($words === ['Anywhere/udp']) {
            return false;
        }
        if (count($words) === 1 && preg_match('#^[0-9][0-9,:]*(?:/(?:tcp|udp))?$#', $words[0]) === 1) {
            return self::ufwPortsCover($words[0], $port);
        }

        return $this->ufwProfileCovers(implode(' ', $words), $port);
    }

    /** Whether a ufw port list, such as `7676/tcp`, `7000:8000` or `80,443/tcp`, covers a TCP port. */
    public static function ufwPortsCover(string $spec, int $port): bool
    {
        if (str_ends_with($spec, '/udp')) {
            return false;
        }
        foreach (explode(',', (string) preg_replace('#/tcp$#', '', $spec)) as $part) {
            $bounds = explode(':', $part);
            if ($port >= (int) $bounds[0] && $port <= (int) ($bounds[1] ?? $bounds[0])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a ufw application profile's ports cover a TCP port, read from `ufw app info`.
     *
     * ```
     * Profile: OpenSSH
     * Title: Secure shell server, an rshd replacement
     *
     * Port:
     *   22/tcp
     * ```
     */
    private function ufwProfileCovers(string $profile, int $port): ?bool
    {
        if (array_key_exists($profile, $this->profiles)) {
            return $this->profiles[$profile];
        }
        $info = $this->run(CommandLine::create('ufw')->with('app', 'info', $profile));
        $covers = null;
        $inPorts = false;
        foreach (preg_split('/\R/', $info ?? '') ?: [] as $line) {
            if (preg_match('/^Ports?:\s*$/', $line) === 1) {
                $inPorts = true;
                $covers = false;
                continue;
            }
            $spec = trim($line);
            if ($inPorts && preg_match('#^[0-9][0-9,:]*(?:/(?:tcp|udp))?$#', $spec) === 1 && self::ufwPortsCover($spec, $port)) {
                $covers = true;
            }
        }

        return $this->profiles[$profile] = $covers;
    }

    /**
     * Each chain of iptables' filter table with its rules, or null when the table cannot be read.
     *
     * ufw's chains hang off INPUT, and a rule a user adds there, or in a chain it reaches, decides
     * beside them. The walk starts at INPUT and passes by ufw's user rules and its policy chains,
     * which the status already gave. A rule counts unless it names loopback, another interface,
     * another protocol, other ports or only established connections.
     *
     * @return ?array<string, list<string>>
     */
    private function iptablesChains(): ?array
    {
        $table = $this->run(CommandLine::create('iptables')->with('-w', '2', '-S'));
        if ($table === null || preg_match('/^-P INPUT /m', $table) !== 1) {
            return null;
        }
        $chains = [];
        foreach (preg_split('/\R/', $table) ?: [] as $line) {
            if (preg_match('/^-N (\S+)$/', trim($line), $chain) === 1) {
                $chains[$chain[1]] ??= [];
            } elseif (preg_match('/^-A (\S+) (.*)$/', trim($line), $rule) === 1) {
                $chains[$rule[1]][] = ' ' . $rule[2] . ' ';
            }
        }

        return $chains;
    }

    /**
     * Whether a rule in the chain, or in a chain it jumps to, may accept a new TCP connection to
     * the port.
     *
     * @param array<string, list<string>> $chains
     * @param ?list<string>               $interfaces The interfaces it arrives on, or null for any
     *                                                that carries other computers.
     * @param array<string, true>         $walked
     */
    private function chainMayAccept(string $chain, array $chains, int $port, ?array $interfaces, array $walked): bool
    {
        $walked[$chain] = true;
        foreach ($chains[$chain] ?? [] as $rule) {
            if (preg_match('/ -[jg] (\S+)/', $rule, $jump) !== 1) {
                continue;
            }
            $target = $jump[1];
            if (in_array($target, self::IPTABLES_NON_ACCEPTING, true)
                || str_starts_with($target, 'ufw-user-')
                || str_starts_with($target, 'ufw-skip-to-policy-')
                || isset($walked[$target])
                || !self::iptablesRuleMayMatch($rule, $port, $interfaces)) {
                continue;
            }
            // ACCEPT, a queue to a program, an unknown target, or a chain that may accept.
            if (!isset($chains[$target]) || $this->chainMayAccept($target, $chains, $port, $interfaces, $walked)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an `iptables -S` rule may match a new IPv4 TCP connection to the port arriving on
     * one of the interfaces, or on any that carries other computers. A negated match counts as
     * matching.
     *
     * @param ?list<string> $interfaces
     */
    private static function iptablesRuleMayMatch(string $rule, int $port, ?array $interfaces): bool
    {
        if (preg_match('/(?<!!) -i (\S+)/', $rule, $in) === 1) {
            $name = $in[1];
            $onOne = match (true) {
                $interfaces === null => self::carriesOtherComputers($name),
                str_ends_with($name, '+') => array_filter($interfaces, static fn(string $interface): bool => str_starts_with($interface, substr($name, 0, -1))) !== [],
                default => in_array($name, $interfaces, true),
            };
            if (!$onOne) {
                return false;
            }
        }
        if (preg_match('/(?<!!) -p (\S+)/', $rule, $protocol) === 1 && !in_array($protocol[1], ['tcp', '6', 'all', '0'], true)) {
            return false;
        }
        if (preg_match('/(?<!!) --dports? (\S+)/', $rule, $ports) === 1 && !self::ufwPortsCover($ports[1], $port)) {
            return false;
        }
        if (preg_match('/(?<!!) --(?:ct)?state (\S+)/', $rule, $state) === 1 && !in_array('NEW', explode(',', $state[1]), true)) {
            return false;
        }

        return true;
    }

    /** Whether a ufw destination starts with an IPv4 address or network, as `10.0.0.0/8/tcp`. */
    private static function startsWithAddress(string $destination): bool
    {
        return preg_match('#^[0-9]+\.[0-9.]+(?:/\d+)?(?:/(?:tcp|udp))?(?:\s|$)#', $destination) === 1;
    }

    /** A ufw address or column without the protocol a rule with no port puts on its end. */
    private static function withoutProtocol(string $column): string
    {
        return (string) preg_replace('#/(?:tcp|udp)$#', '', $column);
    }

    /** Whether a ufw column names an IPv6 address, which has two colons where a port range has one. */
    private static function namesIpv6(string $column): bool
    {
        foreach (self::words($column) as $word) {
            if (preg_match('#^[0-9a-f]*:[0-9a-f]*:[0-9a-f:]*(?:/\d+)?(?:/(?:tcp|udp))?$#i', $word) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Starts one check's time budget and forgets the profiles an earlier check read. */
    private function startBudget(): void
    {
        $this->deadline = $this->clock->now() + self::BUDGET_SECONDS;
        $this->outOfTime = false;
        $this->profiles = [];
    }

    /** One `firewall-cmd` answer, or null when it failed or firewalld is not there. */
    private function firewallCmd(string ...$arguments): ?string
    {
        return $this->run(CommandLine::create('firewall-cmd')->with(...$arguments));
    }

    /**
     * Runs one command under the timeout and the C locale, and gives its stdout or null.
     *
     * @param list<int> $emptyExitCodes
     */
    private function run(CommandLine $command, array $emptyExitCodes = []): ?string
    {
        $remaining = $this->deadline - $this->clock->now();
        if ($remaining < 1.0) {
            $this->outOfTime = true;

            return null;
        }
        $seconds = (string) min(self::COMMAND_SECONDS, (int) floor($remaining));
        $result = $this->reader->read(
            CommandLine::create('timeout')
                ->with('-k', self::KILL_AFTER_SECONDS, $seconds, 'env', 'LC_ALL=C')
                ->withAll($command->argv()),
            $emptyExitCodes,
        );

        return $result->isSuccess() ? $result->getValue() : null;
    }

    /** @return list<string> */
    private static function words(string $value): array
    {
        return array_values(array_filter(preg_split('/\s+/', trim($value)) ?: [], static fn(string $word): bool => $word !== ''));
    }
}
