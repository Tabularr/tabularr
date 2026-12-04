<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

use PresetSite\Database\Database;

/**
 * The accounts that cannot send presets.
 *
 * A block is kept by GitHub's number and outlives the account here, or deleting the account and signing
 * in again would end it.
 */
final readonly class Blocks
{
    public function __construct(
        private Database $database,
        private int $now,
    ) {}

    /**
     * The block of a person, or null.
     *
     * @return array{madeAt: string, reason: Reason|null, note: string}|null
     */
    public function find(int $person): ?array
    {
        $row = $this->database->row('SELECT made_at, reason, note FROM blocks WHERE person = ?', [$person]);

        return $row === null ? null : ['madeAt' => (string) $row['made_at'], 'reason' => Reason::tryFrom((string) $row['reason']), 'note' => (string) $row['note']];
    }

    public function add(int $person, Verdict $verdict): void
    {
        $this->database->change(
            'INSERT INTO blocks (person, made_at, reason, note) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE reason = VALUES(reason), note = VALUES(note)',
            [$person, gmdate('Y-m-d H:i:s', $this->now), $verdict->reason->value ?? '', $verdict->note],
        );
    }

    public function delete(int $person): bool
    {
        return $this->database->change('DELETE FROM blocks WHERE person = ?', [$person]) === 1;
    }
}
