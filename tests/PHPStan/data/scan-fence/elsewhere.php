<?php

declare(strict_types=1);

namespace App\Fixture\ScanFence\Elsewhere;

use App\Fixture\ScanFence\Scanner\Fence;
use App\Fixture\ScanFence\Server\Sync;

final class Task
{
    public function run(Sync $sync): void
    {
        $sync->readPaths(['/media/Shows/One']);
        $sync->readOwed('sonarr', Fence::everyLibrary());
        Fence::selected(['/media/Shows/One']);
        Fence::fromSaved(['paths' => null]);
    }
}
