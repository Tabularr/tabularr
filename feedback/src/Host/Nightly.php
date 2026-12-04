<?php

declare(strict_types=1);

namespace FeedbackSite\Host;

use DateInterval;
use DateTimeImmutable;
use FeedbackSite\Mail\Mail;
use FeedbackSite\Store\Database;
use FeedbackSite\Store\DatabaseFailure;

/**
 * The work of every night: each message is deleted 12 months after it arrived.
 */
final class Nightly
{
    /** How long a message is kept, which the form, the README, and the privacy page say. */
    public const int MONTHS = 12;

    /** Rows deleted by one statement, so no statement holds the table for long. */
    private const int PART = 1000;

    private const string LOCK = 'nightly';

    /** Runs on a tree, prints what it did, and answers the exit code. */
    public static function run(string $root, int $now): int
    {
        $config = FeedbackConfig::load($root);
        if (!$config instanceof FeedbackConfig) {
            print ($config ?? 'There is no config file.') . "\n";

            return 1;
        }
        try {
            $database = new Database($config);
            if (!$database->takeLock(self::LOCK, 0)) {
                print "The night before is still at work.\n";

                return 0;
            }
            print self::work($database, $now);
            $database->freeLock(self::LOCK);
        } catch (DatabaseFailure $failure) {
            print 'The night\'s work stopped. ' . $failure->getMessage() . "\n";

            return 1;
        }

        return 0;
    }

    /** Deletes what arrived over 12 months before, and says how many. */
    public static function work(Database $database, int $now): string
    {
        $before  = self::cutOff($now);
        $deleted = 0;
        do {
            $part     = $database->change('DELETE FROM messages WHERE received_at < ? ORDER BY id LIMIT ' . self::PART, [$before]);
            $deleted += $part;
        } while ($part === self::PART);

        return 'Deleted ' . Mail::count($deleted, 'message') . " that arrived before {$before} UTC.\n";
    }

    /** The moment 12 months before, which is the last day of a shorter month where that has no such day. */
    private static function cutOff(int $now): string
    {
        $then = new DateTimeImmutable('@' . $now);
        $cut  = $then->sub(new DateInterval('P' . self::MONTHS . 'M'));
        if ($cut->format('d') !== $then->format('d')) {
            $cut = $cut->modify('last day of previous month');
        }

        return $cut->format('Y-m-d H:i:s');
    }
}
