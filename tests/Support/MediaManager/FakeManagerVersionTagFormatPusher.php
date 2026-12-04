<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Core\Models\Result;
use App\MediaManager\MediaManagerVersionTagFormatPusher;

/** `fakemanager`'s version tag format pusher, which reports one created format per push. */
final class FakeManagerVersionTagFormatPusher implements MediaManagerVersionTagFormatPusher
{
    /** @var list<array{?string, ?int}> */
    public array $pushes = [];

    public function types(): array
    {
        return [FakeManager::TYPE];
    }

    public function push(?string $prefix = null, ?int $count = null): Result
    {
        $this->pushes[] = [$prefix, $count];

        return Result::successWithArray([[
            'connectionName'      => 'Fake',
            'type'                => FakeManager::TYPE,
            'created'             => 1,
            'alreadyPresent'      => 0,
            'repaired'            => 0,
            'failed'              => 0,
            'createdNames'        => [$prefix . 'v1'],
            'alreadyPresentNames' => [],
            'repairedNames'       => [],
            'failedNames'         => [],
            'message'             => 'Fake: created ' . $prefix . 'v1.',
        ]]);
    }
}
