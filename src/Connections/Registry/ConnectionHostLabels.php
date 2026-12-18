<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Config\Config;
use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\Logging\BootError;
use App\Core\Net\HostLabels;
use App\Core\Net\HostLabelSource;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\StoredJsonProblem;

/**
 * Names each connection's public host after the connection, for the redacted log lines.
 *
 * It reads the connections from the copy of the libraries and the connections, see
 * {@see LibrariesAndConnectionsCopy}, rather than through {@see ConnectionRegistry}, because the
 * logger calls it for every line and the registry's cache reads the database and logs. Tabularr
 * writes the copy after every change of a connection, and the file is checked for a change at
 * most once every {@see self::RECHECK_SECONDS}, so a renamed connection reaches the logs within
 * that time.
 */
final class ConnectionHostLabels implements HostLabelSource
{
    private const int RECHECK_SECONDS = 5;

    private ?HostLabels $labels = null;
    private string $fingerprint = '';
    private float $checkedAt = 0.0;

    public function __construct(
        private readonly Config $config,
    ) {}

    public function hostLabels(): HostLabels
    {
        $now = hrtime(true) / 1e9;
        if ($this->labels !== null && $now - $this->checkedAt < self::RECHECK_SECONDS) {
            return $this->labels;
        }
        $this->checkedAt = $now;

        $path = LibrariesAndConnectionsCopy::pathBeside($this->config->getConfigJsonPath());
        clearstatcache(true, $path);
        $modified = @filemtime($path);
        $fingerprint = $modified === false ? '' : $modified . ':' . (int) @filesize($path);
        if ($this->labels !== null && $fingerprint === $this->fingerprint) {
            return $this->labels;
        }

        $this->fingerprint = $fingerprint;
        $this->labels = $fingerprint === '' ? HostLabels::none() : self::fromDocument((string) @file_get_contents($path), $path);

        return $this->labels;
    }

    /** Builds the labels from the copy of the libraries and the connections, or none when it does not parse. */
    public static function fromDocument(string $json, string $path): HostLabels
    {
        $document = Json::decodeValue(Json::withoutBom($json), $jsonError);
        if ($jsonError !== null || !is_array($document)) {
            BootError::log(StoredJsonProblem::file('Connection host labels copy', $path, $jsonError ?? 'Expected an array or object.', 'no connection host labels'), 'json', 'WARNING');
        }
        $definitions = is_array($document) ? ($document['connections'] ?? null) : null;

        return is_array($definitions) ? self::fromDefinitions($definitions) : HostLabels::none();
    }

    /**
     * Builds the labels from connection definitions shaped like the copy's, which is also
     * the shape of a `connections` table row.
     *
     * @param array<mixed> $definitions
     */
    public static function fromDefinitions(array $definitions): HostLabels
    {
        $entries = [];
        foreach ($definitions as $key => $definition) {
            if (!is_array($definition)) {
                continue;
            }
            $type = strtolower(trim(Cast::toString($definition['type'] ?? '')));
            $name = trim(Cast::toString($definition['name'] ?? ''));
            $name = $name !== '' ? $name : Cast::toString($definition['id'] ?? $key);
            $port = Cast::toInt($definition['port'] ?? 0);
            if ($port === 0) {
                $port = ConnectionTypes::find($type)->defaultPort ?? 0;
            }

            $address = self::hostAndPort('//' . preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim(Cast::toString($definition['address'] ?? ''))));
            if ($address !== null) {
                $entries[] = ['host' => $address['host'], 'port' => $address['port'] ?: $port, 'name' => $name];
            }
            $web = self::hostAndPort(trim(Cast::toString($definition['web_url'] ?? '')));
            if ($web !== null) {
                $entries[] = ['host' => $web['host'], 'port' => $web['port'], 'name' => $name];
            }
        }

        return HostLabels::fromEntries($entries);
    }

    /** @return array{host: string, port: int}|null */
    private static function hostAndPort(string $url): ?array
    {
        if ($url === '' || $url === '//') {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $port = parse_url($url, PHP_URL_PORT);

        return ['host' => trim($host, '[]'), 'port' => is_int($port) ? $port : 0];
    }
}
