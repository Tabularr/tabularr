<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Config\AppDataRoot;
use App\Core\Net\ThisMachineNames;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;

/**
 * The addresses of the host names that Plex connections name, which the background runner looks up
 * and keeps in a file under the runtime folder, so a request to the provider reads them and never
 * waits for the system's resolver.
 *
 * A lookup inside a request held the web worker that served it for as long as the resolver took,
 * which was 5 s and 8 s on a lab guest whose resolver was slow or silent, and every page that worker
 * would have served waited with it. {@see PlexProviderHostLookupDuty} does the lookups instead, once
 * a minute and as soon as a new name appears. A name the runner has not looked up yet has no
 * addresses, so a request from it belongs to no connection until the runner has looked it up.
 *
 * The file is read again at most every {@see READ_SECONDS}, so a flood of requests costs no reads.
 */
final class PlexProviderHostAddresses
{
    public const string FILE_NAME = AppDataRoot::PLEX_PROVIDER_HOSTS;

    /** How long one reading of the file is used before the file is read again. */
    private const float READ_SECONDS = 5.0;

    /** @var array{at: float, hosts: array<string, list<string>>}|null */
    private ?array $read = null;

    public function __construct(
        private readonly string $path,
        private readonly MonotonicClock $clock,
    ) {}

    /**
     * The IPv4 and IPv6 addresses of a host name. The IPv4 addresses come from the system's
     * resolver, which reads the hosts file too, and the IPv6 addresses from the name's AAAA records,
     * because the IPv4 lookup gives IPv4 addresses alone, so a Plex whose name has only IPv6 addresses would
     * otherwise never count as its connection. Both lookups can wait for as long as the resolver
     * does, so only the background runner calls this.
     *
     * @return list<string>
     */
    public static function lookUp(string $host): array
    {
        $ipv6 = filter_var($host, FILTER_VALIDATE_IP) === false ? @dns_get_record($host, DNS_AAAA) : false;

        return self::merged(gethostbynamel($host), $ipv6);
    }

    /**
     * The addresses of one lookup's two answers, IPv4 first, each once, where a failed answer is
     * `false` and adds none.
     *
     * @param list<string>|false $ipv4 what the IPv4 lookup answered
     * @param array<array-key, mixed>|false $aaaaRecords what the lookup of AAAA records answered
     * @return list<string>
     */
    public static function merged(array|false $ipv4, array|false $aaaaRecords): array
    {
        $addresses = $ipv4 === false ? [] : $ipv4;
        foreach ($aaaaRecords === false ? [] : $aaaaRecords as $record) {
            $address = is_array($record) ? ($record['ipv6'] ?? null) : null;
            if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * The addresses the runner last found for a host name in {@see ThisMachineNames::canonical()} form,
     * or none when the runner has not looked it up yet.
     *
     * @return list<string>
     * @phpstan-impure
     */
    public function addresses(string $host): array
    {
        $now = $this->clock->now();
        if ($this->read === null || $now - $this->read['at'] >= self::READ_SECONDS || $now < $this->read['at']) {
            $this->read = ['at' => $now, 'hosts' => $this->hosts()];
        }

        return $this->read['hosts'][$host] ?? [];
    }

    /**
     * Every host name the file holds, with its addresses.
     *
     * @return array<string, list<string>>
     */
    public function hosts(): array
    {
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            return [];
        }
        // A shared lock, so a read never meets the runner's write half done.
        $text = flock($handle, LOCK_SH) ? (string) stream_get_contents($handle) : '';
        fclose($handle);
        $hosts = [];
        foreach (Json::decodeObjectOrEmpty($text) as $host => $addresses) {
            if (is_string($host) && is_array($addresses)) {
                $hosts[$host] = array_values(array_filter($addresses, is_string(...)));
            }
        }

        return $hosts;
    }

    /**
     * Writes the addresses of every host name given, which replace what the file held, so a name no
     * connection names any more leaves it.
     *
     * @param array<string, list<string>> $hosts addresses by host name in canonical form
     * @return bool whether the file was written
     */
    public function write(array $hosts): bool
    {
        if (!is_dir(dirname($this->path))) {
            @mkdir(dirname($this->path), 0700, true);
        }
        $text = Json::encodeValue($hosts === [] ? new \stdClass() : $hosts);
        $handle = @fopen($this->path, 'c+b');
        if ($text === null || $handle === false) {
            return false;
        }
        $kept = flock($handle, LOCK_EX) && ftruncate($handle, 0) && rewind($handle) && @fwrite($handle, $text) === strlen($text) && @fflush($handle);
        fclose($handle);
        $this->read = null;

        return $kept;
    }
}
