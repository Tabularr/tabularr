<?php

declare(strict_types=1);

namespace PresetSite\Host;

use PresetSite\Backup\Outcome;
use PresetSite\Backup\WeeklyExport;
use PresetSite\Catalog\Catalog;
use PresetSite\Community\PublicPresets;
use PresetSite\Database\Database;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Releases\ShownRelease;

/**
 * The work of the week: the export of the public presets people made.
 */
final class Weekly
{
    /** Runs on a tree and answers the exit code. */
    public static function run(string $root, int $now): int
    {
        $log    = new SiteLog($root, $now);
        $config = HostConfig::load($root);
        if (!$config instanceof HostConfig) {
            return self::fail($log, $config ?? 'There is no config file.');
        }
        if (Switches::load($root)->readOnly) {
            print "The website is read only, so no export replaces an older one.\n";

            return 0;
        }
        try {
            $database = new Database($config, true);
            $export   = (new WeeklyExport($root, new PublicPresets($database, new ShownRelease($database, Catalog::load($root))), $config->url, $now))->write();
        } catch (DatabaseFailure $failure) {
            $export = Outcome::bad($failure->getMessage());
        }
        if (!$export->isGood) {
            return self::fail($log, 'There is no export of this week. ' . $export->says);
        }
        print "Exported {$export->says}.\n";

        return 0;
    }

    private static function fail(SiteLog $log, string $line): int
    {
        $log->write($line);
        print $line . "\n";

        return 1;
    }
}
