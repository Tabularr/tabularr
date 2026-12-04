<?php

declare(strict_types=1);

namespace PresetSite\Releases;

use PresetSite\Database\Database;

/**
 * How the release the site shows takes presets an earlier one took.
 */
final readonly class ReleaseNotes
{
    public function __construct(
        private Database $database,
        private ShownRelease $release,
    ) {}

    /**
     * The presets of a person that are public and that the release does not take as they were.
     *
     * @return array<string, array{result: ReleaseResult, notes: list<string>}> By the preset's id.
     */
    public function of(int $person): array
    {
        $found = [];
        $rows  = $this->database->rows(
            'SELECT r.preset, r.result, r.notes FROM release_results r JOIN presets p ON p.id = r.preset AND p.public_number = r.number WHERE p.author = ? AND r.drawn_with = ? AND r.result IN (?, ?)',
            [$person, $this->release->name(), ReleaseResult::Loses->value, ReleaseResult::Refused->value],
        );
        foreach ($rows as $row) {
            $found[(string) $row['preset']] = ['result' => ReleaseResult::from((string) $row['result']), 'notes' => Redrawing::notes((string) $row['notes'])];
        }

        return $found;
    }

    /**
     * How a release takes one version, or null when it has not seen it.
     *
     * @return array{result: ReleaseResult, notes: list<string>}|null
     */
    public function in(string $release, string $id, int $number): ?array
    {
        $row = $this->database->row('SELECT result, notes FROM release_results WHERE preset = ? AND number = ? AND drawn_with = ?', [$id, $number, $release]);

        return $row === null ? null : ['result' => ReleaseResult::from((string) $row['result']), 'notes' => Redrawing::notes((string) $row['notes'])];
    }
}
