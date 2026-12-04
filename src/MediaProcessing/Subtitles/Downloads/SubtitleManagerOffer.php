<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Connections\Registry\ConnectionTypeCatalog;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;

/**
 * Which requests a New Subtitles row offers its subtitle manager, and the subtitle manager's
 * name, from the row and the read of the subtitle manager's history that is kept for its
 * subtitle.
 *
 * A row offers Delete and Blacklist and Ask Bazarr to Sync when its subtitle is a file that waits
 * on the page and either Bazarr's trigger listed it or a subtitle manager's history holds it. The
 * history decides, rather than what listed the row, because a subtitle someone uploaded in Bazarr
 * calls no trigger and so arrives through a scan, and so does a download of a Bazarr that has no
 * webhook set up. A subtitle someone uploaded in the subtitle manager came from no provider, so a
 * blacklist entry for it keeps nothing from being downloaded again, and its row offers Move to
 * Trash and Ask Bazarr to Sync but not Delete and Blacklist.
 *
 * The page, the strip of Edit Subtitles, and the request the page sends all ask here, so a row
 * never offers what the request then refuses.
 */
final class SubtitleManagerOffer
{
    /** Why Delete and Blacklist is refused for a subtitle someone uploaded in the subtitle manager. */
    public const string UPLOAD_NOT_BLACKLISTED = 'Someone uploaded this subtitle in Bazarr, so it came from no provider, and a blacklist would keep nothing from being downloaded again. Move it to the trash instead.';

    private function __construct() {}

    /** Whether the row offers the requests to the subtitle manager at all. */
    public static function offers(NewSubtitleListing $listing, ?SubtitleDownloadRecord $download): bool
    {
        if ($listing->isTrack() || !$listing->isWaiting()) {
            return false;
        }

        return $listing->source === NewSubtitleSource::Bazarr || ($download?->heldByManager() ?? false);
    }

    /** Whether the row offers Delete and Blacklist: it offers the requests, and its subtitle is no upload. */
    public static function offersReject(NewSubtitleListing $listing, ?SubtitleDownloadRecord $download): bool
    {
        return self::offers($listing, $download) && !($download?->isUpload() ?? false);
    }

    /**
     * The name of the subtitle manager the row asks, such as Bazarr: the type of the connection
     * whose history holds the subtitle, else Bazarr, whose trigger is the only one that lists a
     * subtitle as a subtitle manager's.
     */
    public static function managerName(?SubtitleDownloadRecord $download): string
    {
        $type = $download !== null && $download->connectionType !== '' ? $download->connectionType : NewSubtitleSource::Bazarr->value;

        return ConnectionTypeCatalog::label($type);
    }
}
