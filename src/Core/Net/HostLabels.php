<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * The public hosts of the configured connections, each named the way a log line shows it.
 *
 * A host and port that one connection owns reads as that connection's name, `[Sonarr]`. A
 * host without a matching port reads as every connection on it, `[Sonarr/Radarr]`. Private
 * hosts are left out, because {@see AddressRedactor} keeps them as they are.
 */
final readonly class HostLabels
{
    /**
     * @param string $pattern One regex matching any listed host and an optional port, or ''.
     * @param array<string, string> $byHostPort `host:port` to the bracketed connection name.
     * @param array<string, string> $byHost Host to the bracketed names of every connection on it.
     */
    private function __construct(
        private string $pattern,
        private array $byHostPort,
        private array $byHost,
    ) {}

    public static function none(): self
    {
        return new self('', [], []);
    }

    /**
     * Builds the labels from each connection's host, port and name, in configuration order.
     *
     * A port of 0 means the address names no port. Hosts that are private are skipped.
     *
     * @param list<array{host: string, port: int, name: string}> $entries
     */
    public static function fromEntries(array $entries): self
    {
        /** @var array<string, string> $byHostPort */
        $byHostPort = [];
        /** @var array<string, list<string>> $names */
        $names = [];
        foreach ($entries as $entry) {
            $host = strtolower(rtrim(trim($entry['host']), '.'));
            if ($host === '' || !AddressRedactor::isPublicHost($host)) {
                continue;
            }
            $name = trim((string) preg_replace('/[\[\]\/\r\n]+/', ' ', $entry['name']));
            $name = $name !== '' ? $name : 'connection';
            if ($entry['port'] > 0) {
                $byHostPort[$host . ':' . $entry['port']] ??= '[' . $name . ']';
            }
            if (!in_array($name, $names[$host] ?? [], true)) {
                $names[$host][] = $name;
            }
        }

        if ($names === []) {
            return self::none();
        }

        $hosts = array_keys($names);
        // The longest host is tried first, so `a.example.org` never claims part of `b.a.example.org`.
        usort($hosts, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $alternatives = implode('|', array_map(static fn(string $host): string => preg_quote($host, '~'), $hosts));

        return new self(
            '~(?<![\w.-])(' . $alternatives . ')(?::(\d{1,5}))?(?![\w-]|\.[\w-])~i',
            $byHostPort,
            array_map(static fn(array $list): string => '[' . implode('/', $list) . ']', $names),
        );
    }

    /** The regex matching any listed host, or '' when there is none. */
    public function pattern(): string
    {
        return $this->pattern;
    }

    /** The bracketed name for a listed host, preferring the connection that owns the port. */
    public function labelFor(string $host, ?int $port): string
    {
        $host = strtolower($host);
        if ($port !== null && isset($this->byHostPort[$host . ':' . $port])) {
            return $this->byHostPort[$host . ':' . $port];
        }

        return $this->byHost[$host] ?? AddressRedactor::HOST_PLACEHOLDER;
    }
}
