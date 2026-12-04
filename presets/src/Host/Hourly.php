<?php

declare(strict_types=1);

namespace PresetSite\Host;

use PresetSite\Accounts\Limits;
use PresetSite\Catalog\Catalog;
use PresetSite\Database\Database;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Drawings\DrawClient;
use PresetSite\GitHub\CurlTransport;
use PresetSite\Mail\MailSender;
use PresetSite\Mail\SmtpMailSender;
use PresetSite\Mail\WaitingMail;
use PresetSite\Releases\Redrawing;
use PresetSite\Releases\ShownRelease;
use Site\Mail\Mailbox;

/**
 * The work of every hour: the counts of the limits that are over, the mail that something waits, and the
 * drawings of a new release.
 */
final class Hourly
{
    /** How long the drawings of one run may take. */
    private const int SECONDS = 240;

    private const string LOCK = 'hourly';

    /** Runs on a tree and answers the exit code. */
    public static function run(string $root, int $now): int
    {
        $log    = new SiteLog($root, $now);
        $config = HostConfig::load($root);
        if (!$config instanceof HostConfig) {
            return self::fail($log, $config ?? 'There is no config file.');
        }
        if (Switches::load($root)->readOnly) {
            print "The website is read only, so nothing was done.\n";

            return 0;
        }
        try {
            $database = new Database($config);
            if (!$database->takeLock(self::LOCK)) {
                print "The hour before is still at work.\n";

                return 0;
            }
            print self::work($database, $config, new SmtpMailSender(new Mailbox($config->mailPassword)), new DrawClient($config, $root, $database, new CurlTransport(DrawClient::SECONDS, DrawClient::MAX_BYTES), $log, $now), Catalog::load($root), $log, $now);
        } catch (DatabaseFailure $failure) {
            return self::fail($log, 'The hour\'s work stopped. ' . $failure->getMessage());
        }

        return 0;
    }

    /** What an hour does, and what it says of it. */
    public static function work(Database $database, HostConfig $config, MailSender $sender, DrawClient $client, Catalog $catalog, SiteLog $log, int $now): string
    {
        $limits = new Limits($database, $now);
        $limits->forget();
        $limits->forgetEnded();
        $mailed    = (new WaitingMail($database, $config, $sender, $log, $now))->send();
        $redrawing = new Redrawing($database, new ShownRelease($database, $catalog), $now);
        $start     = hrtime(true);
        $drawn     = $redrawing->run($client, static fn(): bool => hrtime(true) - $start < self::SECONDS * 1_000_000_000);

        return ($mailed ? 'A mail was sent. ' : 'No mail was due. ') . "Drawn with {$catalog->version}: {$drawn}. Left: {$redrawing->left()}.\n";
    }

    private static function fail(SiteLog $log, string $line): int
    {
        $log->write($line);
        print $line . "\n";

        return 1;
    }
}
