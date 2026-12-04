<?php

declare(strict_types=1);

namespace App\Core\Net;

use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;

/**
 * The names and addresses a browser on this computer can use for it.
 *
 * They are the host name, its fully qualified name, its `.local` name, the address of every
 * interface, and the loopback names `localhost` and `*.localhost`. All but the fully qualified name
 * are read here without a lookup, and read again after {@see REFRESH_SECONDS}, because DHCP can change
 * an address while the server runs. The fully qualified name takes two lookups, of the host name and of
 * its address, which wait for as long as the system's resolver does, so a request never makes them:
 * {@see ThisMachineNamesDuty} in the background runner makes them and keeps the answer in
 * {@see ThisMachineNamesFile}, and the reader that the container gives reads that file.
 */
final class ThisMachineNames
{
    /** How long one reading of the names stays in use. A reading asks no resolver, so it is cheap. */
    private const float REFRESH_SECONDS = 60.0;

    /** @var list<string>|null */
    private ?array $names = null;

    private float $readAt = 0.0;

    /**
     * @param \Closure(): list<string> $reader Reads the names, {@see readLocal()} with what
     *        {@see ThisMachineNamesFile} holds outside tests.
     */
    public function __construct(
        private readonly MonotonicClock $clock,
        private readonly \Closure       $reader,
    ) {}

    /** Whether a URL host names this computer. A loopback name answers without reading the list. */
    public function names(string $host): bool
    {
        $candidate = self::canonical($host);
        if ($candidate === '') {
            return false;
        }
        if (self::isLoopbackName($candidate)) {
            return true;
        }

        return in_array($candidate, $this->current(), true);
    }

    /** Whether a host in {@see canonical()} form is a loopback name or address, which every computer has for itself. */
    public static function isLoopbackName(string $candidate): bool
    {
        return $candidate === 'localhost' || str_ends_with($candidate, '.localhost') || IpRange::isLoopbackAddress($candidate);
    }

    /**
     * A host in the one spelling the list holds: lower case, no trailing dot, no IPv6 brackets,
     * and an address in {@see IpRange::normalize()} form.
     */
    public static function canonical(string $host): string
    {
        $candidate = rtrim(strtolower(trim($host)), '.');

        return IpRange::normalize($candidate) ?? $candidate;
    }

    /**
     * Reads this computer's names and addresses that need no lookup, each in {@see canonical()} form:
     * the host name, its short and `.local` forms, and the address of every interface.
     *
     * @return list<string>
     */
    public static function readLocal(): array
    {
        $names = [];
        $hostName = gethostname();
        if ($hostName !== false && $hostName !== '') {
            $short = explode('.', $hostName, 2)[0];
            $names[] = $hostName;
            $names[] = $short;
            $names[] = $short . '.local';
        }

        $interfaces = net_get_interfaces();
        foreach ($interfaces === false ? [] : $interfaces as $interface) {
            foreach (Cast::toList(Cast::toStringKeyedArray($interface)['unicast'] ?? []) as $entry) {
                $names[] = Cast::toString(Cast::toStringKeyedArray($entry)['address'] ?? '');
            }
        }

        return self::unique($names);
    }

    /**
     * The fully qualified name the system's resolver gives this computer, from a lookup of the host
     * name and one of the address it answered with, in {@see canonical()} form. It is an empty list when
     * the resolver answered with no fully qualified name, and null when it did not answer, so the name
     * found last stays in use. It waits for as long as the resolver does, so only
     * {@see ThisMachineNamesDuty} in the background runner calls it.
     *
     * @return list<string>|null
     */
    public static function readResolved(): ?array
    {
        $hostName = gethostname();
        if ($hostName === false || $hostName === '') {
            return [];
        }
        $address = gethostbyname($hostName);
        if ($address === $hostName) {
            return null;
        }
        $fullName = gethostbyaddr($address);
        if (!is_string($fullName) || $fullName === $address) {
            return null;
        }

        return str_contains($fullName, '.') && IpRange::normalize($fullName) === null ? self::unique([$fullName]) : [];
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private static function unique(array $names): array
    {
        $canonical = array_map(self::canonical(...), $names);

        return array_values(array_unique(array_filter($canonical, static fn(string $name): bool => $name !== '')));
    }

    /** @return list<string> */
    private function current(): array
    {
        $now = $this->clock->now();
        if ($this->names === null || $now - $this->readAt >= self::REFRESH_SECONDS) {
            $this->names = array_map(self::canonical(...), ($this->reader)());
            $this->readAt = $now;
        }

        return $this->names;
    }
}
