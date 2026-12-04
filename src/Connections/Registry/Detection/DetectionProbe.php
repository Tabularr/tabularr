<?php

declare(strict_types=1);

namespace App\Connections\Registry\Detection;

/**
 * One GET that asks whether a service of `$types` listens on a host at a default port.
 *
 * A request carries no credential, because nothing is known about the host yet.
 */
final readonly class DetectionProbe
{
    /** @param list<string> $types the connection types an answer here may turn out to be */
    public function __construct(
        public string $url,
        public string $host,
        public int $port,
        public bool $ssl,
        public array $types,
    ) {}
}
