<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

use PresetSite\Accounts\Person;
use PresetSite\Catalog\Drawing;
use PresetSite\Database\Database;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Releases\ShownRelease;
use PresetSite\Reports\Reports;
use PresetSite\Submissions\Submission;
use PresetSite\Submissions\VersionState;

/**
 * What the reviewer reads: the versions by their state, the people, and the drawings of any version.
 */
final readonly class ReviewQueue
{
    public const int PER_PAGE = 50;

    private const string PEOPLE = "SELECT p.*, (SELECT COUNT(*) FROM blocks b WHERE b.person = p.github_id) AS blocked,
        (SELECT COUNT(*) FROM presets s WHERE s.author = p.github_id AND s.public_number IS NOT NULL) AS public,
        (SELECT COUNT(*) FROM presets s JOIN versions v ON v.preset = s.id WHERE s.author = p.github_id AND v.state = 'waiting') AS waiting,
        (SELECT COUNT(*) FROM decisions d WHERE d.person = p.github_id AND d.what = 'refuse') AS refused,
        (SELECT COUNT(*) FROM decisions d WHERE d.person = p.github_id AND d.what IN ('remove', 'uphold')) AS removed,
        (SELECT COUNT(*) FROM decisions d WHERE d.person = p.github_id AND d.what = 'uphold') AS upheld,
        (SELECT COUNT(*) FROM ratings r WHERE r.person = p.github_id) AS ratings,
        (SELECT COUNT(*) FROM voids x WHERE x.person = p.github_id) AS void FROM people p";

    public function __construct(
        private Database $database,
        private ShownRelease $release,
        private Reports $reports,
    ) {}

    /** How many versions wait and how many presets are reported, as one number, or null when the database does not say. */
    public function waiting(): ?int
    {
        try {
            return $this->count(ReviewList::Waiting) + $this->reports->count();
        } catch (DatabaseFailure) {
            return null;
        }
    }

    public function count(ReviewList $list): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM presets p JOIN versions v ON v.preset = p.id WHERE ' . self::where($list))['found'] ?? 0);
    }

    /**
     * One page of a list. What waits comes in the order it was sent, and the rest with the latest decision first.
     *
     * @return list<Submission>
     */
    public function page(ReviewList $list, int $page): array
    {
        $order = $list === ReviewList::Waiting ? 'v.sent_at, p.id, v.number' : 'v.decided_at DESC, p.id, v.number DESC';

        return array_map(Submission::fromRow(...), $this->database->rows('SELECT ' . Submission::COLUMNS . ' FROM ' . Submission::TABLES . ' WHERE ' . self::where($list) . " ORDER BY {$order} LIMIT " . self::PER_PAGE . ' OFFSET ' . max(0, $page - 1) * self::PER_PAGE));
    }

    /** A drawing of any version, or null. The upload's release comes first. */
    public function drawing(string $id, int $number, Drawing $drawing): ?string
    {
        $row = $this->database->row('SELECT html FROM drawings WHERE preset = ? AND number = ? AND name = ? ORDER BY drawn_with = ? DESC, drawn_with LIMIT 1', [$id, $number, $drawing->value, $this->release->uploaded()]);

        return $row === null ? null : (string) $row['html'];
    }

    public function countPeople(): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM people')['found'] ?? 0);
    }

    /**
     * One page of the people, those who were here last first.
     *
     * @return list<Author>
     */
    public function people(int $page): array
    {
        return array_map(self::author(...), $this->database->rows(self::PEOPLE . ' ORDER BY p.last_day DESC, p.github_id LIMIT ' . self::PER_PAGE . ' OFFSET ' . max(0, $page - 1) * self::PER_PAGE));
    }

    public function person(int $id): ?Author
    {
        $row = $this->database->row(self::PEOPLE . ' WHERE p.github_id = ?', [$id]);

        return $row === null ? null : self::author($row);
    }

    /**
     * @param array<string, string|int|null> $row
     */
    private static function author(array $row): Author
    {
        return new Author(Person::fromRow($row), (int) $row['public'], (int) $row['waiting'], (int) $row['refused'], (int) $row['removed'], (int) $row['blocked'] === 1, (int) $row['upheld'], (int) $row['ratings'], (int) $row['void'] === 1);
    }

    private static function where(ReviewList $list): string
    {
        return match ($list) {
            ReviewList::Waiting => "v.state = '" . VersionState::Waiting->value . "'",
            ReviewList::Public  => 'v.number = p.public_number',
            ReviewList::Refused => "v.state = '" . VersionState::Refused->value . "'",
            ReviewList::Removed => "v.state = '" . VersionState::Removed->value . "'",
        };
    }
}
