<?php

declare(strict_types=1);

namespace PresetSite\Host;

use PresetSite\Accounts\Limits;
use PresetSite\Accounts\People;
use PresetSite\Accounts\Sessions;
use PresetSite\Accounts\SignInAttempts;
use PresetSite\Backup\Dump;
use PresetSite\Backup\Outcome;
use PresetSite\Catalog\Catalog;
use PresetSite\Database\Database;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Ratings\Bursts;
use PresetSite\Ratings\Scores;
use PresetSite\Reports\Reports;
use PresetSite\Reviews\Decisions;
use PresetSite\Submissions\Drafts;

/**
 * The work of the night: deleting what is kept no longer, counting the ratings again, listing their bursts,
 * and the backup. What is deleted is in no later backup, because the backup comes last.
 */
final class Nightly
{
    /** The presets that were removed two years ago and have no author who could still read why. */
    private const string NOBODYS = 'DELETE FROM presets WHERE author IS NULL AND public_number IS NULL AND NOT EXISTS (SELECT 1 FROM versions v WHERE v.preset = presets.id AND v.decided_at >= ?)';

    /** Runs on a tree and answers the exit code. */
    public static function run(string $root, int $now): int
    {
        $log    = new SiteLog($root, $now);
        $config = HostConfig::load($root);
        if (!$config instanceof HostConfig) {
            return self::fail($log, $config ?? 'There is no config file.');
        }
        if (Switches::load($root)->readOnly) {
            print "The website is read only, so nothing was deleted, and no backup replaces an older one.\n";

            return 0;
        }
        $database = new Database($config);
        try {
            print self::work($database, $config, Catalog::load($root), $now);
        } catch (DatabaseFailure $failure) {
            return self::fail($log, 'The night\'s work stopped. ' . $failure->getMessage());
        }
        $log->trim();
        try {
            $backup = (new Dump($root, $database, $now))->write();
        } catch (DatabaseFailure $failure) {
            $backup = Outcome::bad($failure->getMessage());
        }
        if (!$backup->isGood) {
            return self::fail($log, 'There is no backup of this night. ' . $backup->says);
        }
        print "Backup: {$backup->says}.\n";

        return 0;
    }

    /** What a night does to the database, and what it says of it. */
    public static function work(Database $database, HostConfig $config, Catalog $catalog, int $now): string
    {
        $scores   = new Scores($database);
        $sessions = (new Sessions($database, $config, $now))->deleteEnded();
        (new SignInAttempts($database, $now))->deleteEnded();
        (new Drafts($database, $now))->deleteOld();
        (new Limits($database, $now))->forget();
        (new Decisions($database, $now))->deleteOld();
        $reports = (new Reports($database, $catalog, $now))->deleteOld();
        $database->change(self::NOBODYS, [gmdate('Y-m-d H:i:s', (int) strtotime('-24 months', $now))]);
        $unused = (new People($database, $scores, $now))->deleteUnused();
        $scores->countAll();

        return sprintf("Deleted %d ended sessions, %d unused accounts, and %d old reports. Bursts of ratings: %d.\n", $sessions, $unused, $reports, (new Bursts($database, $catalog, $now))->find());
    }

    private static function fail(SiteLog $log, string $line): int
    {
        $log->write($line);
        print $line . "\n";

        return 1;
    }
}
