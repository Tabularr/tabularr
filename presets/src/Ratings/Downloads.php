<?php

declare(strict_types=1);

namespace PresetSite\Ratings;

use PresetSite\Accounts\Limit;
use PresetSite\Accounts\Limits;
use PresetSite\Accounts\Session;
use PresetSite\Catalog\Catalog;
use PresetSite\Database\Database;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Host\SiteLog;
use PresetSite\Host\Switches;
use PresetSite\Http\WebRequest;

/**
 * Counts the downloads of a preset, and remembers which presets a person took, so that they can rate them.
 *
 * One counts once a day for a person, or for an address when nobody is signed in. A download never fails
 * because it could not be counted.
 */
final readonly class Downloads
{
    /** What a program says it is that reads the web for itself. */
    private const string CRAWLER = '~(?<!cu)bot\b|crawl|spider|slurp|archiver|facebookexternalhit|preview|fetcher~i';

    public function __construct(
        private Database $database,
        private Catalog $catalog,
        private Limits $limits,
        private Scores $scores,
        private Switches $switches,
        private SiteLog $log,
    ) {}

    /** Counts a download of a preset a person made. Tabularr's own count none. */
    public function count(string $preset, WebRequest $request, ?Session $session): void
    {
        if ($this->switches->readOnly || !self::counts($request) || $this->catalog->find($preset) !== null) {
            return;
        }
        try {
            $this->database->together(function () use ($preset, $request, $session): void {
                if (!$this->isPublic($preset)) {
                    return;
                }
                if ($session !== null) {
                    $this->database->change('INSERT IGNORE INTO person_downloads (person, preset, community) VALUES (?, ?, (SELECT id FROM presets WHERE id = ?))', [$session->person->id, $preset, $preset]);
                }
                $isFirst = $session === null
                    ? $this->limits->allowsAddress(Limit::Download, $request->address, $preset)
                    : $this->limits->allowsPerson(Limit::Download, $session->person->id, $preset);
                if ($isFirst) {
                    $this->scores->addDownload($preset);
                }
            });
        } catch (DatabaseFailure $failure) {
            $this->log->write('A download was not counted. ' . $failure->getMessage());
        }
    }

    /**
     * Counts that an app saved a preset a person made, once a day for an address, with nobody in it. An app's
     * save is no download, and Tabularr's own count none.
     */
    public function save(string $preset, WebRequest $request): void
    {
        if ($this->switches->readOnly || !self::counts($request) || $this->catalog->find($preset) !== null) {
            return;
        }
        try {
            $this->database->together(function () use ($preset, $request): void {
                if ($this->isPublic($preset) && $this->limits->allowsAddress(Limit::Save, $request->address, $preset)) {
                    $this->scores->addSave($preset);
                }
            });
        } catch (DatabaseFailure $failure) {
            $this->log->write('A save was not counted. ' . $failure->getMessage());
        }
    }

    /** Remembers that a person took a preset, which lets them rate it, and counts nothing. */
    public function remember(int $person, string $preset): void
    {
        if ($this->switches->readOnly) {
            return;
        }
        $this->database->change('INSERT IGNORE INTO person_downloads (person, preset, community) SELECT ?, id, id FROM presets WHERE id = ? AND public_number IS NOT NULL AND hidden_at IS NULL', [$person, $preset]);
    }

    /**
     * Takes a person's I Use This of a preset, which lets them rate it as a download of theirs does, and answers false
     * when the day's limit refuses it. Only the first for each preset counts toward the limit, because a person who
     * took the preset or said so before can rate it already and the say changes nothing. The person's row is locked,
     * so that two sent at once count as one.
     */
    public function used(int $person, string $preset): bool
    {
        if ($this->switches->readOnly) {
            return true;
        }

        return $this->database->together(function () use ($person, $preset): bool {
            $this->database->row('SELECT github_id FROM people WHERE github_id = ? FOR UPDATE', [$person]);
            if ($this->database->row('SELECT 1 AS found FROM person_downloads WHERE person = ? AND preset = ? FOR UPDATE', [$person, $preset]) !== null) {
                return true;
            }
            if (!$this->limits->allowsPerson(Limit::Used, $person)) {
                return false;
            }
            $this->remember($person, $preset);

            return true;
        });
    }

    /** Whether a person asked for it: no program that names itself one, and no other site's page. */
    public static function counts(WebRequest $request): bool
    {
        return $request->method() !== 'HEAD'
            && preg_match(self::CRAWLER, $request->header('user-agent')) !== 1
            && in_array($request->header('sec-fetch-site'), ['', 'none', 'same-origin'], true);
    }

    /**
     * The presets a person took.
     *
     * @return list<string>
     */
    public function of(int $person): array
    {
        return array_map(static fn(array $row): string => (string) $row['preset'], $this->database->rows('SELECT preset FROM person_downloads WHERE person = ? ORDER BY preset', [$person]));
    }

    private function isPublic(string $preset): bool
    {
        return $this->database->row('SELECT 1 AS found FROM presets WHERE id = ? AND public_number IS NOT NULL AND hidden_at IS NULL LOCK IN SHARE MODE', [$preset]) !== null;
    }
}
