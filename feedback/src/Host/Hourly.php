<?php

declare(strict_types=1);

namespace FeedbackSite\Host;

use FeedbackSite\Mail\Mail;
use FeedbackSite\Mail\MailSender;
use FeedbackSite\Mail\SmtpMailSender;
use FeedbackSite\Store\Database;
use FeedbackSite\Store\DatabaseFailure;
use Site\Mail\Mailbox;

/**
 * The work of every hour: one mail that says how many messages arrived, when any did.
 *
 * At most one notice goes in each hour of the clock. A notice the mail server refused counts nothing, so
 * the next hour's names every message since the last one that went.
 */
final class Hourly
{
    private const string LOCK = 'hourly';

    /** Runs on a tree, prints what it did, and answers the exit code. */
    public static function run(string $root, int $now, ?MailSender $sender = null): int
    {
        $config = FeedbackConfig::load($root);
        if (!$config instanceof FeedbackConfig) {
            print ($config ?? 'There is no config file.') . "\n";

            return 1;
        }
        try {
            $database = new Database($config);
            if (!$database->takeLock(self::LOCK, 0)) {
                print "The hour before is still at work.\n";

                return 0;
            }
            print self::work($database, $config, $sender ?? new SmtpMailSender(new Mailbox($config->mailPassword)), $now);
            $database->freeLock(self::LOCK);
        } catch (DatabaseFailure $failure) {
            print 'The hour\'s work stopped. ' . $failure->getMessage() . "\n";

            return 1;
        }

        return 0;
    }

    /** What an hour does, and what it says of it. */
    public static function work(Database $database, FeedbackConfig $config, MailSender $sender, int $now): string
    {
        $notice = $database->row('SELECT last_message, sent_at FROM notices WHERE id = 1');
        $last   = (int) ($notice['last_message'] ?? 0);
        $sentAt = $notice['sent_at'] ?? null;
        $new    = $database->row('SELECT COUNT(*) AS arrived, COALESCE(MAX(id), 0) AS newest FROM messages WHERE id > ?', [$last]);
        $count  = (int) ($new['arrived'] ?? 0);
        if ($count === 0) {
            return "No message arrived since the last notice.\n";
        }
        if (is_string($sentAt) && self::isThisHour($sentAt, $now)) {
            return "A notice was sent in this hour already.\n";
        }
        $held  = $database->number('SELECT COUNT(*) FROM messages');
        $named = Mail::count($count, 'new message');
        $problem = $sender->send(Mail::notice($count, $held, $config->inbox()));
        if ($problem !== null) {
            return "The mail server did not take the notice of {$named}. {$problem} The next hour tries again.\n";
        }
        $database->change(
            'INSERT INTO notices (id, last_message, sent_at) VALUES (1, ?, ?) ON DUPLICATE KEY UPDATE last_message = VALUES(last_message), sent_at = VALUES(sent_at)',
            [(int) ($new['newest'] ?? 0), gmdate('Y-m-d H:i:s', $now)],
        );

        return "A notice of {$named} was sent.\n";
    }

    /**
     * Whether the last notice went in the hour of the clock that `$now` is in. A clock that stepped back
     * finds a notice from a later hour, and that counts too while it is under an hour ahead, so a clock
     * that once ran far ahead stops no notice for long.
     */
    private static function isThisHour(string $sentAt, int $now): bool
    {
        $sent = strtotime($sentAt . ' UTC');

        return $sent !== false && intdiv($sent, 3600) >= intdiv($now, 3600) && $sent - $now < 3600;
    }
}
