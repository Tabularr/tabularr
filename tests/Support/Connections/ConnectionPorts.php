<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionPort;
use App\Connections\Registry\ConnectionProbe;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRootFolders;
use App\Connections\Registry\ConnectionRootFoldersRegistry;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTesterRegistry;
use App\Connections\Registry\ConnectionWebIdentity;
use App\Connections\Registry\ConnectionWebIdentityRegistry;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Web\Services\ConnectionRootFolderProbe;
use App\Web\Services\WebUrlIdentityProbe;

/**
 * Builds the three connection probes over every module's real port services and one HTTP client.
 *
 * Each service takes {@see ConnectionHttp} or nothing, and the root folder probe sends
 * through one, so a test reaches every type's real request through a fake client, as the
 * container wires them in production.
 */
final class ConnectionPorts extends \PHPUnit\Framework\TestCase
{
    public static function probe(HttpClient $http, LoggerInterface $logger): ConnectionProbe
    {
        return new ConnectionProbe(new ConnectionTesterRegistry(self::keyed(ConnectionTester::class, $http, $logger)), $logger);
    }

    public static function webIdentity(HttpClient $http, LoggerInterface $logger): WebUrlIdentityProbe
    {
        return new WebUrlIdentityProbe(new ConnectionWebIdentityRegistry(self::keyed(ConnectionWebIdentity::class, $http, $logger)));
    }

    public static function rootFolders(HttpClient $http, ConnectionRegistry $connections, LoggerInterface $logger): ConnectionRootFolderProbe
    {
        return new ConnectionRootFolderProbe(
            $connections,
            new ConnectionRootFoldersRegistry(self::keyed(ConnectionRootFolders::class, $http, $logger)),
            new ConnectionHttp($http, $logger),
        );
    }

    /**
     * @template T of ConnectionPort
     * @param class-string<T> $port
     * @return array<string, T>
     */
    private static function keyed(string $port, HttpClient $http, LoggerInterface $logger): array
    {
        $connectionHttp = new ConnectionHttp($http, $logger);
        $services = [];
        foreach (ConnectionsDefinitions::MODULES as $module) {
            foreach ($module::services() as $class) {
                if (is_a($class, $port, true)) {
                    /** @var T $service */
                    $service = match ((new \ReflectionClass($class))->getConstructor()?->getNumberOfRequiredParameters() ?? 0) {
                        0 => new $class(),
                        3 => new $class($connectionHttp, self::createStub(\App\MediaServer\FolderWatchStatusStore::class), new \App\Core\Utils\ResultHandler($logger)),
                        2 => new $class($connectionHttp, self::argumentWithoutDependencies($class, 1)),
                        4 => new $class($connectionHttp, self::argumentWithoutDependencies($class, 1), new \Tests\Support\Connections\InMemoryMetadataProviderTokens(), new \App\Core\Utils\ResultHandler($logger)),
                        default => new $class($connectionHttp),
                    };
                    $services[] = $service;
                }
            }
        }

        return ConnectionsDefinitions::keyedByType($services, static fn(ConnectionPort $service): array => $service->types());
    }

    /**
     * A new instance of a constructor parameter's class that needs no arguments, such as a
     * rate limiter, built the way PHP-DI would build it.
     *
     * @param class-string $class
     */
    private static function argumentWithoutDependencies(string $class, int $position): object
    {
        $type = (new \ReflectionClass($class))->getConstructor()?->getParameters()[$position]->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            self::fail($class . ' takes a parameter at position ' . $position . ' that ConnectionPorts cannot build.');
        }
        $argument = $type->getName();

        return new $argument();
    }
}
