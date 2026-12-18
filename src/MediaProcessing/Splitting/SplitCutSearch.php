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
     * @param list<float>|null $expectedShares where each cut is expected, as a share of the file's
     *        runtime from 0 to 1 in cut order, or null for the even share, where the cut before
     *        episode k + 1 of n is expected at k / n of the runtime
     * @param float|null $seriesEpisodeSeconds how long the series' files that hold one episode
     *        each run, as {@see SeriesEpisodeLength} reads it, or null when too few such files are
     *        known
     * @param bool $weakSigns whether a window with no black screen and no chapter mark is read
     *        again for a nearly black screen and a scene change during a silence, which then
     *        places the cut that nothing confirms
     */
    public function __construct(
        public float $windowRatio,
        public float $introPaddingSeconds,
        public int $downscaleFactor,
        public array $episodeRuntimes = [],
        public ?array $expectedShares = null,
        public ?float $seriesEpisodeSeconds = null,
        public bool $weakSigns = false,
    ) {}

    /**
     * How many episodes the file seems to hold, when both its episodes' stored runtimes and the
     * length of the series' other files say it holds fewer than its name gives, or null otherwise.
     *
     * Either measure alone is often wrong: a children's series whose providers give each story
     * the half hour of its broadcast slot runs short of its runtimes, and a series whose files
     * each hold two stories under one number runs as long as one of its files. Only where both
     * agree is the file taken to hold fewer.
     */
    public function episodesHeld(float $durationSeconds, int $episodeCount): ?int
    {
        if ($this->runtimesBeyond($durationSeconds, $episodeCount) === null
            || $this->seriesEpisodeSeconds === null || $this->seriesEpisodeSeconds <= 0.0) {
            return null;
        }
        $held = max(1, (int) round($durationSeconds / $this->seriesEpisodeSeconds));

        return $held < $episodeCount ? $held : null;
    }

    /** Where the cut before episode $k + 1 of $episodeCount is expected, in seconds. */
    public function expectedAt(int $k, int $episodeCount, float $durationSeconds): float
    {
        $share = $this->expectedShares[$k - 1] ?? null;

        return $share !== null ? $durationSeconds * $share : ($durationSeconds * $k) / $episodeCount;
    }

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
