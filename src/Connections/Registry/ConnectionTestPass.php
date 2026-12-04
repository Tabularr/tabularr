<?php

declare(strict_types=1);

namespace App\Connections\Registry;

/**
 * A connection test that passed: the message the Test button shows and the version the
 * service reported, which {@see ServiceVersionObserver} compares across probes.
 */
final readonly class ConnectionTestPass
{
    /**
     * @param string      $message A sentence such as "Connected to Sonarr 4.0.5."
     * @param string|null $version The version the service reported, or null when it reported none.
     */
    public function __construct(
        public string  $message,
        public ?string $version = null,
    ) {}
}
