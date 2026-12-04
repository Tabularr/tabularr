<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * Tests a connection's reachability and credential through the {@see ConnectionTester} of its
 * type, for the Settings Test button and the background connection monitor.
 */
class ConnectionProbe
{
    public function __construct(
        private readonly ConnectionTesterRegistry $testers,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Test the given connection definition and return a human-readable result.
     *
     * @param array<string, mixed> $connection the raw connection fields, as the UI form
     *        submitted them
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     * @return Result<ConnectionTestPass> a success carries the message and the version the
     *        service reported, and a failure explains the problem
     */
    public function test(array $connection, array $httpOptions = []): Result
    {
        $type = strtolower(trim(Cast::toString($connection['type'] ?? '')));

        $this->logger->debug('Testing ' . $type . ' connection.', LogChannel::CONNECTION_TESTER);

        $tester = $this->testers->forType($type);
        if ($tester === null) {
            return Result::invalidArgumentFailure(
                sprintf('Unsupported connection type "%s".', $type),
                LogLevel::Warning,
            )->withCategory(LogChannel::CONNECTION_TESTER);
        }

        return $tester->test($type, $connection, $httpOptions);
    }

    public function supports(string $type): bool
    {
        return $this->testers->forType($type) !== null;
    }
}
