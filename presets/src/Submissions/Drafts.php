<?php

declare(strict_types=1);

namespace PresetSite\Submissions;

use PresetSite\Catalog\Drawing;
use PresetSite\Catalog\Kind;
use PresetSite\Database\Database;
use PresetSite\Drawings\DrawnPreset;

/**
 * The drafts, one for each person, for a day.
 */
final readonly class Drafts
{
    private const int SECONDS = 86_400;

    public function __construct(
        private Database $database,
        private int $now,
    ) {}

    /**
     * Keeps a person's draft in place of the one before.
     *
     * @param string $drawnWith The release that drew it.
     */
    public function keep(int $person, DrawnPreset $preset, string $drawnWith): void
    {
        $this->database->together(function () use ($person, $preset, $drawnWith): void {
            $this->delete($person);
            $this->database->change(
                'INSERT INTO drafts (person, made_at, kind, name, made_with, json, facts, drawn_with) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$person, gmdate('Y-m-d H:i:s', $this->now), $preset->kind->value, $preset->name, $preset->madeWith, $preset->json, $preset->factsJson(), $drawnWith],
            );
            foreach ($preset->drawings as $name => $html) {
                $this->database->change('INSERT INTO draft_drawings (person, name, html) VALUES (?, ?, ?)', [$person, $name, $html]);
            }
        });
    }

    public function find(int $person): ?Draft
    {
        $row  = $this->database->row('SELECT kind, name, made_with, json, facts, drawn_with FROM drafts WHERE person = ? AND made_at > ?', [$person, $this->oldest()]);
        $kind = Kind::tryFrom((string) ($row['kind'] ?? ''));

        return $row === null || $kind === null
            ? null
            : new Draft($kind, (string) $row['name'], (string) $row['json'], (string) $row['made_with'], (string) $row['facts'], (string) $row['drawn_with']);
    }

    public function drawing(int $person, Drawing $drawing): ?string
    {
        $row = $this->database->row('SELECT w.html FROM draft_drawings w JOIN drafts d ON d.person = w.person WHERE w.person = ? AND w.name = ? AND d.made_at > ?', [$person, $drawing->value, $this->oldest()]);

        return $row === null ? null : (string) $row['html'];
    }

    /** Deletes a person's draft, and its drawings with it. */
    public function delete(int $person): void
    {
        $this->database->change('DELETE FROM drafts WHERE person = ?', [$person]);
    }

    public function deleteOld(): int
    {
        return $this->database->change('DELETE FROM drafts WHERE made_at <= ?', [$this->oldest()]);
    }

    private function oldest(): string
    {
        return gmdate('Y-m-d H:i:s', $this->now - self::SECONDS);
    }
}
