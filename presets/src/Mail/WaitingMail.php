<?php

declare(strict_types=1);

namespace PresetSite\Mail;

use PresetSite\Collections\Collection;
use PresetSite\Database\Database;
use PresetSite\Host\HostConfig;
use PresetSite\Host\SiteLog;
use PresetSite\Reports\ReportState;
use PresetSite\Submissions\VersionState;

/**
 * Tells the reviewer that presets or collections wait for approval, or that presets are reported: once for each
 * that is new, at most once in an hour, and once a week while anything waits.
 */
final readonly class WaitingMail
{
    private const string NAME = 'mailed_at';

    /** A cron job that is a little early counts as the next hour's. */
    private const int HOUR = 3_300;
    private const int WEEK = 7 * 86_400;

    public function __construct(
        private Database $database,
        private HostConfig $config,
        private MailSender $sender,
        private SiteLog $log,
        private int $now,
    ) {}

    /** Sends the mail when it is due, and answers whether it was sent. */
    public function send(): bool
    {
        $waiting = $this->database->rows('SELECT preset, number, sent_at, is_told FROM versions WHERE state = ? ORDER BY sent_at, preset, number', [VersionState::Waiting->value]);
        $sets    = $this->database->rows('SELECT made_at FROM collections WHERE state = ? ORDER BY made_at', [Collection::WAITING]);
        $reports = $this->database->rows('SELECT preset, MIN(made_at) AS made_at, MIN(is_told) AS is_told FROM reports WHERE state = ? GROUP BY preset ORDER BY made_at, preset', [ReportState::Open->value]);
        $mailed  = $this->mailedAt();
        $new     = array_values(array_filter($waiting, static fn(array $row): bool => (int) $row['is_told'] === 0));
        // A collection is new when it came after the last mail.
        $newSets = array_values(array_filter($sets, static fn(array $row): bool => (string) $row['made_at'] > gmdate('Y-m-d H:i:s', $mailed)));
        $newOnes = array_values(array_filter($reports, static fn(array $row): bool => (int) $row['is_told'] === 0));
        $since   = $this->now - $mailed;
        $isQuiet = $new === [] && $newSets === [] && $newOnes === [];
        if (($waiting === [] && $sets === [] && $reports === []) || $since < self::HOUR || ($isQuiet && $since < self::WEEK)) {
            return false;
        }
        $times  = array_filter([(string) ($waiting[0]['sent_at'] ?? ''), (string) ($sets[0]['made_at'] ?? ''), (string) ($reports[0]['made_at'] ?? '')], static fn(string $time): bool => $time !== '');
        $oldest = $times === [] ? '' : min($times);
        $problem = $this->sender->send(Mail::waiting(count($waiting), count($sets), count($reports), count($new) + count($newSets) + count($newOnes), $oldest, $this->config->url));
        if ($problem !== null) {
            $this->log->write('The mail that presets wait was not taken. ' . $problem);

            return false;
        }
        $this->database->together(function () use ($new, $newOnes): void {
            $this->database->change('INSERT INTO site_values (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [self::NAME, (string) $this->now]);
            foreach ($new as $row) {
                $this->database->change('UPDATE versions SET is_told = 1 WHERE preset = ? AND number = ?', [$row['preset'], $row['number']]);
            }
            foreach ($newOnes as $row) {
                $this->database->change('UPDATE reports SET is_told = 1 WHERE preset = ? AND state = ?', [$row['preset'], ReportState::Open->value]);
            }
        });

        return true;
    }

    private function mailedAt(): int
    {
        return (int) ($this->database->row('SELECT value FROM site_values WHERE name = ?', [self::NAME])['value'] ?? 0);
    }
}
