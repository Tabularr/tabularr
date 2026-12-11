<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * Where a subtitle on the New Subtitles page came from, which `media_new_subtitles.source_kind`
 * stores.
 */
enum NewSubtitleSource: string
{
    /** A library scan found the subtitle file. */
    case Scan = 'scan';

    /** A person uploaded the subtitle file in the browser. */
    case Upload = 'upload';

    /** A task extracted the subtitle from a track inside its video. */
    case Extraction = 'extraction';

    /** A task wrote the subtitle file, such as a conversion or a translation. */
    case Task = 'task';

    /** Bazarr downloaded the subtitle and called Tabularr's trigger. */
    case Bazarr = 'bazarr';

    /** A subtitle track inside a video, which a scan or a task read. */
    case Embedded = 'embedded';

    /** A person listed the subtitles a library already held, with the page's button for that library. */
    case Library = 'library';

    /**
     * A subtitle the page did not list that a timing saved in Edit Subtitles added as checked.
     * Nothing adds a row with this source now, because a timing change leaves a subtitle waiting
     * for a person, and the case stays so that the rows a database already holds keep their
     * source, "Checked in Edit Subtitles", and are not read as found by a scan.
     */
    case Checked = 'checked';

    /**
     * Whether a subtitle file listed this way may be one a subtitle manager such as Bazarr
     * downloaded or someone uploaded there, so its history is read for it. Bazarr's trigger says
     * so, and a scan or a listing of a library's subtitles finds a file without knowing where it
     * came from. A file a person uploaded in Tabularr or a task wrote is Tabularr's own.
     */
    public function mayComeFromASubtitleManager(): bool
    {
        return match ($this) {
            self::Bazarr, self::Scan, self::Library => true,
            self::Upload, self::Extraction, self::Task, self::Embedded, self::Checked => false,
        };
    }

    /**
     * The values of the sources for which {@see mayComeFromASubtitleManager()} is true, which a
     * query binds as a list.
     *
     * @return list<string>
     */
    public static function fromASubtitleManager(): array
    {
        return array_values(array_map(static fn(self $source): string => $source->value, array_filter(self::cases(), static fn(self $source): bool => $source->mayComeFromASubtitleManager())));
    }
}
