<?php

declare(strict_types=1);

namespace Tests\Support\Connections\FakeServer;

use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTestPass;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/** Answers the Test button for `fakeserver` with no request, and records each test. */
final class FakeServerConnectionTester implements ConnectionTester
{
    /** @var list<string> the address of each connection tested, in order */
    public array $tested = [];

    public function types(): array
    {
        return [FakeServerModule::TYPE];
    }

    public function test(string $type, array $connection, array $httpOptions): Result
    {
        $this->tested[] = Cast::toString($connection['address'] ?? '');

        return Result::successWithObject(new ConnectionTestPass('Connected to FakeServer 1.0.', '1.0'));
    }
}
