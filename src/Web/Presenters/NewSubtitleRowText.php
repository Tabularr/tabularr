<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\TitleYear;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;

/**
 * The words of one New Subtitles row: its group's heading, its episode, where it came from, and
 * why it waits again, as a short label for the row and as a whole sentence for its tooltip and
 * for the strip of Edit Subtitles.
 *
 * A subtitle that is new says where it came from. A subtitle that waits again says what changed
 * since a person checked it, and a video that changed from outside Tabularr goes with the Still
 * in Sync button.
 */
final class NewSubtitleRowText
{
    /** What a row says when its video changed from outside Tabularr since the subtitle was checked. */
    public const string VIDEO_CHANGED = 'The video changed since you checked this subtitle.';

    /** The title of a row's group, such as "Copper Valley (2019)". */
    public static function groupTitle(NewSubtitleListing $row): string
    {
        return TitleYear::name($row->title, $row->year);
    }

    /** What a group's heading says of a series subtitle whose video is not linked to an episode. */
    public const string EPISODE_NOT_MATCHED = 'Episode not matched';

    /**
     * What follows the title in a group's heading: "Season 2", "Specials", "Movie", or "Episode
     * not matched".
     *
     * Movie comes from the title's kind alone. A subtitle of a series with no season is one whose
     * video Tabularr has not linked to an episode, as when a subtitle manager reports a subtitle
     * before a library scan has found its video, so it is grouped under its series and says so.
     * A title of any other kind, such as an album, says nothing after its name.
     */
    public static function groupSub(NewSubtitleListing $row): string
    {
        if ($row->season !== null) {
            return $row->season === 0 ? 'Specials' : 'Season ' . $row->season;
        }

        return match (MediaKind::fromTitleKind($row->titleKind)) {
            MediaKind::Movie => MediaKind::Movie->titleLabel(),
            MediaKind::Series => self::EPISODE_NOT_MATCHED,
            default => '',
        };
    }

    /** The whole heading of a row's group, which names its box for a screen reader. */
    public static function group(NewSubtitleListing $row): string
    {
        $sub = self::groupSub($row);
        $says = $sub !== '' && ($row->season !== null || MediaKind::fromTitleKind($row->titleKind) !== MediaKind::Movie);

        return self::groupTitle($row) . ($says ? ', ' . $sub : '');
    }

    /** The episode a row's subtitle belongs to, such as S01E02, or empty for a movie. */
    public static function episode(NewSubtitleListing $row): string
    {
        if ($row->season === null || $row->episode === null) {
            return '';
        }

        return EpisodeCode::episode($row->season, $row->episode);
    }

    /**
     * What tells a video apart from another video of the same movie, such as Bluray-1080p: the
     * quality Radarr or Sonarr holds, or the one Tabularr read from the file's name, else the
     * resolution, such as 1080p, or empty when nothing holds either. A release group, which the
     * caller passes only when another video of the movie draws the same label, follows after a
     * space, as in WEBDL-1080p TURG, and a video codec, which the caller passes only when another
     * video draws the same group too, follows the group the same way, as in Bluray-1080p NCmt x265.
     * When neither a quality nor a resolution is held, as before MediaInfo reads a video whose name
     * holds neither, the video's file name names it, so two such videos are still told apart.
     */
    public static function release(?string $quality, ?int $resolution, ?string $group = null, ?string $codec = null, string $fileName = ''): string
    {
        $quality = trim((string) $quality);
        $release = $quality !== '' ? $quality : ($resolution === null || $resolution <= 0 ? trim($fileName) : $resolution . 'p');

        return trim(implode(' ', array_filter([$release, trim((string) $group), trim((string) $codec)], static fn(string $part): bool => $part !== '')));
    }

    /**
     * The end of a subtitle file's name after its video's own name, such as `.en.sdh.srt`, which
     * says what the name tells a player, or the whole name when it does not start with the
     * video's name or no video is known.
     */
    public static function nameAfterVideo(string $fileName, ?string $videoFileName): string
    {
        $stem = $videoFileName === null || $videoFileName === '' ? '' : pathinfo($videoFileName, PATHINFO_FILENAME);
        if ($stem === '' || !str_starts_with($fileName, $stem) || strlen($fileName) === strlen($stem)) {
            return $fileName;
        }

        return substr($fileName, strlen($stem));
    }

    /**
     * The subtitle's name for a screen reader and a tooltip: the file's name, or the track's
     * number and the video's name.
     */
    public static function file(NewSubtitleListing $row): string
    {
        return $row->isTrack() ? 'Track ' . $row->trackNumber . ' in ' . $row->fileName : $row->fileName;
    }

    /** Where the subtitle came from, as the Source column names it. */
    public static function sourceLabel(NewSubtitleSource $source): string
    {
        return match ($source) {
            NewSubtitleSource::Bazarr => 'From Bazarr',
            NewSubtitleSource::Scan, NewSubtitleSource::Embedded => 'From a scan',
            NewSubtitleSource::Upload => 'Uploaded',
            NewSubtitleSource::Extraction => 'Extracted',
            NewSubtitleSource::Task => 'From a task',
            NewSubtitleSource::Library => 'Already in the library',
            NewSubtitleSource::Checked => 'Checked in Edit Subtitles',
        };
    }

    /**
     * The short label of why a row waits again, or empty for a new subtitle, which says nothing
     * in Alerts about why it waits.
     */
    public static function reasonLabel(NewSubtitleReason $reason): string
    {
        return match ($reason) {
            NewSubtitleReason::New => '',
            NewSubtitleReason::VideoChanged => 'Video changed',
            NewSubtitleReason::VideoCut => 'Video cut',
            NewSubtitleReason::SubtitleReplaced => 'File replaced',
            NewSubtitleReason::TimingChanged => 'Timing changed',
        };
    }

    /** The whole sentence of why a row waits again, or empty for a new subtitle. */
    public static function reasonSentence(NewSubtitleReason $reason): string
    {
        return match ($reason) {
            NewSubtitleReason::New => '',
            NewSubtitleReason::VideoChanged => self::VIDEO_CHANGED,
            NewSubtitleReason::VideoCut => 'A task cut, split, or joined the video since you checked this subtitle.',
            NewSubtitleReason::SubtitleReplaced => 'The subtitle file was replaced since you checked it.',
            NewSubtitleReason::TimingChanged => 'A task changed the timing of this subtitle since you checked it.',
        };
    }

    /** Whether the row offers Still Fits the Video in place of Checked. */
    public static function offersStillInSync(NewSubtitleListing $row): bool
    {
        return $row->reason === NewSubtitleReason::VideoChanged;
    }
}
