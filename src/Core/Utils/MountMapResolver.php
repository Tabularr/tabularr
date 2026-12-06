<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;

/**
 * Injectable owner of the conversions between a client mount and a server path.
 *
 * The mapping data lives in configuration, in {@see \App\Config\Model\MountMap}, read from
 * config.json's `path_mappings.client_mounts`, so the conversion needs the resolved config
 * and this is a service rather than a static util. A prefixed path with no configured
 * mapping is logged at debug.
 */
final class MountMapResolver
{
    /** @var array<string, true> */
    private array $unmappedServerRoots = [];

    private readonly HostPlatform $platform;

    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /** UTF-16 code units count supplementary characters twice. */
    public static function utf16Length(string $path): int
    {
        return intdiv(strlen(mb_convert_encoding($path, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** Windows measures its real path; other hosts measure the mapped client path. */
    public function clientPathLength(string $path): int
    {
        return self::utf16Length($this->clientPathForMeasurement($path));
    }

    /** Unmapped paths retain their spelling and report each server root once at debug. */
    public function clientPathForMeasurement(string $path): string
    {
        if ($this->platform->isWindows()) {
            return $path;
        }
        if ($this->config->getMountMap()->serverMountFor($path) !== null) {
            return $this->mapServerToClient($path);
        }
        $root = explode('/', ltrim($path, '/'))[0];
        if (!isset($this->unmappedServerRoots[$root])) {
            $this->unmappedServerRoots[$root] = true;
            $this->logger->debug('No client-mount mapping covers server root "' . $root . '". Measuring the server path.', LogCategory::forClass(self::class));
        }

        return $path;
    }

    /**
     * Full normalization before library-path matching: the configured client-mount
     * mapping, then the canonical slash and trailing-slash rules.
     *
     * It is the single form that config-load,
     * {@see \App\Library\Paths\TitlePathResolver} and
     * {@see \App\Config\LibraryPathMatcher} feed into matching, so a query path resolves
     * identically whichever layer asked.
     */
    public function resolveForMatch(string $path): string
    {
        return PathNormalizer::normalize($this->mapClientToServer(trim($path)));
    }

    /**
     * Maps a leading client root to its server equivalent. A path without a mapped root is
     * returned unchanged, and a drive path with no configured mapping is logged at debug.
     */
    public function mapClientToServer(string $path): string
    {
        $this->logUnmappedPrefix($path);

        return $this->config->getMountMap()->mapClientToServer($path);
    }

    /**
     * The inverse of {@see mapClientToServer()}, rewriting the known server mount roots
     * back to their client roots.
     */
    public function mapServerToClient(string $path): string
    {
        return $this->config->getMountMap()->mapServerToClient($path);
    }

    /**
     * Whether this deployment has any client-mount mapping configured. UI that makes sense
     * only with one, such as the row action that copies a path as the client sees it, hides
     * itself when this is false.
     */
    public function hasClientMounts(): bool
    {
        return !$this->config->getMountMap()->isEmpty();
    }

    private function logUnmappedPrefix(string $path): void
    {
        $prefix = $this->config->getMountMap()->unmappedPrefix($path);
        if ($prefix === null) {
            return;
        }

        $this->logger->debug(
            'No client-mount mapping configured for prefix "' . $prefix . '" in path: ' . LogText::path($path),
            LogCategory::forClass(self::class),
        );
    }
}
