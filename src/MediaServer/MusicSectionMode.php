<?php

declare(strict_types=1);

namespace App\MediaServer;

use App\Config\Model\MediaKind;

/**
 * Which of a media server's sections a pass may walk, split on whether the section holds
 * music. See docs/LIBRARY_SCAN_CONTRACT.md "Fetching less is only allowed".
 *
 * The split is at section level and cannot become title level. A scan that runs its
 * satellites in a lane beside the media-info phase holds back music whose tags that phase is
 * still extracting: track and entry attach resolves `media_volumes.number`,
 * `media_entries.number` and `media_entry_items`, and
 * {@see \App\Library\Identity\MusicTagIdentityRefiner} re-links those rows while the
 * phase runs. An attach taken against pre-refinement links is wrong.
 *
 * Walking the section and skipping the deferred titles inside it is the implementation that
 * must not be built, because a completed walk advances the section's freshness watermark.
 * Skip a title inside a walk that then stamps the section, and the next scan's incremental
 * pass sees an unchanged watermark and never revisits it, so a wrong attach that survives a
 * crash between the waves survives indefinitely. Skipping the whole section leaves its
 * watermark untouched, so the same crash means the next scan walks it and the failure heals
 * itself.
 *
 * That correctness costs coarseness: when any album is deferred, every music section waits
 * for wave 2. A pass with deferred albums is one where music content changed, and such a
 * section needs its post-refinement walk anyway.
 */
enum MusicSectionMode
{
    /** Every section, music included, which is the default and every non-lane pass. */
    case Include;

    /** Music sections are left alone, watermark included, which is a wave-1 lane. */
    case Exclude;

    /** Only music sections, which is wave 2 walking what the lane skipped. */
    case Only;

    /**
     * Whether a section of this kind may be walked under this mode.
     *
     * Each adapter maps its server's section type to the kind, so Plex's `artist` and the
     * Jellyfin family's `music` both arrive here as {@see MediaKind::Music}. A section with no
     * kind is not music.
     */
    public function allows(?MediaKind $sectionKind): bool
    {
        $sectionIsMusic = $sectionKind === MediaKind::Music;

        return match ($this) {
            self::Include => true,
            self::Exclude => !$sectionIsMusic,
            self::Only => $sectionIsMusic,
        };
    }

    /**
     * A clause naming this half of the split for a log line, empty for the whole library.
     *
     * A split pass reports numbers that make sense only once the reader knows which half it
     * looked at. A wave-2 music pass over an all-movie connection legitimately walks nothing,
     * and a lane that skipped every music section legitimately leaves them for later.
     * Unlabeled, both read as a pass that found nothing when it should have.
     */
    public function logLabel(): string
    {
        return match ($this) {
            self::Include => '',
            self::Exclude => ' non-music',
            self::Only => ' music-only',
        };
    }
}
