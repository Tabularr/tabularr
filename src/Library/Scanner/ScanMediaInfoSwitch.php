<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Config;
use App\Library\ValueObjects\ScanGates;
use App\MediaInfo\DetailedMediaInfoMode;

/**
 * The setting Read MediaInfo in Library Scans, which decides whether a library scan reads the
 * MediaInfo of the files it finds or leaves them for Read Missing MediaInfo, and the setting
 * Detailed MediaInfo, which decides how many of them a scan may read in detail itself.
 *
 * It is on by default, and a scan then reads every new file's MediaInfo in the same scan, as
 * docs/LIBRARY_SCAN_CONTRACT.md "The library scan contract" requires. Off, which is meant for
 * testing and for libraries on disks that read slowly, every library scan leaves the mediainfo
 * gap-fill out and reads everything else a new file needs, so the files wait until Read Missing
 * MediaInfo reads them or a scan runs with the setting on again. Scan & Update, Deep Scan &
 * Update, and a scan the folder watcher queues are library scans too. A forced read of MediaInfo,
 * such as Re-read MediaInfo, is a person's request for MediaInfo and is never left out.
 *
 * While Detailed MediaInfo is Automatic, a scan whose gap-fill reads up to
 * {@see DetailedMediaInfoMode::AUTOMATIC_DETAILED_FILES} files reads them in detail, and one that
 * reads more reads them fast and leaves the detailed read to Read Detailed MediaInfo. The scans
 * the folder watcher queues get the same gates, so they follow the same rule.
 *
 * The settings are read when a scan starts, so a change applies to the next scan and never to
 * one that is running.
 */
final class ScanMediaInfoSwitch
{
    /** The key of the setting in {@see \App\Config\SettingsRegistry}. */
    public const string SETTING = 'scan.read_mediainfo';

    public function __construct(private readonly Config $config) {}

    /** Whether a library scan reads the MediaInfo of the files it finds. */
    public function readsMediaInfo(): bool
    {
        return $this->config->settingBool(self::SETTING);
    }

    /**
     * The gates a scan runs with: the given ones while the setting is on, and the same gates
     * with the mediainfo gap-fill left unread while it is off, each with the number of files
     * Detailed MediaInfo lets the gap-fill read in detail.
     */
    public function apply(ScanGates $gates): ScanGates
    {
        $gates = $this->readsMediaInfo() ? $gates : $gates->leavingMediaInfoUnread();

        return $gates->readingMediaInfoInDetailUpTo(
            DetailedMediaInfoMode::fromStored($this->config->settingString(DetailedMediaInfoMode::SETTING))->detailedScanLimit(),
        );
    }
}
