<?php

declare(strict_types=1);

namespace PresetSite\Reports;

use PresetSite\Accounts\Address;
use PresetSite\Accounts\Limit;
use PresetSite\Catalog\Catalog;
use PresetSite\Database\Database;
use PresetSite\Submissions\VersionState;

/**
 * The reports of presets. Three open ones from different people hide a preset a person made until the
 * reviewer has looked, unless the reviewer marked it as fine.
 *
 * Who is different is told by the address, scrambled with a random key of the preset that is deleted with
 * its last open report. A closed report holds neither it nor the email address.
 */
final readonly class Reports
{
    /** How many different people hide a preset. */
    public const int HIDES = 3;

    /** How many open reports of one preset are kept. A later one adds nothing. */
    private const int MOST_OPEN = 50;

    private const string KEPT = '-12 months';

    /** The reviewer reads this many presets at a time. */
    private const int MOST_PRESETS = 50;

    public function __construct(
        private Database $database,
        private Catalog $catalog,
        private int $now,
    ) {}

    public function add(string $preset, Report $report, string $address): ReportEnd
    {
        return $this->database->together(function () use ($preset, $report, $address): ReportEnd {
            $community = $this->database->row('SELECT id, is_fine, hidden_at FROM presets WHERE id = ? AND public_number IS NOT NULL FOR UPDATE', [$preset]);
            if ($community === null && $this->catalog->find($preset) === null) {
                return ReportEnd::Gone;
            }
            $reporter = hash_hmac('sha256', Address::counted($address, Limit::Report->prefix()), $this->key($preset));
            $open     = $this->database->rows('SELECT reporter FROM reports WHERE preset = ? AND state = ?', [$preset, ReportState::Open->value]);
            $people   = array_map(static fn(array $row): string => (string) $row['reporter'], $open);
            if (in_array($reporter, $people, true)) {
                return ReportEnd::Again;
            }
            if (count($people) < self::MOST_OPEN) {
                $this->database->change(
                    'INSERT INTO reports (preset, community, made_at, reason, said, email, reporter, state) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$preset, $community['id'] ?? null, $this->time(), $report->reason->value ?? '', $report->said, $report->email, $reporter, ReportState::Open->value],
                );
            }
            if ($community !== null && (int) $community['is_fine'] === 0 && $community['hidden_at'] === null && count($people) + 1 >= self::HIDES) {
                $this->database->change('UPDATE presets SET hidden_at = ? WHERE id = ?', [$this->time(), $preset]);
            }

            return ReportEnd::Taken;
        });
    }

    /**
     * Closes the open reports of a preset, and answers how many there were.
     *
     * @param int $upTo The last report that is closed, so that one the reviewer has not read stays open.
     */
    public function close(string $preset, ReportState $state, int $upTo = PHP_INT_MAX): int
    {
        return $this->database->together(function () use ($preset, $state, $upTo): int {
            $this->database->row('SELECT id FROM presets WHERE id = ? FOR UPDATE', [$preset]);
            $closed = $this->database->change(
                "UPDATE reports SET state = ?, closed_at = ?, email = '', reporter = '' WHERE preset = ? AND state = ? AND id <= ?",
                [$state->value, $this->time(), $preset, ReportState::Open->value, $upTo],
            );
            $left = (int) ($this->database->row('SELECT COUNT(*) AS found FROM reports WHERE preset = ? AND state = ?', [$preset, ReportState::Open->value])['found'] ?? 0);
            if ($left === 0) {
                $this->database->change('DELETE FROM report_keys WHERE preset = ?', [$preset]);
            }
            if ($left < self::HIDES) {
                $this->database->change('UPDATE presets SET hidden_at = NULL WHERE id = ?', [$preset]);
            }

            return $closed;
        });
    }

    /** Marks a preset as fine, so that reports do not hide it, or ends that. Answers whether it is a public one a person made. */
    public function mark(string $preset, bool $isFine): bool
    {
        return $this->database->change('UPDATE presets SET is_fine = ?' . ($isFine ? ', hidden_at = NULL' : '') . ' WHERE id = ? AND public_number IS NOT NULL', [$isFine ? 1 : 0, $preset]) === 1;
    }

    /** How many presets have open reports. */
    public function count(): int
    {
        return (int) ($this->database->row('SELECT COUNT(DISTINCT preset) AS found FROM reports WHERE state = ?', [ReportState::Open->value])['found'] ?? 0);
    }

    /** How many open reports a preset has. */
    public function open(string $preset): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM reports WHERE preset = ? AND state = ?', [$preset, ReportState::Open->value])['found'] ?? 0);
    }

    /**
     * The presets with open reports, the one that waits longest first.
     *
     * @return list<ReportedPreset>
     */
    public function queue(): array
    {
        $waiting = $this->database->rows('SELECT preset, MIN(id) AS first FROM reports WHERE state = ? GROUP BY preset ORDER BY first LIMIT ' . self::MOST_PRESETS, [ReportState::Open->value]);

        return array_map(function (array $row): ReportedPreset {
            $id      = (string) $row['preset'];
            $about   = $this->database->row('SELECT p.public_number, p.hidden_at, p.author, a.login, v.name FROM presets p LEFT JOIN people a ON a.github_id = p.author LEFT JOIN versions v ON v.preset = p.id AND v.number = p.public_number WHERE p.id = ?', [$id]);
            $reports = $this->database->rows('SELECT id, made_at, reason, said, email FROM reports WHERE preset = ? AND state = ? ORDER BY id', [$id, ReportState::Open->value]);

            return new ReportedPreset(
                $id,
                (string) ($about['name'] ?? $this->catalog->find($id)->name ?? ''),
                isset($about['public_number']) ? (int) $about['public_number'] : null,
                isset($about['author']) ? (int) $about['author'] : null,
                (string) ($about['login'] ?? ''),
                isset($about['hidden_at']),
                array_map(static fn(array $report): array => [
                    'id'     => (int) $report['id'],
                    'madeAt' => (string) $report['made_at'],
                    'reason' => ReportReason::tryFrom((string) $report['reason']),
                    'said'   => (string) $report['said'],
                    'email'  => (string) $report['email'],
                ], $reports),
            );
        }, $waiting);
    }

    /**
     * The presets that reports do not hide.
     *
     * @return list<array{id: string, number: int, name: string}>
     */
    public function fine(): array
    {
        return array_map(
            static fn(array $row): array => ['id' => (string) $row['id'], 'number' => (int) $row['number'], 'name' => (string) $row['name']],
            $this->database->rows('SELECT p.id, v.number, v.name FROM presets p JOIN versions v ON v.preset = p.id AND v.number = p.public_number WHERE p.is_fine = 1 AND v.state = ? ORDER BY v.name, p.id', [VersionState::Approved->value]),
        );
    }

    /**
     * Deletes the reports that were closed twelve months ago, and the keys of presets that have none open.
     */
    public function deleteOld(): int
    {
        $this->database->change('DELETE FROM report_keys WHERE NOT EXISTS (SELECT 1 FROM reports r WHERE r.preset = report_keys.preset AND r.state = ?)', [ReportState::Open->value]);

        return $this->database->change('DELETE FROM reports WHERE closed_at < ?', [gmdate('Y-m-d H:i:s', (int) strtotime(self::KEPT, $this->now))]);
    }

    /** The preset's key, which nobody else reads or makes until the work around is done. */
    private function key(string $preset): string
    {
        $this->database->change('INSERT INTO report_keys (preset, community, secret) VALUES (?, (SELECT id FROM presets WHERE id = ?), ?) ON DUPLICATE KEY UPDATE preset = VALUES(preset)', [$preset, $preset, bin2hex(random_bytes(32))]);

        return (string) ($this->database->row('SELECT secret FROM report_keys WHERE preset = ? FOR UPDATE', [$preset])['secret'] ?? '');
    }

    private function time(): string
    {
        return gmdate('Y-m-d H:i:s', $this->now);
    }
}
