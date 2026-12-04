<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Models\Result;

/**
 * Tests that a connection reaches its service and that the service accepts its credential.
 *
 * Every connection type has one. {@see ConnectionProbe} dispatches the Test button and the
 * background connection monitor to it.
 */
interface ConnectionTester extends ConnectionPort
{
    /**
     * @param string $type the connection's type, lowercase and trimmed
     * @param array<string, mixed> $connection the raw connection fields, as the UI form submitted them
     * @param array{connect_timeout?: int, timeout?: int, log_failure?: bool} $httpOptions
     * @return Result<ConnectionTestPass> a success carries the message and the version the
     *         service reported, and a failure explains the problem
     */
    public function test(string $type, array $connection, array $httpOptions): Result;
}
