<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Connections\Registry\ConnectionPortRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;

/**
 * Finds the service a keyed media manager port has for the connection that covers a path.
 *
 * A task holds a title path or a file path rather than a connection type, so it asks
 * {@see MediaManagerPathContexts} for the covering connection and the port's registry for that
 * connection's type.
 */
final readonly class MediaManagerPathRouter
{
    public function __construct(
        private MediaManagerPathContexts $pathContexts,
        private LoggerInterface          $logger,
    ) {}

    /** The name of the connection that routes this path, for the middle of a sentence. */
    public function connectionName(string $path): string
    {
        return $this->pathContexts->contextFor($path)?->displayName() ?? 'the media manager';
    }

    /** The config key of the connection that routes this path, or '' when none does. */
    public function connectionKey(string $path): string
    {
        return $this->pathContexts->contextFor($path)->connectionKey ?? '';
    }

    /**
     * The service `$registry` holds for the media manager that covers `$path`, or null when no
     * media manager covers it or its type has no service.
     *
     * @template T of ConnectionPort
     * @param ConnectionPortRegistry<T> $registry
     * @param string|null $operation The operation a debug line names for a path no media manager covers, or null for no line.
     * @return T|null
     */
    public function serviceFor(ConnectionPortRegistry $registry, string $path, ?string $operation = null): ?ConnectionPort
    {
        $context = $this->pathContexts->contextFor($path);
        if ($context === null) {
            if ($operation !== null) {
                $this->logger->debug(sprintf('Skipping %s for unsupported media path: %s', $operation, LogText::path($path)), LogCategory::forClass(self::class));
            }
            return null;
        }

        return $registry->forType($context->type);
    }
}
