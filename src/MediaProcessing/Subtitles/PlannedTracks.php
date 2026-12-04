<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

/**
 * The embedded tracks a plan names in one video, by stream order, with the Keep and Remove
 * choices for each.
 *
 * A pipeline given this processes these tracks and no other, whatever their language, so
 * the plan replaces the task's language list. The format filter and the cleaner's own
 * language gate still apply.
 */
final readonly class PlannedTracks
{
    /** @param array<int, array<string, 'keep'|'remove'>> $lineOverridesByStreamOrder */
    public function __construct(private array $lineOverridesByStreamOrder) {}

    /** Whether the plan names this track. */
    public function includes(SubtitleTrack $track): bool
    {
        $streamOrder = $track->getStreamOrder();

        return $streamOrder !== null && array_key_exists($streamOrder, $this->lineOverridesByStreamOrder);
    }

    /**
     * The Keep and Remove choices for this track, keyed by `CleanCueIdentity`.
     *
     * @return array<string, 'keep'|'remove'>
     */
    public function lineOverrides(SubtitleTrack $track): array
    {
        $streamOrder = $track->getStreamOrder();

        return $streamOrder === null ? [] : ($this->lineOverridesByStreamOrder[$streamOrder] ?? []);
    }

    /** @return list<int> the planned stream orders, ascending */
    public function streamOrders(): array
    {
        $orders = array_keys($this->lineOverridesByStreamOrder);
        sort($orders);

        return $orders;
    }
}
