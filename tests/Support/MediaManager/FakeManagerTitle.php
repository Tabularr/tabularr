<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\MediaManager\Models\MediaManagerTitle;

/** One title {@see FakeManager} holds, named by its folder. */
final readonly class FakeManagerTitle implements MediaManagerTitle
{
    public function __construct(public string $titlePath) {}

    public function type(): string
    {
        return FakeManager::TYPE;
    }

    public function connectionName(): string
    {
        return 'Fake';
    }
    public function displayName(): string
    {
        return ConnectionTypeCatalog::displayName($this->connectionName(), $this->type());
    }
}
