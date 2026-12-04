<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\SettingsRegistry;

/**
 * Moves the addresses that name Tabularr's own server to a port a person changed, before the
 * next Caddyfile render, so changing `server.port` stays one edit.
 *
 * Tabularr Address and the Plex provider's address are written by a person or by Setup, often as
 * the address the browser had open, such as `http://127.0.0.1:7676`. An address follows the port
 * only when it reached this server directly: its host names this computer, and its port is the
 * one the last render served, which `$servedPort` reads back from that Caddyfile. A reverse proxy,
 * another computer, and another port on this computer keep the address as it is, because the port
 * there is not Tabularr's. A container is left alone, because Docker or Podman maps its port on
 * the host, so the address a person opens keeps the host's port when the container's changes.
 *
 * It is pure, like {@see ListenScopeProvisioner}: a decoded document and three facts go in, and an
 * {@see OwnAddressPortDecision} comes out. `bin/provision.php` writes it.
 */
final class OwnAddressPortProvisioner
{
    /** The settings that hold an address of Tabularr's own server, with their names on the pages. */
    public const array KEYS = [
        'server.app_address' => 'Tabularr Address',
        'plex_provider.host' => 'Plex Provider Address',
    ];

    /**
     * @param array<string, mixed> $document
     * @param int|null $servedPort The port the last rendered Caddyfile served, or null when none was rendered.
     * @param bool $inContainer {@see \App\Core\Lifecycle\ContainerData::current()} is not null.
     * @param \Closure(string): bool $namesThisComputer Whether a host, lower case and without IPv6 brackets, names this computer.
     */
    public function provision(array $document, ?int $servedPort, bool $inContainer, \Closure $namesThisComputer): OwnAddressPortDecision
    {
        $global = $document['global_config'] ?? null;
        if ($servedPort === null || $inContainer || !is_array($global)) {
            return new OwnAddressPortDecision($document, []);
        }
        $port = self::portSetting($global['server.port'] ?? null);
        if ($port === null || $port === $servedPort) {
            return new OwnAddressPortDecision($document, []);
        }

        $moved = [];
        foreach (array_keys(self::KEYS) as $key) {
            $address = $global[$key] ?? null;
            if (!is_string($address)) {
                continue;
            }
            $followed = self::onPort(trim($address), $servedPort, $port, $namesThisComputer);
            if ($followed !== null) {
                $global[$key] = $followed;
                $moved[$key] = [$address, $followed];
            }
        }
        if ($moved === []) {
            return new OwnAddressPortDecision($document, []);
        }
        $document['global_config'] = $global;

        return new OwnAddressPortDecision($document, $moved, $servedPort, $port);
    }

    /**
     * The port config.json names, when it is not the port the last render served, or null when the
     * port did not change, nothing was rendered yet, or Tabularr runs in a container, whose host keeps
     * the port a person opens. {@see PortChangeNotice} records it for the webhooks Setup added.
     *
     * @param array<string, mixed> $document
     */
    public static function changedPort(array $document, ?int $servedPort, bool $inContainer): ?int
    {
        $global = $document['global_config'] ?? null;
        if ($servedPort === null || $inContainer || !is_array($global)) {
            return null;
        }
        $port = self::portSetting($global['server.port'] ?? null);

        return $port === null || $port === $servedPort ? null : $port;
    }

    /** The port config.json names, the default when it names none, or null when it is not a port. */
    private static function portSetting(mixed $value): ?int
    {
        if ($value === null) {
            return SettingsRegistry::defaultInt('server.port');
        }
        if (is_string($value) && ctype_digit(trim($value))) {
            $value = (int) trim($value);
        }

        return is_int($value) && $value >= 1 && $value <= 65535 ? $value : null;
    }

    /**
     * The address on `$port`, or null when it does not reach this computer's server on `$servedPort`.
     *
     * @param \Closure(string): bool $namesThisComputer
     */
    private static function onPort(string $address, int $servedPort, int $port, \Closure $namesThisComputer): ?string
    {
        if (preg_match('#^(https?)://(\[[0-9a-fA-F:.]+\]|[^/:?\#\[\]@]+)(?::(\d{1,5}))?(?=[/?\#]|$)#i', $address, $parts) !== 1) {
            return null;
        }
        $scheme = strtolower($parts[1]);
        $written = ($parts[3] ?? '') === '' ? ($scheme === 'https' ? 443 : 80) : (int) $parts[3];
        if ($written !== $servedPort || !$namesThisComputer(strtolower(trim($parts[2], '[]')))) {
            return null;
        }

        return $parts[1] . '://' . $parts[2] . ':' . $port . substr($address, strlen($parts[0]));
    }
}
