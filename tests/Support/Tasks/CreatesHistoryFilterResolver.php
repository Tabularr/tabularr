<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Config\Config;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Services\TaskHistoryFilterResolver;

/** Creates history request filters with a configured client mount. */
trait CreatesHistoryFilterResolver
{
    private function historyFilterResolver(TaskRegistry $registry): TaskHistoryFilterResolver
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap(['Z:' => '/srv/library/media']));

        return new TaskHistoryFilterResolver($registry, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
    }
}
