<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

use App\Config\SettingsRegistry;

/**
 * What a scan's walk found to do: the files it already knows and its new files, each by cost
 * class, and the new titles they name. It sizes every step of a walking scan's progress bar once
 * the walk returns, before any step after the walk reports a count of its own.
 *
 * `$unwalkedFiles` is the planner's count of the files in slices not walked yet, which the
 * database already holds. `$newSeriesTitles` are the series among the new titles that are not
 * music, which a metadata provider reads at a series' cost. `$newMusicArtists` are the folders
 * that hold the new music titles, one an artist, which a media manager that walks artists reads
 * once each.
 */
final readonly class ScanWorkload
{
    public function __construct(
        public int $knownAudioFiles = 0,
        public int $knownOtherFiles = 0,
        public int $newAudioFiles = 0,
        public int $newVideoFiles = 0,
        public int $newOtherFiles = 0,
        public int $newMusicTitles = 0,
        public int $newOtherTitles = 0,
        public int $unwalkedFiles = 0,
        public int $newSeriesTitles = 0,
        public int $newMusicArtists = 0,
    ) {}

    public function newFiles(): int
    {
        return $this->newAudioFiles + $this->newVideoFiles + $this->newOtherFiles;
    }

    public function newTitles(): int
    {
        return $this->newMusicTitles + $this->newOtherTitles;
    }

    /**
     * This workload with the new media files the walk has yet to reach, `$audioFiles` audio and
     * `$otherFiles` video, added in the mix it has walked so far. The files with no media
     * and the titles follow the walked files' ratios, and a class with none walked yet takes
     * {@see SettingsRegistry::SCAN_AUDIO_FILES_PER_TITLE} or
     * {@see SettingsRegistry::SCAN_OTHER_FILES_PER_TITLE}.
     */
    public function withUnwalkedNewFiles(int $audioFiles, int $otherFiles): self
    {
        $audioFiles = max(0, $audioFiles);
        $otherFiles = max(0, $otherFiles);
        if ($audioFiles + $otherFiles === 0) {
            return $this;
        }
        $media = $this->newAudioFiles + $this->newVideoFiles;
        $withoutMedia = $media > 0 ? (int) round(($audioFiles + $otherFiles) * $this->newOtherFiles / $media) : 0;
        $musicTitles = $this->newAudioFiles > 0
            ? $audioFiles * $this->newMusicTitles / $this->newAudioFiles
            : $audioFiles / SettingsRegistry::SCAN_AUDIO_FILES_PER_TITLE;
        $otherTitles = $this->newVideoFiles + $this->newOtherFiles > 0
            ? ($otherFiles + $withoutMedia) * $this->newOtherTitles / ($this->newVideoFiles + $this->newOtherFiles)
            : $otherFiles / SettingsRegistry::SCAN_OTHER_FILES_PER_TITLE;

        return new self(
            $this->knownAudioFiles,
            $this->knownOtherFiles,
            $this->newAudioFiles + $audioFiles,
            $this->newVideoFiles + $otherFiles,
            $this->newOtherFiles + $withoutMedia,
            $this->newMusicTitles + (int) round($musicTitles),
            $this->newOtherTitles + (int) round($otherTitles),
            $this->unwalkedFiles,
            $this->newSeriesTitles + ($this->newOtherTitles > 0 ? (int) round($otherTitles * $this->newSeriesTitles / $this->newOtherTitles) : 0),
            $this->newMusicArtists + ($this->newMusicTitles > 0 ? (int) round($musicTitles * $this->newMusicArtists / $this->newMusicTitles) : 0),
        );
    }

    /** This slice's workload added to an earlier one's, with the latest planner count of the slices still to walk. */
    public function plus(self $slice): self
    {
        return new self(
            $this->knownAudioFiles + $slice->knownAudioFiles,
            $this->knownOtherFiles + $slice->knownOtherFiles,
            $this->newAudioFiles + $slice->newAudioFiles,
            $this->newVideoFiles + $slice->newVideoFiles,
            $this->newOtherFiles + $slice->newOtherFiles,
            $this->newMusicTitles + $slice->newMusicTitles,
            $this->newOtherTitles + $slice->newOtherTitles,
            $slice->unwalkedFiles,
            $this->newSeriesTitles + $slice->newSeriesTitles,
            $this->newMusicArtists + $slice->newMusicArtists,
        );
    }
}
