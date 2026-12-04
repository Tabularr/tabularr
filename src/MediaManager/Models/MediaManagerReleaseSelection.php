<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

use App\Library\Release\ReleaseQualityKey;

/** The verified targets and unavailable files for a release edit, keyed by media file id. */
final readonly class MediaManagerReleaseSelection
{
    /** @param array<int, MediaManagerReleaseTarget> $targets
     * @param array<int, string> $unavailable
     * @param list<int> $connectedIds
     */
    public function __construct(public array $targets = [], public array $unavailable = [], public array $connectedIds = []) {}

    /** @return array<string, MediaManagerQualityChoice> the choices every target offers, as the first target holds them */
    public function choices(): array
    {
        $choices = null;
        foreach ($this->targets as $target) {
            $choices = $choices === null ? $target->choices() : array_intersect_key($choices, $target->choices());
        }
        return $choices ?? [];
    }

    /**
     * The choice key a quality name stands for, as the first target gives it.
     *
     * With no target, {@see ReleaseQualityKey} keys it, so the two remux spellings still match.
     */
    public function qualityKey(string $qualityName): string
    {
        foreach ($this->targets as $target) {
            return $target->qualityKey($qualityName);
        }

        return ReleaseQualityKey::forName($qualityName);
    }
}
