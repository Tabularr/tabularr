<?php

declare(strict_types=1);

namespace App\Core\Net;

use App\Core\Utils\Cast;

/**
 * The subnets of this server's own interfaces that {@see IpRange::isLocal()} does not cover.
 *
 * Settings, Security offers them as allowed networks for the user to review before saving.
 * A home network that hands out global IPv6 addresses is the case it exists for, because a
 * laptop on that network reaches the app from a global address. On a rented server the same
 * subnet can hold other customers' machines, which is why nothing applies it without a save.
 */
final readonly class ServerNetworks
{
    /**
     * The names of the bridges that container and virtual machine tools make for the guests of this
     * machine. The bridge a person makes for the machine's own network card, such as Unraid's `br0`
     * or Proxmox's `vmbr0`, is not one, because the whole local network is on it.
     */
    private const string CONTAINER_BRIDGE = '/^(docker\d+|br-[0-9a-f]{12}|podman\d+|cni-podman\d+|cni\d+|lxcbr\d+|lxdbr\d+|incusbr\d+|virbr\d+)$/';

    /**
     * The link-local blocks, which every network card of a machine holds alike, such as the
     * `fe80::/64` of each IPv6 interface, so one on a bridge says nothing of who is on that bridge.
     */
    private const array LINK_LOCAL = ['fe80::/10', '169.254.0.0/16'];

    /**
     * The CIDR blocks of this server's interfaces outside the local blocks, in interface order.
     *
     * @return list<string>
     */
    public function outsideLocal(): array
    {
        $interfaces = net_get_interfaces();

        return self::blocksFrom($interfaces === false ? [] : $interfaces);
    }

    /**
     * The blocks in a `net_get_interfaces()` result that a client could arrive from.
     *
     * An interface that is down is left out, and so is an entry with no address, such as a
     * Linux `AF_PACKET` row. A full-length prefix is left out because it covers only this
     * server, and so is any block whose network address is local already, which drops
     * loopback, link-local, private and container bridge networks.
     *
     * @param array<array-key, mixed> $interfaces
     * @return list<string>
     */
    public static function blocksFrom(array $interfaces): array
    {
        $blocks = [];
        foreach ($interfaces as $interface) {
            $fields = Cast::toStringKeyedArray($interface);
            if (($fields['up'] ?? false) !== true) {
                continue;
            }

            foreach (Cast::toList($fields['unicast'] ?? []) as $entry) {
                $block = self::blockOf(Cast::toStringKeyedArray($entry));
                if ($block !== null && !in_array($block, $blocks, true)) {
                    $blocks[] = $block;
                }
            }
        }

        return $blocks;
    }

    /**
     * The CIDR blocks of the container and virtual machine networks that live inside this machine,
     * such as Docker's `docker0` and `br-…` bridges, Podman's, LXC's, Incus's, and libvirt's, read
     * now. An address in one of them reaches this server only from a container or a virtual machine
     * that runs on this machine, because no other machine is on those networks.
     *
     * @return list<string>
     */
    public static function containerBlocks(): array
    {
        $interfaces = net_get_interfaces();

        return self::containerBlocksFrom($interfaces === false ? [] : $interfaces);
    }

    /**
     * The blocks of the interfaces in a `net_get_interfaces()` result that {@see CONTAINER_BRIDGE}
     * names, which are private networks and so are kept although {@see IpRange::isLocal()} covers them.
     * An interface that is down is left out, because no container on it can reach this server, and so
     * is a link-local block, because the network card holds the same one, so a machine of the local
     * network that asks from its own link-local address would fall inside it.
     *
     * @param array<array-key, mixed> $interfaces
     * @return list<string>
     */
    public static function containerBlocksFrom(array $interfaces): array
    {
        $blocks = [];
        foreach ($interfaces as $name => $interface) {
            $fields = Cast::toStringKeyedArray($interface);
            if (!is_string($name) || preg_match(self::CONTAINER_BRIDGE, $name) !== 1 || ($fields['up'] ?? false) !== true) {
                continue;
            }
            foreach (Cast::toList($fields['unicast'] ?? []) as $entry) {
                $block = self::blockOf(Cast::toStringKeyedArray($entry), keepLocal: true);
                if ($block !== null && !IpRange::matchesAny(explode('/', $block)[0], self::LINK_LOCAL) && !in_array($block, $blocks, true)) {
                    $blocks[] = $block;
                }
            }
        }

        return $blocks;
    }

    /**
     * One unicast entry as `network/prefix`, or null when it names no usable subnet. A block whose
     * network address is local is null too, unless `$keepLocal` asks for it.
     *
     * @param array<string, mixed> $entry
     */
    private static function blockOf(array $entry, bool $keepLocal = false): ?string
    {
        $normalizedAddress = IpRange::normalize(Cast::toString($entry['address'] ?? ''));
        $normalizedNetmask = IpRange::normalize(Cast::toString($entry['netmask'] ?? ''));
        if ($normalizedAddress === null || $normalizedNetmask === null) {
            return null;
        }

        $address = inet_pton($normalizedAddress);
        $netmask = inet_pton($normalizedNetmask);
        if ($address === false || $netmask === false || strlen($address) !== strlen($netmask)) {
            return null;
        }

        $prefix = self::prefixLength($netmask);
        if ($prefix === null || $prefix === 0 || $prefix === strlen($address) * 8) {
            return null;
        }

        $network = inet_ntop($address & $netmask);
        if ($network === false || (!$keepLocal && IpRange::isLocal($network))) {
            return null;
        }

        return $network . '/' . $prefix;
    }

    /** The number of leading one bits in a packed netmask, or null when the ones are not contiguous. */
    private static function prefixLength(string $netmask): ?int
    {
        $bits = '';
        foreach (str_split($netmask) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $prefix = strspn($bits, '1');

        return str_contains(substr($bits, $prefix), '1') ? null : $prefix;
    }
}
