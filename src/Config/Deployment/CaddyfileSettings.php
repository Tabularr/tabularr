<?php

declare(strict_types=1);

namespace App\Config\Deployment;

/**
 * The values that go into a rendered Caddyfile, already read off Config.
 *
 * It is a plain carrier, so {@see CaddyfileRenderer} stays a pure function of its inputs
 * and can be unit-tested without a container, a config file or a filesystem. That matters
 * because the renderer exists to reject bad combinations, and the bad ones are the cases
 * worth testing.
 */
final readonly class CaddyfileSettings
{
    public function __construct(
        public bool $workerMode,
        public int $workerCount,
        public int $phpThreads,
        public int $memoryLimitMb,
        public int $maxExecutionTime,
        public int $port,
        /** The Unix socket Caddy's admin endpoint listens on, or null to turn the endpoint off. */
        public ?string $adminSocket,
        public string $appRoot,
        /** Whether to keep the worker's `watch` line. It needs libwatcher-c on the host. */
        public bool $workerWatch,
        #[\SensitiveParameter]
        public string $mercurePublisherJwt,
        #[\SensitiveParameter]
        public string $mercureSubscriberJwt,
        /** The global `grace_period`, which bounds a stop with Mercure subscribers connected. */
        public int $shutdownGraceSeconds,
        /** The file that holds the hub's update history, in the forward slashes Caddy takes. */
        public string $mercureHistoryPath,
        /** Whether the site binds loopback alone, which {@see ListenScope} decides for a Desktop Server. */
        public bool $loopbackOnly = false,
        /** The level the server logs at, in Caddy's spelling. */
        public string $logLevel = 'INFO',
    ) {}
}
