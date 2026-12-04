<?php

declare(strict_types=1);

namespace PresetSite\Releases;

use PresetSite\Catalog\Catalog;
use PresetSite\Database\Database;

/**
 * The release whose previews and results the site shows of the presets people made.
 *
 * An upload brings a later one, which draws what is sent from then on. The site shows the others in it
 * once the operator has read what it does to them and switched.
 */
final readonly class ShownRelease
{
    private const string NAME = 'release';

    public function __construct(
        private Database $database,
        private Catalog $catalog,
    ) {}

    /** The release that is shown, which is the upload's own until another was ever shown. */
    public function name(): string
    {
        return $this->stored() ?? $this->catalog->version;
    }

    /** The release of the upload, which draws. */
    public function uploaded(): string
    {
        return $this->catalog->version;
    }

    public function isBehind(): bool
    {
        return $this->name() !== $this->uploaded();
    }

    /** Keeps the upload's release as the one shown, when none was ever kept. */
    public function begin(): void
    {
        $this->database->change('INSERT IGNORE INTO site_values (name, value) VALUES (?, ?)', [self::NAME, $this->uploaded()]);
    }

    /** Shows the upload's release, and deletes the drawings and the results of any other it has replaced. */
    public function switch(): void
    {
        $now = $this->uploaded();
        $this->database->together(function () use ($now): void {
            $this->database->change('INSERT INTO site_values (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)', [self::NAME, $now]);
            $this->database->change('DELETE FROM release_results WHERE drawn_with <> ?', [$now]);
        });
        // Each drawing is a large row of its own, so they are not one change with the switch.
        $this->database->change(
            'DELETE d FROM drawings d JOIN (SELECT DISTINCT preset, number FROM drawings WHERE drawn_with = ?) newer ON newer.preset = d.preset AND newer.number = d.number WHERE d.drawn_with <> ?',
            [$now, $now],
        );
    }

    private function stored(): ?string
    {
        $row = $this->database->row('SELECT value FROM site_values WHERE name = ?', [self::NAME]);

        return $row === null ? null : (string) $row['value'];
    }
}
