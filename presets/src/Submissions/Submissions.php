<?php

declare(strict_types=1);

namespace PresetSite\Submissions;

use PresetSite\Accounts\Limit;
use PresetSite\Accounts\Limits;
use PresetSite\Accounts\Person;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Drawing;
use PresetSite\Catalog\Kind;
use PresetSite\Database\Database;
use PresetSite\Reviews\Blocks;

/**
 * The presets people sent, as their authors see them.
 *
 * A preset is a row with a row for each of its versions, and a version holds the file Import kept, as
 * text. Nothing anyone sends is a file on the host.
 */
final readonly class Submissions
{
    /** How many of a person's presets can wait for approval at once, and one for an account younger than 30 days. */
    public const int MOST_WAITING = 5;

    public function __construct(
        private Database $database,
        private Catalog $catalog,
        private Drafts $drafts,
        private Limits $limits,
        private Blocks $blocks,
        private int $now,
    ) {}

    /**
     * Takes a person's draft, and answers the preset's id or why it is not taken.
     *
     * @param string $mark     The mark of the draft the person saw.
     * @param string $replaces The id of the person's own preset it is a new version of, or empty.
     */
    public function send(Person $person, About $about, string $mark, string $replaces = ''): string|SendRefusal
    {
        return $this->database->together(function () use ($person, $about, $mark, $replaces): string|SendRefusal {
            // Two requests of one person are taken one after the other, so the counts below hold.
            $this->database->row('SELECT github_id FROM people WHERE github_id = ? FOR UPDATE', [$person->id]);
            if ($this->blocks->find($person->id) !== null) {
                return SendRefusal::Blocked;
            }
            $draft = $this->drafts->find($person->id);
            if ($draft === null) {
                return SendRefusal::NoDraft;
            }
            if (!hash_equals($draft->mark(), $mark)) {
                return SendRefusal::Changed;
            }
            $json    = self::named($draft->json, $about->name);
            $refusal = $this->replacing($person, $draft->kind, $replaces) ?? $this->refusal($person, $about, $json, $replaces);
            if ($refusal !== null) {
                return $refusal;
            }
            $now = gmdate('Y-m-d H:i:s', $this->now);
            $id  = $replaces;
            if ($id === '') {
                $id = $this->newId();
                $this->database->change('INSERT INTO presets (id, kind, author, made_at) VALUES (?, ?, ?, ?)', [$id, $draft->kind->value, $person->id, $now]);
            }
            $number = 1 + (int) ($this->database->row('SELECT MAX(number) AS number FROM versions WHERE preset = ?', [$id])['number'] ?? 0);
            $this->database->change(
                'INSERT INTO versions (preset, number, state, name, category, description, words, license, made_with, json, json_hash, facts, sent_at, drawn_with, changes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $number, VersionState::Waiting->value, $about->name, $about->category, $about->description, $about->words, $about->license->value, $draft->madeWith, $json, self::configHash($json), $draft->factsJson, $now, $draft->drawnWith, $replaces === '' ? '' : $about->changes],
            );
            $this->database->change('INSERT INTO drawings (preset, number, drawn_with, name, html) SELECT ?, ?, ?, name, html FROM draft_drawings WHERE person = ?', [$id, $number, $draft->drawnWith, $person->id]);
            $this->drafts->delete($person->id);

            return $id;
        });
    }

    /**
     * Every version a person sent, the newest first.
     *
     * @return list<Submission>
     */
    public function of(int $person): array
    {
        return array_map(Submission::fromRow(...), $this->database->rows('SELECT ' . Submission::COLUMNS . ' FROM ' . Submission::TABLES . ' WHERE p.author = ? ORDER BY v.sent_at DESC, p.id, v.number DESC', [$person]));
    }

    public function count(int $person): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM presets WHERE author = ?', [$person])['found'] ?? 0);
    }

    public function countPublic(int $person): int
    {
        return (int) ($this->database->row('SELECT COUNT(*) AS found FROM presets WHERE author = ? AND public_number IS NOT NULL', [$person])['found'] ?? 0);
    }

    /**
     * The versions of a person's own preset, the newest first, or none when it is not theirs.
     *
     * @return list<Submission>
     */
    public function versions(int $person, string $id): array
    {
        return array_map(Submission::fromRow(...), $this->database->rows('SELECT ' . Submission::COLUMNS . ' FROM ' . Submission::TABLES . ' WHERE p.author = ? AND p.id = ? ORDER BY v.number DESC', [$person, $id]));
    }

    /**
     * The public versions of a person's presets of a kind, which a new one can replace.
     *
     * @return list<Submission>
     */
    public function replaceable(int $person, Kind $kind): array
    {
        return array_map(Submission::fromRow(...), $this->database->rows('SELECT ' . Submission::COLUMNS . ' FROM ' . Submission::TABLES . ' WHERE p.author = ? AND p.kind = ? AND v.number = p.public_number ORDER BY v.name, p.id', [$person, $kind->value]));
    }

    /** A drawing of a version of a person's own preset, or null. */
    public function drawing(int $person, string $id, int $number, Drawing $drawing): ?string
    {
        $row = $this->database->row(
            'SELECT w.html FROM drawings w JOIN presets p ON p.id = w.preset WHERE p.author = ? AND p.id = ? AND w.number = ? AND w.name = ? ORDER BY w.drawn_with = ? DESC, w.drawn_with LIMIT 1',
            [$person, $id, $number, $drawing->value, $this->catalog->version],
        );

        return $row === null ? null : (string) $row['html'];
    }

    /** Deletes a version of a person's own preset that waits or was refused, and answers whether there was one. */
    public function withdraw(int $person, string $id, int $number): bool
    {
        return $this->database->together(function () use ($person, $id, $number): bool {
            if ($this->lock($person, $id) === null) {
                return false;
            }
            $found = $this->database->change('DELETE FROM versions WHERE preset = ? AND number = ? AND state IN (?, ?)', [$id, $number, VersionState::Waiting->value, VersionState::Refused->value]) === 1;
            $this->database->change('DELETE FROM presets WHERE id = ? AND NOT EXISTS (SELECT 1 FROM versions v WHERE v.preset = presets.id)', [$id]);

            return $found;
        });
    }

    /** Deletes a person's own preset with every version, and answers whether there was one. */
    public function delete(int $person, string $id): bool
    {
        return $this->database->change('DELETE FROM presets WHERE author = ? AND id = ?', [$person, $id]) === 1;
    }

    /** How many presets the person sent today, which the form says before Send for approval. */
    public function sentToday(Person $person): int
    {
        return $this->limits->countedForPerson(Limit::Submission, $person->id);
    }

    /** Whether the person's GitHub account is younger than 30 days, so one of their presets can wait at a time. */
    public function isNewAccount(Person $person): bool
    {
        return $person->isNew($this->now);
    }

    /** The file with the name it has on the site. */
    public static function named(string $json, string $name): string
    {
        $file = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $file = is_array($file) ? array_replace($file, ['name' => $name]) : [];

        return json_encode($file, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** Why a person's preset cannot be replaced by one of a kind, or null for a new preset or one that can. */
    private function replacing(Person $person, Kind $kind, string $id): ?SendRefusal
    {
        if ($id === '') {
            return null;
        }
        $preset  = $this->lock($person->id, $id);
        $waiting = $this->database->row('SELECT 1 AS found FROM versions WHERE preset = ? AND state = ?', [$id, VersionState::Waiting->value]);

        return match (true) {
            ($preset['public_number'] ?? null) === null => SendRefusal::NotReplaced,
            $preset['kind'] !== $kind->value            => SendRefusal::OtherKind,
            $waiting !== null                           => SendRefusal::WaitingVersion,
            default                                     => null,
        };
    }

    private function refusal(Person $person, About $about, string $json, string $replaces): ?SendRefusal
    {
        $waiting = (int) ($this->database->row('SELECT COUNT(*) AS found FROM presets p JOIN versions v ON v.preset = p.id WHERE p.author = ? AND v.state = ?', [$person->id, VersionState::Waiting->value])['found'] ?? 0);
        $isNew   = $person->isNew($this->now);

        return match (true) {
            $this->isSame($person, $about, $json, $replaces)             => SendRefusal::Same,
            $isNew && $waiting >= 1                                      => SendRefusal::WaitingOne,
            $waiting >= self::MOST_WAITING                               => SendRefusal::WaitingMany,
            !$this->limits->allowsPerson(Limit::Submission, $person->id) => SendRefusal::Today,
            default                                                      => null,
        };
    }

    /**
     * Whether the person's preset that waits or is public does the same. A new version of one can do so
     * and say something else of itself, and a refused preset can be sent again under another name.
     */
    private function isSame(Person $person, About $about, string $json, string $replaces): bool
    {
        $found = $this->database->rows(
            'SELECT p.id, v.name, v.category, v.description, v.words, v.license FROM presets p JOIN versions v ON v.preset = p.id WHERE p.author = ? AND v.json_hash = ? AND (v.state = ? OR v.number = p.public_number)',
            [$person->id, self::configHash($json), VersionState::Waiting->value],
        );

        return array_any($found, static fn(array $row): bool => $row['id'] !== $replaces
            || [$row['name'], $row['category'], $row['description'], $row['words'], $row['license']] === [$about->name, $about->category, $about->description, $about->words, $about->license->value]);
    }

    /**
     * A person's own preset, which nobody else changes until the work around is done, or null.
     *
     * @return array<string, string|int|null>|null
     */
    private function lock(int $person, string $id): ?array
    {
        return $this->database->row('SELECT kind, public_number FROM presets WHERE id = ? AND author = ? FOR UPDATE', [$id, $person]);
    }

    /** A hash of what the preset does. Its name and the ids each import makes up have no part in it. */
    private static function configHash(string $json): string
    {
        $file = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return hash('sha256', json_encode(self::withoutIds(is_array($file) ? [$file['preset_type'] ?? '', $file['config'] ?? []] : []), JSON_THROW_ON_ERROR));
    }

    /** A config without the ids each import makes up. */
    public static function withoutIds(mixed $part): mixed
    {
        if (!is_array($part)) {
            return $part;
        }
        unset($part['id']);

        return array_map(self::withoutIds(...), $part);
    }

    /** An id no preset of the site has. */
    private function newId(): string
    {
        do {
            $id = bin2hex(random_bytes(4));
        } while ($this->catalog->find($id) !== null || $this->database->row('SELECT 1 AS found FROM presets WHERE id = ?', [$id]) !== null);

        return $id;
    }
}
