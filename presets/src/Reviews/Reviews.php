<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

use PresetSite\Api\ListParts;
use PresetSite\Collections\Collections;
use PresetSite\Database\Database;
use PresetSite\Host\HostConfig;
use PresetSite\Ratings\Voids;
use PresetSite\Releases\Redrawing;
use PresetSite\Releases\ShownRelease;
use PresetSite\Reports\Reports;
use PresetSite\Reports\ReportState;
use PresetSite\Submissions\About;
use PresetSite\Submissions\Submission;
use PresetSite\Submissions\Submissions;
use PresetSite\Submissions\VersionState;

/**
 * What the reviewer decides. Each decision changes its rows and writes its line of the log together.
 */
final readonly class Reviews
{
    /** How many bytes of words a preset is found by. */
    private const int SEARCH_BYTES = 60_000;

    /** How many presets of an account are removed after reports until it is blocked. */
    public const int MOST_UPHELD = 3;

    public function __construct(
        private Database $database,
        private HostConfig $config,
        private Blocks $blocks,
        private Decisions $decisions,
        private ShownRelease $release,
        private Redrawing $redrawing,
        private Reports $reports,
        private Voids $voids,
        private int $now,
        private ?Collections $collections = null,
    ) {}

    /**
     * Makes a version that waits the public one, with what the form says of it.
     *
     * @param string $mark  The mark of the version the reviewer saw.
     * @param About  $about What visitors will read, as the reviewer left it.
     */
    public function approve(string $id, int $number, string $mark, About $about): ?ReviewRefusal
    {
        return $this->database->together(function () use ($id, $number, $mark, $about): ?ReviewRefusal {
            $version = $this->locked($id, $number);
            if ($version === null || $version->state !== VersionState::Waiting || !hash_equals($version->mark(), $mark)) {
                return ReviewRefusal::Changed;
            }
            $edited = $about->differs($version);
            $json   = Submissions::named($version->json, $about->name);
            // What the list for the app counts of the version, kept with it so that the list reads none of the files.
            $brackets = ListParts::brackets($json . $about->name . $about->category . $about->description . $about->words . $version->madeWith . $version->changes);
            $this->database->change(
                'UPDATE versions SET state = ?, name = ?, category = ?, description = ?, words = ?, json = ?, size = ?, brackets = ?, search = ?, decided_at = ?, edited = ?, reason = ?, note = ? WHERE preset = ? AND number = ?',
                [VersionState::Approved->value, $about->name, $about->category, $about->description, $about->words, $json, strlen($json), $brackets, self::search($version, $about), $this->time(), implode(', ', $edited), '', '', $id, $number],
            );
            $this->database->change('DELETE w FROM drawings w JOIN presets p ON p.id = w.preset AND p.public_number = w.number WHERE p.id = ?', [$id]);
            $this->database->change('DELETE r FROM release_results r JOIN presets p ON p.id = r.preset AND p.public_number = r.number WHERE p.id = ?', [$id]);
            $this->database->change('UPDATE presets SET public_number = ?, public_since = COALESCE(public_since, ?) WHERE id = ?', [$number, $this->time(), $id]);
            $this->decisions->about($edited === [] ? Decided::Approve : Decided::Edit, $version);

            return null;
        });
    }

    public function refuse(string $id, int $number, string $mark, Verdict $verdict): ?ReviewRefusal
    {
        return $this->database->together(function () use ($id, $number, $mark, $verdict): ?ReviewRefusal {
            $version = $this->locked($id, $number);
            if ($version === null || $version->state !== VersionState::Waiting || !hash_equals($version->mark(), $mark)) {
                return ReviewRefusal::Changed;
            }
            $this->end($version, VersionState::Refused, $verdict);
            $this->decisions->about(Decided::Refuse, $version, $verdict);

            return null;
        });
    }

    /**
     * Takes a preset down with every version, its ratings, and its downloads. Open reports of it are upheld,
     * and an account that had three presets removed so is blocked.
     */
    public function remove(string $id, Verdict $verdict): ?ReviewRefusal
    {
        // A person is locked before their presets, as everywhere. It is read before the work, whose reads
        // begin once both are locked and so show what is sent until then.
        $author = $this->database->row('SELECT author FROM presets WHERE id = ?', [$id])['author'] ?? null;

        return $this->database->together(function () use ($id, $verdict, $author): ?ReviewRefusal {
            $this->database->row('SELECT github_id FROM people WHERE github_id = ? FOR UPDATE', [$author]);
            $this->lock($id);
            $versions = $this->versions($id);
            $public   = array_find($versions, static fn(Submission $version): bool => $version->isPublic);
            if ($public === null) {
                return ReviewRefusal::NothingPublic;
            }
            foreach ($versions as $version) {
                if ($version->state === VersionState::Approved || $version->state === VersionState::Waiting) {
                    $this->end($version, VersionState::Removed, $verdict);
                }
            }
            $this->database->change('UPDATE presets SET public_number = NULL, hidden_at = NULL, is_fine = 0 WHERE id = ?', [$id]);
            foreach (['ratings', 'person_downloads', 'totals'] as $table) {
                $this->database->change("DELETE FROM {$table} WHERE community = ?", [$id]);
            }
            $isUpheld = $this->reports->close($id, ReportState::Upheld) > 0;
            $this->decisions->about($isUpheld ? Decided::Uphold : Decided::Remove, $public, $verdict);
            if ($isUpheld && $public->author !== null && $this->endsWithBlock($public->author, 0)) {
                $this->block($public->author, new Verdict(Reason::Reports), false);
            }

            return null;
        });
    }

    /**
     * Lets an account send nothing more. What it has waiting is refused.
     *
     * @param bool $removes Whether its public presets are removed as well.
     */
    public function block(int $person, Verdict $verdict, bool $removes): ?ReviewRefusal
    {
        if ($person === $this->config->operator) {
            return ReviewRefusal::Yourself;
        }

        return $this->database->together(function () use ($person, $verdict, $removes): ?ReviewRefusal {
            // A preset the person sends at this moment is in before the block, or sees it.
            if ($this->database->row('SELECT github_id FROM people WHERE github_id = ? FOR UPDATE', [$person]) === null) {
                return ReviewRefusal::Nobody;
            }
            $this->blocks->add($person, $verdict);
            $this->decisions->aboutPerson(Decided::Block, $person, $verdict);
            foreach ($this->database->rows('SELECT id FROM presets WHERE author = ? ORDER BY id FOR UPDATE', [$person]) as $row) {
                foreach ($this->versions((string) $row['id']) as $version) {
                    if ($version->state === VersionState::Waiting) {
                        $this->end($version, VersionState::Refused, new Verdict(Reason::Blocked));
                        $this->decisions->about(Decided::Refuse, $version, new Verdict(Reason::Blocked));
                    }
                }
                if ($removes) {
                    $this->remove((string) $row['id'], $verdict);
                }
            }
            $this->collections?->block($person, $verdict, $removes);

            return null;
        });
    }

    /**
     * Whether an account is blocked by what reports of its presets came to.
     *
     * @param int $more How many presets more are to be removed.
     */
    public function endsWithBlock(int $person, int $more): bool
    {
        return $person !== $this->config->operator && $this->blocks->find($person) === null && $this->decisions->countUpheld($person) + $more >= self::MOST_UPHELD;
    }

    /**
     * Closes the reports of a preset, which have nothing in them.
     *
     * @param int  $upTo   The last report the page showed.
     * @param bool $isFine Whether reports never hide the preset from now on.
     */
    public function dismiss(string $id, int $upTo, bool $isFine, string $name): ?ReviewRefusal
    {
        return $this->database->together(function () use ($id, $upTo, $isFine, $name): ?ReviewRefusal {
            $this->lock($id);
            if ($this->reports->close($id, ReportState::Dismissed, $upTo) === 0) {
                return ReviewRefusal::Changed;
            }
            $this->write(Decided::Dismiss, $id, $name);
            if ($isFine && $this->reports->mark($id, true)) {
                $this->write(Decided::Fine, $id, $name);
            }

            return null;
        });
    }

    /** Lets reports hide a preset again. */
    public function endFine(string $id): ?ReviewRefusal
    {
        return $this->database->together(function () use ($id): ?ReviewRefusal {
            $this->lock($id);
            if (!$this->reports->mark($id, false)) {
                return ReviewRefusal::NothingPublic;
            }
            $this->write(Decided::NotFine, $id, '');

            return null;
        });
    }

    /** Stops counting an account's ratings, or counts them again. */
    public function void(int $person, bool $isVoid): ?ReviewRefusal
    {
        return $this->database->together(function () use ($person, $isVoid): ?ReviewRefusal {
            if (!($isVoid ? $this->voids->add($person) : $this->voids->delete($person))) {
                return ReviewRefusal::Nobody;
            }
            $this->decisions->aboutPerson($isVoid ? Decided::Void : Decided::Unvoid, $person);

            return null;
        });
    }

    public function unblock(int $person): ?ReviewRefusal
    {
        return $this->database->together(function () use ($person): ?ReviewRefusal {
            if (!$this->blocks->delete($person)) {
                return ReviewRefusal::Nobody;
            }
            $this->decisions->aboutPerson(Decided::Unblock, $person);

            return null;
        });
    }

    /** Shows the upload's release, once it has seen every preset. */
    public function switchRelease(): ?ReviewRefusal
    {
        if ($this->redrawing->left() > 0) {
            return ReviewRefusal::Unseen;
        }
        if ($this->release->isBehind()) {
            $this->release->switch();
            $this->decisions->aboutRelease($this->release->uploaded());
        }

        return null;
    }

    /** One version, whoever made it, or null. */
    public function find(string $id, int $number): ?Submission
    {
        return array_find($this->versions($id), static fn(Submission $version): bool => $version->number === $number);
    }

    /**
     * Every version of a preset, the newest first.
     *
     * @return list<Submission>
     */
    public function versions(string $id): array
    {
        return array_map(Submission::fromRow(...), $this->database->rows('SELECT ' . Submission::COLUMNS . ' FROM ' . Submission::TABLES . ' WHERE p.id = ? ORDER BY v.number DESC', [$id]));
    }

    /** Writes a decision about a preset as a whole, with the name it has. */
    private function write(Decided $what, string $id, string $name): void
    {
        $public = array_find($this->versions($id), static fn(Submission $version): bool => $version->isPublic);
        $this->decisions->aboutPreset($what, $id, $public?->number, $public->name ?? $name, $public?->author);
    }

    private function locked(string $id, int $number): ?Submission
    {
        $this->lock($id);

        return $this->find($id, $number);
    }

    /** Lets nobody else change a preset until the work around is done. */
    private function lock(string $id): void
    {
        $this->database->row('SELECT id FROM presets WHERE id = ? FOR UPDATE', [$id]);
    }

    /** Refuses or removes a version. Its author still reads it, and nothing draws it. */
    private function end(Submission $version, VersionState $state, Verdict $verdict): void
    {
        $this->database->change(
            'UPDATE versions SET state = ?, decided_at = ?, reason = ?, note = ? WHERE preset = ? AND number = ?',
            [$state->value, $this->time(), $verdict->reason->value ?? '', $verdict->note, $version->id, $version->number],
        );
        $this->database->change('DELETE FROM drawings WHERE preset = ? AND number = ?', [$version->id, $version->number]);
        $this->database->change('DELETE FROM release_results WHERE preset = ? AND number = ?', [$version->id, $version->number]);
    }

    /** Everything the search reads of a version, its Latin letters in lowercase. */
    private static function search(Submission $version, About $about): string
    {
        $text = strtolower(implode("\n", array_unique([$about->name, $about->category, $about->description, $about->words, $version->kind->label(), ...$version->facts->fields])));

        return mb_strcut($text, 0, self::SEARCH_BYTES, 'UTF-8');
    }

    private function time(): string
    {
        return gmdate('Y-m-d H:i:s', $this->now);
    }
}
