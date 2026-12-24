<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * A subtitle track that a run wrote into a copy of a video that waits in Staged Files: the row it
 * waits in, its video in the library by its ID and its path, the copy it is in, its place among the copy's subtitle tracks
 * counted from 0, its title, language, and flags as the run left them with the two-letter code its
 * language chip shows, the format its text is read in, and the copy's size and modified time when
 * the row was read, which an edit of the track compares before it writes.
 *
 * Edit Subtitles lists it with its video, and only its Edit step changes it, because every other
 * step rewrites the video in the library and not the copy.
 */
final readonly class WaitingVideoTrack
{
    /** Why a step other than Edit leaves a track of a waiting copy, which Edit Subtitles shows on the step and Apply refuses with. */
    /** The start of the key of every such track, which no other kind of subtitle's key has. */
    public const string KEY_PREFIX = 'staged:';

    public const string ONLY_EDIT = 'This track is in a copy that waits in *Staged Files*, so only the *Edit* and *Spelling* steps change it now. The other steps work on it once you accept the output.';

    public function __construct(
        public int $stagedId,
        public int $videoId,
        public string $videoPath,
        public string $copyPath,
        public int $track,
        public string $title,
        public string $language,
        public string $languageCode,
        public string $format,
        public bool $forced,
        public bool $default,
        public SourceFingerprint $fingerprint,
    ) {}

    /**
     * The key Edit Subtitles names the track by, which no track of a library video has. It starts
     * with the video's ID, as every key does, because an Apply reads the videos it names from them.
     */
    public function key(): string
    {
        return self::keyOf($this->videoId, $this->stagedId, $this->track);
    }

    /** The key of track `$track` of the copy of video `$videoId` that waits in staged row `$stagedId`. */
    public static function keyOf(int $videoId, int $stagedId, int $track): string
    {
        return self::KEY_PREFIX . $videoId . ':' . $stagedId . ':track:' . $track;
    }
}
