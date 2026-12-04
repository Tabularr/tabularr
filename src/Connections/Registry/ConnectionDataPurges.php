<?php

declare(strict_types=1);

namespace App\Connections\Registry;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/** Runs each domain's part of clearing a connection's data, in order, as one purge. */
final readonly class ConnectionDataPurges implements ConnectionDataPurge
{
    /** @var list<ConnectionDataPurge> */
    private array $purges;

    public function __construct(ConnectionDataPurge ...$purges)
    {
        $this->purges = array_values($purges);
    }

    public function clear(int $connectionId): \Generator
    {
        foreach ($this->purges as $purge) {
            foreach ($purge->clear($connectionId) as $step) {
                yield $step;
                if ($step->isFailure()) {
                    return;
                }
            }
        }
    }

    public function countData(int $connectionId): Result
    {
        $counts = [];
        foreach ($this->purges as $purge) {
            $counted = $purge->countData($connectionId);
            if ($counted->isFailure()) {
                return $counted;
            }
            array_push($counts, ...$counted->getValue());
        }

        return Result::successWithArray($counts, 'Connection data counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
