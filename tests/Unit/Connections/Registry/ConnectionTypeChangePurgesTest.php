<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Registry\ConnectionTypeChangePurges;
use App\Core\Models\Result;
use ArrayObject;
use PHPUnit\Framework\TestCase;

/** Every purge runs in order, and the first failure stops the rest. */
final class ConnectionTypeChangePurgesTest extends TestCase
{
    public function testEveryPurgeRunsInOrderForTheConnection(): void
    {
        /** @var ArrayObject<int, string> $calls */
        $calls = new ArrayObject();
        $purges = new ConnectionTypeChangePurges(
            $this->purge('satellites', $calls, true),
            $this->purge('tags', $calls, true),
        );

        $result = $purges->purgeConnection(7);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['satellites:7', 'tags:7'], $calls->getArrayCopy());
    }

    public function testTheFirstFailureIsReturnedAndStopsTheRest(): void
    {
        /** @var ArrayObject<int, string> $calls */
        $calls = new ArrayObject();
        $purges = new ConnectionTypeChangePurges(
            $this->purge('satellites', $calls, false),
            $this->purge('tags', $calls, true),
        );

        $result = $purges->purgeConnection(7);

        self::assertTrue($result->isFailure());
        self::assertSame('satellites failed', $result->getMessage());
        self::assertSame(['satellites:7'], $calls->getArrayCopy());
    }

    /** @param ArrayObject<int, string> $calls */
    private function purge(string $name, ArrayObject $calls, bool $succeeds): ConnectionTypeChangePurge
    {
        return new class ($name, $calls, $succeeds) implements ConnectionTypeChangePurge {
            /** @param ArrayObject<int, string> $calls */
            public function __construct(
                private readonly string $name,
                private readonly ArrayObject $calls,
                private readonly bool $succeeds,
            ) {}

            public function purgeConnection(int $connectionId): Result
            {
                $this->calls->append($this->name . ':' . $connectionId);

                return $this->succeeds
                    ? Result::success($this->name . ' purged')
                    : Result::runtimeFailure($this->name . ' failed');
            }
        };
    }
}
