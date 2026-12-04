<?php

declare(strict_types=1);

namespace App\Connections\Registry\Detection;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionPort;
use App\Core\Http\HttpClient;

/**
 * Finds an adapter's services on a host by asking each of their default ports.
 *
 * {@see ConnectionDetection} sends every detector's probes at once and hands each answer back
 * to the detector that asked. A type with no detector is never found.
 *
 * @phpstan-import-type HttpResponse from HttpClient
 */
interface ConnectionDetector extends ConnectionPort
{
    /**
     * @param string $host a host name or an address, without a scheme, a port or a path
     * @return list<DetectionProbe>
     */
    public function probes(string $host): array;

    /**
     * The probe that asks a connection's own server for its id, or null for a type whose answer
     * carries none.
     */
    public function idProbe(Connection $connection): ?DetectionProbe;

    /**
     * The service an answer shows, or null when the answer is not one of `$probe->types`.
     *
     * @param HttpResponse $response
     */
    public function identify(DetectionProbe $probe, array $response): ?DetectedService;
}
