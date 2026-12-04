<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\IpRange;
use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerFollows;

/**
 * Names the Sonarr and the Radarr connection that are the services Bazarr's own settings
 * follow, from `GET /api/system/settings`.
 *
 * Bazarr's settings hold each one's address, port, URL base, and key, under `sonarr` and
 * `radarr`, and `general.use_sonarr` and `general.use_radarr` say whether it uses them. A
 * connection with the same key is the same service, because Sonarr and Radarr make a key of
 * their own when they are installed, and the address only decides when no key matches, since
 * Bazarr in a container often names Sonarr by a name only that container resolves. Of two
 * connections with the same key, as a Sonarr copied from another has, the one whose address
 * matches too is followed. The keys are compared here and leave this class in no answer,
 * message, or log line.
 */
final readonly class BazarrFollowedManagers implements SubtitleManagerFollows
{
    /** The section of Bazarr's settings for each kind, with the switch that turns it on. */
    private const array SECTIONS = [
        'series' => ['section' => 'sonarr', 'switch' => 'use_sonarr'],
        'movie' => ['section' => 'radarr', 'switch' => 'use_radarr'],
    ];

    public function __construct(private BazarrApi $api) {}

    public function types(): array
    {
        return ['bazarr'];
    }

    public function followed(Connection $connection, array $mediaManagers): Result
    {
        $settings = $this->api->get($connection, 'system/settings');
        if ($settings->isFailure()) {
            return $settings;
        }
        $values = $settings->getValue();
        $general = is_array($values['general'] ?? null) ? $values['general'] : [];
        $followed = [];
        foreach (self::SECTIONS as $kind => $names) {
            $section = is_array($values[$names['section']] ?? null) ? $values[$names['section']] : [];
            if ($section === [] || !self::isOn($general[$names['switch']] ?? false)) {
                continue;
            }
            $candidates = array_values(array_filter(
                $mediaManagers,
                static fn(Connection $manager): bool => ConnectionTypes::find($manager->type)?->libraryKind === MediaKind::from($kind),
            ));
            $sameKey = self::byKey($candidates, Cast::toString($section['apikey'] ?? ''));
            $match = self::byAddress($sameKey, $section) ?? $sameKey[0] ?? self::byAddress($candidates, $section);
            if ($match !== null) {
                $followed[$kind] = $match->id;
            }
        }

        return Result::successWithArray($followed, 'Read the media managers Bazarr follows.', LogLevel::Debug);
    }

    /**
     * The candidates whose key is this one, in their order.
     *
     * @param list<Connection> $candidates
     * @return list<Connection>
     */
    private static function byKey(array $candidates, #[\SensitiveParameter] string $key): array
    {
        $key = trim($key);
        if ($key === '') {
            return [];
        }

        return array_values(array_filter($candidates, static fn(Connection $candidate): bool => $candidate->apiKey !== '' && hash_equals($candidate->apiKey, $key)));
    }

    /**
     * @param list<Connection> $candidates
     * @param array<mixed> $section
     */
    private static function byAddress(array $candidates, array $section): ?Connection
    {
        $host = self::host(Cast::toString($section['ip'] ?? ''));
        $port = Cast::toInt($section['port'] ?? 0);
        foreach ($candidates as $candidate) {
            if ($host !== '' && self::host($candidate->address) === $host && $candidate->port === $port) {
                return $candidate;
            }
        }

        return null;
    }

    private static function host(string $host): string
    {
        $host = strtolower(trim($host));

        return IpRange::isLoopbackHost($host) ? 'localhost' : $host;
    }

    private static function isOn(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true' || $value === 'True';
    }
}
