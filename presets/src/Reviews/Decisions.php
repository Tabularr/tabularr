<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

use PresetSite\Database\Database;
use PresetSite\Submissions\Submission;

/**
 * The log of what was decided, for two years. A decision about a deleted account names nobody.
 */
final readonly class Decisions
{
    private const string KEPT = '-24 months';

    /** How many characters of a name the log keeps. */
    private const int NAME_LENGTH = 60;

    public function __construct(
        private Database $database,
        private int $now,
    ) {}

    public function about(Decided $what, Submission $version, ?Verdict $verdict = null): void
    {
        $this->write($what, $version->author, $version->id, $version->number, $version->name, $verdict);
    }

    public function aboutPerson(Decided $what, int $person, ?Verdict $verdict = null): void
    {
        $this->write($what, $person, null, null, '', $verdict);
    }

    /** A decision about a preset as a whole, or about one of Tabularr's own, which has no version. */
    public function aboutPreset(Decided $what, string $preset, ?int $number, string $name, ?int $author): void
    {
        $this->write($what, $author, $preset, $number, mb_substr($name, 0, self::NAME_LENGTH, 'UTF-8'), null);
    }

    /** How many times reports of a person's presets were upheld. */
    /** A decision about a collection, which the log names by the collection's name. */
    public function aboutCollection(Decided $what, ?int $author, string $name, ?Verdict $verdict = null): void
    {
        $this->write($what, $author, null, null, $name, $verdict);
    }

    public function countUpheld(int $person): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM decisions WHERE person = ? AND what = ?', [$person, Decided::Uphold->value])['found'] ?? 0);
    }

    public function aboutRelease(string $release): void
    {
        $this->write(Decided::Release, null, null, null, $release, null);
    }

    /**
     * The decisions, the newest first.
     *
     * @return list<Decision>
     */
    public function newest(int $most, int $skip): array
    {
        return array_map(Decision::fromRow(...), $this->database->rows('SELECT d.*, a.login FROM decisions d LEFT JOIN people a ON a.github_id = d.person ORDER BY d.id DESC LIMIT ' . max(1, $most) . ' OFFSET ' . max(0, $skip)));
    }

    /**
     * What was decided about a person and their presets, the newest first.
     *
     * @return list<Decision>
     */
    public function of(int $person): array
    {
        return array_map(Decision::fromRow(...), $this->database->rows('SELECT d.*, a.login FROM decisions d LEFT JOIN people a ON a.github_id = d.person WHERE d.person = ? ORDER BY d.id DESC', [$person]));
    }

    public function count(): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM decisions')['found'] ?? 0);
    }

    public function deleteOld(): int
    {
        return $this->database->change('DELETE FROM decisions WHERE made_at < ?', [gmdate('Y-m-d H:i:s', (int) strtotime(self::KEPT, $this->now))]);
    }

    private function write(Decided $what, ?int $person, ?string $preset, ?int $number, string $name, ?Verdict $verdict): void
    {
        $this->database->change(
            'INSERT INTO decisions (made_at, what, person, preset, number, name, reason, note) VALUES (?, ?, (SELECT github_id FROM people WHERE github_id = ?), ?, ?, ?, ?, ?)',
            [gmdate('Y-m-d H:i:s', $this->now), $what->value, $person, $preset, $number, $name, $verdict->reason->value ?? '', $verdict->note ?? ''],
        );
    }
}
