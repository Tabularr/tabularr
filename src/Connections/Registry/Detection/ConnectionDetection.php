<?php

declare(strict_types=1);

namespace App\Connections\Registry\Detection;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Finds the services the app connects to on one host, at their default ports.
 *
 * Every detector's probes go out at once, so the wait is the slowest port rather than the sum.
 * A {@see ConnectionFollowUpDetector}'s finds lead to a second round, asked at once too, and a
 * server a connection already holds leads there as well, although it is not listed.
 * A blank host means this computer, which is asked at `127.0.0.1`. Every request goes through
 * {@see \App\Core\Http\HttpClient}, so the destination policy refuses what it refuses anywhere.
 * A probe carries a header, so its redirect is followed only on the server it asked, as that
 * client holds every request that carries one.
 */
final readonly class ConnectionDetection
{
    /** The address this computer is asked at. */
    public const string THIS_COMPUTER = '127.0.0.1';

    /** @var list<string> cURL's own default, named here so a redirect to another server stops */
    private const array PROBE_HEADERS = ['Accept: */*'];

    public function __construct(
        private ConnectionDetectorRegistry $detectors,
        private ConnectionHttp $http,
        private LoggerInterface $logger,
    ) {}

    /**
     * The services found on `$host`, in the order the detectors list their probes.
     *
     * @return Result<list<DetectedService>>
     */
    public function detect(string $host): Result
    {
        return $this->detectOn([$host]);
    }

    /**
     * The services found on each of `$hosts`, host by host in the order given.
     *
     * Every probe of every host goes out at once. A blank host means this computer, and a host
     * that is more than a name refuses the whole request before anything is sent. A server that
     * reports an id is listed once, and not at all when one of `$connections` answers with the
     * same id.
     *
     * @param list<string> $hosts
     * @param list<Connection> $connections
     * @return Result<list<DetectedService>>
     */
    public function detectOn(array $hosts, array $connections = []): Result
    {
        $names = [];
        foreach ($hosts as $host) {
            $host = strtolower(trim($host));
            if ($host === '') {
                $host = self::THIS_COMPUTER;
            }
            if (!self::isHost($host)) {
                return Result::invalidArgumentFailure('Enter a host name or an IP address without a scheme, a port, or a path.', LogLevel::Notice)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            if (!in_array($host, $names, true)) {
                $names[] = $host;
            }
        }

        $asked = [];
        foreach ($names as $host) {
            foreach ($this->detectors->services() as $detector) {
                foreach ($detector->probes($host) as $probe) {
                    $asked[] = [$detector, $probe];
                }
            }
        }
        $hostProbes = count($asked);
        foreach ($connections as $connection) {
            $detector = trim($connection->address) === '' ? null : $this->detectors->forType($connection->type);
            $probe = $detector?->idProbe($connection);
            if ($detector !== null && $probe !== null) {
                $asked[] = [$detector, $probe];
            }
        }

        $responses = $this->http->interactiveGetEach(
            array_map(static fn(array $pair): array => ['url' => $pair[1]->url, 'headers' => self::PROBE_HEADERS], $asked),
            SettingsRegistry::CONNECTION_DETECTION_CONNECT_TIMEOUT_SECONDS,
            LogCategory::forClass(self::class),
            followRedirects: true,
        );

        $services = [];
        foreach ($asked as $index => [$detector, $probe]) {
            $response = $responses[$index] ?? null;
            $services[] = $response === null ? null : $detector->identify($probe, $response);
        }

        $servers = [];
        foreach (array_slice($services, $hostProbes) as $connected) {
            $servers[self::serverKey($connected)] = true;
        }
        $found = [];
        $answered = [];
        $taken = [];
        foreach (array_slice($asked, 0, $hostProbes) as $index => [, $probe]) {
            $service = $services[$index];
            $place = $probe->host . ' ' . $probe->port . ($probe->ssl ? 's' : '');
            if ($service === null || isset($taken[$place])) {
                continue;
            }
            $taken[$place] = true;
            $answered[] = $service;
            $server = self::serverKey($service);
            if ($server !== '' && isset($servers[$server])) {
                continue;
            }
            $servers[$server] = true;
            $found[] = $service;
        }

        $found = [...$found, ...$this->followUp($answered, $taken, $servers)];

        $this->logger->debug(sprintf('Found %d of %d services asked for on %s.', count($found), $hostProbes, implode(', ', array_map(LogText::name(...), $names))), LogCategory::forClass(self::class));

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    /**
     * The services the follow-ups of `$answered` find, asked at once as a second round. A place
     * already asked or a server already listed is skipped, as in the first round.
     *
     * Every server that answered a probe of the first round leads to its follow-ups, the ones a
     * connection already holds included, so a connected Jellyfin at the default port still leads
     * to the Emby beside it, which stays found until it is itself connected.
     *
     * @param list<DetectedService> $answered every service the first round's probes found, listed or not
     * @param array<string, true> $taken the places the first round found a service at
     * @param array<string, true> $servers the servers already listed or connected
     * @return list<DetectedService>
     */
    private function followUp(array $answered, array $taken, array $servers): array
    {
        $asked = [];
        foreach ($answered as $service) {
            $detector = $this->detectors->forType($service->type);
            if (!$detector instanceof ConnectionFollowUpDetector) {
                continue;
            }
            foreach ($detector->followUps($service) as $probe) {
                $asked[$probe->host . ' ' . $probe->port . ($probe->ssl ? 's' : '')] = [$detector, $probe];
            }
        }
        $asked = array_values(array_diff_key($asked, $taken));
        if ($asked === []) {
            return [];
        }

        $responses = $this->http->interactiveGetEach(
            array_map(static fn(array $pair): array => ['url' => $pair[1]->url, 'headers' => self::PROBE_HEADERS], $asked),
            SettingsRegistry::CONNECTION_DETECTION_CONNECT_TIMEOUT_SECONDS,
            LogCategory::forClass(self::class),
            followRedirects: true,
        );
        $more = [];
        foreach ($asked as $index => [$detector, $probe]) {
            $response = $responses[$index] ?? null;
            $service = $response === null ? null : $detector->identify($probe, $response);
            $server = self::serverKey($service);
            if ($service === null || ($server !== '' && isset($servers[$server]))) {
                continue;
            }
            $servers[$server] = true;
            $more[] = $service;
        }

        return $more;
    }

    /** The type and the id a server reported, or '' when it reported no id. */
    private static function serverKey(?DetectedService $service): string
    {
        return $service === null || $service->id === '' ? '' : $service->type . ' ' . $service->id;
    }

    /** Whether `$host` is a host name, an IPv4 address or a bracketed IPv6 address, and nothing more. */
    public static function isHost(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return true;
        }
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        }

        return strlen($host) <= 253
            && preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*\z/', $host) === 1;
    }
}
