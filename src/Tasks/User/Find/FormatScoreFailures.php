<?php

declare(strict_types=1);

namespace App\Tasks\User\Find;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * The titles one run of a custom format score task could not read the scores of, and the
 * warnings the run's end writes about them.
 *
 * Each title's files fail with a report that names the title's own reason, and the title's line
 * goes to the task log at debug. The run's end then writes one warning for each connection and
 * reason with how many titles it left unread, such as "The custom format scores of 12 titles
 * could not be read, because Lab Radarr has been unavailable since 2026-12-10 20:03:36.", so
 * the Events page holds one row for each connection rather than one row about "this title".
 */
final class FormatScoreFailures
{
    private const string SCORES_NOT_READ = 'The custom format scores of this title could not be read';
    private const string ANSWER_WITHOUT_SCORES = 'The answer held no custom format scores.';
    private const string NO_SCORES_FROM = '%s listed the files of this title without them.';

    /**
     * How many titles each reason left unread, by reason, by connection name, in the order the
     * run met them.
     *
     * @var array<string, array<string, int>>
     */
    private array $titles = [];

    /** Starts a run with no title left unread. */
    public function clear(): void
    {
        $this->titles = [];
    }

    /**
     * Counts a title whose scores the connection named `$manager` did not give, and returns the
     * failure its files report: a fixed first line, so the task monitor groups every such title,
     * and the answer as its cause. A failed answer names the connection with why, and an answer
     * that came back without scores is named here.
     *
     * @param Result<list<string>> $known the answer to the request for the title's files
     * @return Result<never>
     */
    public function add(Result $known, string $manager): Result
    {
        $reason = $known->isSuccess() ? sprintf('%s answered without any custom format scores.', $manager) : self::firstLine($known, $manager);
        $this->titles[$manager][$reason] = ($this->titles[$manager][$reason] ?? 0) + 1;

        return Result::commandFailure(self::SCORES_NOT_READ, LogLevel::Debug)->withCause(
            $known->isSuccess() ? Result::dependencyFailure(self::ANSWER_WITHOUT_SCORES . "\n" . sprintf(self::NO_SCORES_FROM, $manager), LogLevel::Debug) : $known,
        );
    }

    /**
     * One warning for each connection and reason of the run, which says how many titles it left
     * unread and why. A reason that starts with the connection's name follows "because", and any
     * other reason follows a sentence that names the connection.
     *
     * @return list<Result<never>>
     */
    public function warnings(): array
    {
        $warnings = [];
        foreach ($this->titles as $manager => $reasons) {
            $manager = (string) $manager;
            foreach ($reasons as $reason => $count) {
                $reason = (string) $reason;
                $reason = preg_match('/[.!?]["\')]*$/', $reason) === 1 ? $reason : $reason . '.';
                $titles = CountFormatter::withNoun($count, 'title', 'titles');
                $warnings[] = Result::dependencyFailure(str_starts_with($reason, $manager . ' ')
                    ? sprintf('The custom format scores of %s could not be read, because %s', $titles, $reason)
                    : sprintf('The custom format scores of %s could not be read from %s. %s', $titles, $manager, $reason), LogLevel::Warning);
            }
        }

        return $warnings;
    }

    /**
     * The first line of a failed answer, which names the connection and why, such as "Lab Radarr
     * did not answer.", or that the connection did not answer when the failure says nothing.
     *
     * @param Result<list<string>> $known
     */
    private static function firstLine(Result $known, string $manager): string
    {
        $line = trim(explode("\n", trim($known->getMessage()))[0]);

        return $line !== '' ? $line : sprintf('%s did not answer.', $manager);
    }
}
