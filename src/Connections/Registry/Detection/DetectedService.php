<?php

declare(strict_types=1);

namespace App\Connections\Registry\Detection;

/**
 * A service that answered a {@see DetectionProbe} as one of the app's connection types, with
 * the fields the connection dialog fills from it.
 *
 * `$name` is the server name it reported, `$version` its version, and `$id` its own id, which is
 * a Plex server's machine identifier or a Jellyfin or Emby server's `Id`, each '' when it named
 * none.
 */
final readonly class DetectedService
{
    public function __construct(
        public string $type,
        public string $address,
        public int $port,
        public bool $ssl,
        public string $name = '',
        public string $version = '',
        public string $id = '',
    ) {}

    /** @return array{type: string, address: string, port: int, ssl: bool, name: string, version: string, id: string} */
    public function toArray(): array
    {
        return [
            'type'    => $this->type,
            'address' => $this->address,
            'port'    => $this->port,
            'ssl'     => $this->ssl,
            'name'    => $this->name,
            'version' => $this->version,
            'id'      => $this->id,
        ];
    }
}
