<?php

declare(strict_types=1);

namespace Tests\Support\MediaServer;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Owed\RenamedFileReads;
use App\MediaServer\Sync\ReadableMediaServers;
use App\MediaServer\Sync\RenamedSeriesReads;
use Override;

/** The renamed files media servers are awaited to list, over a test's database and the servers it names. */
final class RenamedSeriesReadsFactory
{
    /** @param list<int> $connectionIds The servers a timed read can confirm a change on. */
    public static function confirmingOn(MainDatabase $main, LoggerInterface $logger, SqliteRunnerFactory $factory, array $connectionIds = [1, 2, 3]): RenamedSeriesReads
    {
        $servers = new class ($connectionIds) extends ReadableMediaServers {
            /** @param list<int> $connectionIds */
            public function __construct(private readonly array $connectionIds)
            {
                // The parent's dependencies are not built, because the one read used is overridden.
            }

            #[Override]
            public function confirming(bool $appChange): array
            {
                return $this->connectionIds;
            }
        };

        return new RenamedSeriesReads(new RenamedFileReads($main, $logger, $factory), $servers, new ResultHandler($logger));
    }
}
