<?php

declare(strict_types=1);

namespace Tests\Support\MediaManager;

use App\Library\Release\ReleaseFacts;
use App\MediaManager\Models\MediaManagerQualityChoice;
use App\MediaManager\Models\MediaManagerReleaseTarget;

/** A `fakemanager` file that holds the release group and offers the qualities a test gives it. */
final readonly class FakeManagerReleaseTarget implements MediaManagerReleaseTarget
{
    /** @param array<string, MediaManagerQualityChoice> $choices */
    public function __construct(private array $choices = []) {}

    /** A quality whose key is its name in lowercase. */
    public static function choice(string $name): MediaManagerQualityChoice
    {
        return new MediaManagerQualityChoice(strtolower($name), $name, null, null, $name);
    }

    public function type(): string
    {
        return FakeManager::TYPE;
    }

    public function connectionName(): string
    {
        return 'Fake';
    }

    public function facts(): ReleaseFacts
    {
        return new ReleaseFacts(null, null, 'Lossless', null, 'FAKE', null, false, false, null);
    }

    public function fields(): array
    {
        return ['release_group'];
    }

    public function choices(): array
    {
        return $this->choices;
    }

    public function qualityKey(string $qualityName): string
    {
        return 'fake:' . strtolower($qualityName);
    }
}
