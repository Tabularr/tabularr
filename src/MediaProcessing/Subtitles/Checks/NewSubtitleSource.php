<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * Where a subtitle on the New Subtitles page came from, which `media_new_subtitles.source_kind`
 * stores. Every source is outside Tabularr, because the page never lists what Tabularr's own
 * work makes. {@see self::Extraction}, {@see self::Task}, and {@see self::Checked} are sources
 * that nothing gives a new row now, and they stay so the rows a database already holds read right.
 */
enum NewSubtitleSource: string
{
    /** A library scan found the subtitle file, or a run of a task reached the file before any scan had found it. */
    case Scan = 'scan';

    /** A person uploaded the subtitle file in the browser, or imported it from a folder outside the library. */
    case Upload = 'upload';

    /** A task extracted the subtitle from a track inside its video, before the page left Tabularr's own work off. */
    case Extraction = 'extraction';

    /**
     * A task wrote the subtitle file or made the video that holds the track, or a run was the first
     * to see the file, before the page left Tabularr's own work off.
     */
    case Task = 'task';

    /** A person's own script task brought the subtitle file. */
    case Script = 'script';

    /** Bazarr downloaded the subtitle and called Tabularr's trigger. */
    case Bazarr = 'bazarr';

    /** A subtitle track inside a video that a scan found or a person's script task made. */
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
     * came from. A file a person uploaded in Tabularr or a script task wrote comes from no subtitle
     * manager.
     */
    public function mayComeFromASubtitleManager(): bool
    {
        return match ($this) {
            self::Bazarr, self::Scan, self::Library => true,
            self::Upload, self::Extraction, self::Task, self::Script, self::Embedded, self::Checked => false,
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
