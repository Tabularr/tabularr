<?php

declare(strict_types=1);

namespace App\MediaInfo;

use App\Core\Utils\NameMark;

/**
 * When Tabularr reads a file's Detailed MediaInfo, the stored values of `scan.detailed_mediainfo`.
 *
 * A library scan reads MediaInfo at {@see MediaInfoParseSpeed::Fast} unless the mode is
 * {@see DuringTheScan}, or the mode is {@see Automatic} and the scan reads no more than
 * {@see AUTOMATIC_DETAILED_FILES} files, which {@see \App\Library\Scanner\ScanMediaInfoSwitch}
 * puts on the gates every scan starts with. The task Read Detailed MediaInfo reads the files a
 * fast read left at {@see MediaInfoParseSpeed::detailed()} unless the mode is {@see Never}.
 * docs/MEDIAINFO_PARSE_SPEED.md records what each level reads and what the later read costs.
 */
enum DetailedMediaInfoMode: string
{
    public const string SETTING = 'scan.detailed_mediainfo';

    /** How much slower During the Scan can make a scan, which Setup's First Scan step shows in bold. */
    public const string SLOWDOWN = 'five to fifteen times slower';

    /**
     * The most files a scan reads the MediaInfo of while {@see Automatic} lets it read them in
     * detail itself. A scan that reads more reads them fast, so they appear sooner.
     */
    public const int AUTOMATIC_DETAILED_FILES = 100;

    /**
     * A scan that finds up to {@see AUTOMATIC_DETAILED_FILES} new files reads them in detail, and
     * one that finds more reads them fast, and Read Detailed MediaInfo reads them in the
     * background afterwards.
     */
    case Automatic = 'auto';

    /** A fast scan only, so a file keeps what the fast read found. */
    case Never = 'never';

    /** A scan reads each file's Detailed MediaInfo itself, which makes the scan slower. */
    case DuringTheScan = 'scan';

    /** The stored value as a case, or {@see Automatic} for a value no case spells. */
    public static function fromStored(string $value): self
    {
        return self::tryFrom(trim($value)) ?? self::Automatic;
    }

    /**
     * The level a library scan, and every other read that is not the detailed one, reads a file
     * at. Under {@see Automatic} it is the fast level, and a scan that reads no more than
     * {@see detailedScanLimit()} files names them to read in detail.
     */
    public function scanSpeed(): MediaInfoParseSpeed
    {
        return $this === self::DuringTheScan ? MediaInfoParseSpeed::detailed() : MediaInfoParseSpeed::Fast;
    }

    /**
     * The most files a scan may read the MediaInfo of and still read them in detail, which is
     * {@see AUTOMATIC_DETAILED_FILES} under {@see Automatic}, and none under the other options,
     * whose scans read every file at {@see scanSpeed()}.
     */
    public function detailedScanLimit(): int
    {
        return $this === self::Automatic ? self::AUTOMATIC_DETAILED_FILES : 0;
    }

    /**
     * Whether Read Detailed MediaInfo reads the files a fast read left by itself. With
     * {@see DuringTheScan} it still does, because files read while another mode was chosen
     * can remain.
     */
    public function readsInBackground(): bool
    {
        return $this !== self::Never;
    }

    /** The option's name on Setup and on the Scanning settings page. */
    public function label(): string
    {
        return match ($this) {
            self::Automatic => 'Automatic',
            self::Never => 'Fast Scan Only',
            self::DuringTheScan => 'During the Scan',
        };
    }

    /** What the option does, as Setup and the Scanning settings page say it. */
    public function description(): string
    {
        return match ($this) {
            self::Automatic => 'When a scan finds up to ' . self::AUTOMATIC_DETAILED_FILES . NameMark::fromStars(' new files, it reads the *Detailed MediaInfo* of each one right away. When it finds more, it reads them fast so they appear sooner, and Tabularr reads the *Detailed MediaInfo* in the background, newest files first.'),
            self::Never => 'A scan reads each file fast and nothing reads it again, so some audio and video details of a file can stay empty or wrong, and a task that needs them leaves that file out.',
            self::DuringTheScan => NameMark::fromStars('A scan reads the *Detailed MediaInfo* of each file itself, which can make the scan ') . self::SLOWDOWN . ' on a single spinning drive, most of all on files with many subtitle tracks.',
        };
    }
}
