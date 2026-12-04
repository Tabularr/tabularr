<?php

declare(strict_types=1);

namespace App\Fixture\ScanFence\Scanner;

use App\Fixture\ScanFence\Server\Request;
use App\Fixture\ScanFence\Server\Sync;

final class Runner
{
    public function run(Sync $sync, Fence $fence): void
    {
        $sync->readPaths(['/media/Shows/One']);
        $sync->readFenced($fence->select(['/media/Shows/One']));
        $sync->readOwed('sonarr', $fence, true);
        $sync->readOwed('sonarr', fence: $fence);
        $sync->readWithOptionalFence();
        $sync->readWithOptionalFence(null);
        $sync->countThings([1, 2]);
        $sync->readFolder('/media/Shows/One');
        $sync->allowedPaths(['/media/Shows/One']);
        Sync::fromRoots(null);
        new Request(pendingTitlePaths: ['/media/Shows/Two']);
        new Request();
        $fence = Fence::selected(['/media/Shows/One']);
    }
}
