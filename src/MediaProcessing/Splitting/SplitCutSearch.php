<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

/**
 * Where {@see SplitCutFinder} looks for each cut of one file, as the run's options set it.
 *
 * The task reads its options once per file and passes them in, because the finder is shared and
 * long-lived and holds no run state.
 */
final readonly class SplitCutSearch
{
    /**
     * A file shorter than this share of its episodes' runtimes added up is taken to hold fewer
     * episodes than its name gives, so a window with no black screen or chapter mark is not
     * searched for weaker signs, which there would find a cut between scenes of one episode.
     */
    public const float FEWER_EPISODES_SHARE = 0.6;

    /**
     * @param float $windowRatio the share of the runtime searched either side of each expected cut
     * @param float $introPaddingSeconds how far after the exact share of the runtime the next
     *              episode's opening is expected to end, which moves each expected cut later
     * @param int $downscaleFactor how many times smaller each frame is read for black screens,
     *            where 1 reads it whole
     * @param list<float|null> $episodeRuntimes the runtime the library stores for each episode
     *        the file is named for, in seconds, or null where it stores none
     */
    public function __construct(
        public float $windowRatio,
        public float $introPaddingSeconds,
        public int $downscaleFactor,
        public array $episodeRuntimes = [],
    ) {}

    /**
     * The runtimes of the file's episodes added up, when the library stores one for every episode
     * and they add up to so much more than the file's length that it seems to hold fewer episodes,
     * or null otherwise.
     */
    public function runtimesBeyond(float $durationSeconds, int $episodeCount): ?float
    {
        if ($episodeCount < 1 || count($this->episodeRuntimes) !== $episodeCount) {
            return null;
        }
        $sum = 0.0;
        foreach ($this->episodeRuntimes as $runtime) {
            if ($runtime === null || $runtime <= 0.0) {
                return null;
            }
            $sum += $runtime;
        }

        return $durationSeconds < self::FEWER_EPISODES_SHARE * $sum ? $sum : null;
    }
}
