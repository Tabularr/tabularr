<?php

declare(strict_types=1);

namespace PresetSite\Accounts;

use PresetSite\Database\Database;
use PresetSite\GitHub\GitHubUser;
use PresetSite\Ratings\Scores;
use PresetSite\Submissions\VersionState;

/**
 * The people who signed in.
 */
final readonly class People
{
    /**
     * The order in which accounts that share a login, in any case, hold it: the one that signed in last holds it,
     * because GitHub gives a login that was given up to another account and the website keeps the login each account
     * last signed in with. The later day of a first sign-in, then the larger GitHub number, decides between two of one day.
     */
    public const string HOLDS_FIRST = 'last_day DESC, first_day DESC, github_id DESC';

    /**
     * The login that public pages, files, and lists show for the account `a`, a row of `people`: empty, which they show
     * as a former user, when a later sign-in of another account holds the login in any case, or when the account is gone.
     * The logins that two accounts share are found once for the query, so that only their rows look for the later one.
     */
    public const string SHOWN_LOGIN = "CASE WHEN a.login IS NULL THEN ''"
        . ' WHEN LOWER(a.login) NOT IN (SELECT LOWER(login) FROM people GROUP BY LOWER(login) HAVING COUNT(*) > 1) THEN a.login'
        . " WHEN EXISTS (SELECT 1 FROM people later WHERE LOWER(later.login) = LOWER(a.login) AND (later.last_day, later.first_day, later.github_id) > (a.last_day, a.first_day, a.github_id)) THEN ''"
        . ' ELSE a.login END';

    /** How long an account that nothing was made with is kept after its last sign-in. */
    private const string UNUSED = '-2 years';

    public function __construct(
        private Database $database,
        private Scores $scores,
        private int $now,
    ) {}

    /** Keeps a person who signs in, and takes over the login GitHub has now. */
    public function signedIn(GitHubUser $user): void
    {
        $today = gmdate('Y-m-d', $this->now);
        $this->database->change(
            'INSERT INTO people (github_id, login, github_since, first_day, last_day) VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE login = VALUES(login), github_since = VALUES(github_since), last_day = VALUES(last_day)',
            [$user->id, $user->login, $user->since, $today, $today],
        );
    }

    /**
     * Deletes a person, and with them everything the site keeps under their name.
     *
     * @param bool $leaves Whether their public presets stay, with nobody as their author.
     */
    public function delete(int $person, bool $leaves = false): void
    {
        $this->database->together(function () use ($person, $leaves): void {
            $this->database->row('SELECT github_id FROM people WHERE github_id = ? FOR UPDATE', [$person]);
            if ($leaves) {
                $this->database->change(
                    'DELETE v FROM versions v JOIN presets p ON p.id = v.preset WHERE p.author = ? AND p.public_number IS NOT NULL AND v.state <> ?',
                    [$person, VersionState::Approved->value],
                );
                $this->database->change('UPDATE presets SET author = NULL WHERE author = ? AND public_number IS NOT NULL', [$person]);
            }
            $rated = $this->scores->ratedBy($person);
            $this->database->change('DELETE FROM people WHERE github_id = ?', [$person]);
            foreach ($rated as $preset) {
                $this->scores->count($preset);
            }
        });
    }

    /** Deletes the accounts nobody used for two years and nobody sent a preset with. The scores are counted after it. */
    public function deleteUnused(): int
    {
        return $this->database->change('DELETE FROM people WHERE last_day < ? AND NOT EXISTS (SELECT 1 FROM presets p WHERE p.author = people.github_id)', [gmdate('Y-m-d', (int) strtotime(self::UNUSED, $this->now))]);
    }
}
