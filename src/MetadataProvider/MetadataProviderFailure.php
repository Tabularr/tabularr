<?php

declare(strict_types=1);

namespace App\MetadataProvider;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Why a metadata provider request failed, carried as a failed `Result`'s reason.
 *
 * {@see KeyRefused} and {@see Unreachable} also end the {@see MetadataProviderPass}, and so
 * does {@see RateLimited} after a run of such requests. A run of answers with a status of 500 or
 * higher ends the pass as {@see Unreachable} too, though each of them is a {@see BadAnswer}. {@see PassEnded} is
 * the answer to every call made on a pass that has ended.
 */
enum MetadataProviderFailure
{
    /** The provider answered 401 or 403 to the key. */
    case KeyRefused;

    /** The provider still answered 429 after every retry. */
    case RateLimited;

    /** No answer arrived: a timeout, a refused connection or a failed name lookup. */
    case Unreachable;

    /** The provider answered 404, so it holds nothing under that id. */
    case NotFound;

    /** The provider answered a status or a body the adapter cannot read. */
    case BadAnswer;

    /** The pass ended earlier, so the call sent no request. */
    case PassEnded;

    /** The case of the name, or null for '' or a name no case has. */
    public static function named(string $name): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->name === $name) {
                return $case;
            }
        }

        return null;
    }

    /**
     * One day of the provider's change feed is not listed in full, because the day is older than the
     * feed reaches, longer than Tabularr reads, or longer than the provider serves. A refresh then fetches again every
     * title it fetched before that day ended, which a failed read of the day never does.
     */
    case FeedDayUnlisted;

    /**
     * Why the provider could not answer for a title, as the clause after "because" in the line
     * the task log keeps for that title.
     */
    public function reason(string $provider): string
    {
        return match ($this) {
            self::KeyRefused  => $provider . ' refused the key',
            self::RateLimited => $provider . ' still answered that it had too many requests after every retry',
            self::Unreachable => 'no answer arrived from ' . $provider,
            self::NotFound    => $provider . ' holds nothing under that ID',
            self::BadAnswer   => $provider . ' gave an answer Tabularr cannot read',
            self::PassEnded   => 'the pass had already ended',
            self::FeedDayUnlisted => $provider . ' cannot list that day of its changes in full',
        };
    }

    /** The reason in a few words, which the pass's one warning gives beside each title it names. */
    public function shortReason(): string
    {
        return match ($this) {
            self::KeyRefused  => 'the key was refused',
            self::RateLimited => 'too many requests',
            self::Unreachable => 'no answer',
            self::NotFound    => 'not found',
            self::BadAnswer   => 'an answer Tabularr cannot read',
            self::PassEnded   => 'the pass ended',
            self::FeedDayUnlisted => 'a day of changes too long to list',
        };
    }

    /**
     * Whether the failure says nothing of the title it answered: the pass had ended, so nothing was
     * asked, or the provider refused the key, which it does to every request alike. Such an answer
     * leaves the title as it was, with no failure recorded against it and the answer it holds kept,
     * and the title stays owed for the next pass. A pass sends several requests at once, so a refused
     * key answers each of them before the pass ends.
     */
    public function saysNothingOfTheTitle(): bool
    {
        return $this === self::PassEnded || $this === self::KeyRefused;
    }

    /**
     * Whether a recheck, which Deep Scan & Update runs, leaves a title that already holds an answer
     * as it was after this failure. These are the failures that say nothing of the title, and those
     * that say only that the provider is busy or did not answer, because a recheck that the provider
     * throttles or drops does not make a stored answer that was right any less right, so it records
     * no failure, moves no time, and leaves no fetch for the next scan to make again.
     */
    public function leavesARecheckedTitleAsItWas(): bool
    {
        return $this->saysNothingOfTheTitle() || $this === self::RateLimited || $this === self::Unreachable;
    }

    /**
     * Whether the failure passes, so the title stays owed and a later scan asks for it again. A
     * title the provider holds nothing under, or one asked after the pass ended, is no such case.
     */
    public function passes(): bool
    {
        return $this !== self::NotFound && $this !== self::PassEnded;
    }

    /**
     * Lowers an answer that failed for one title alone, because the provider holds nothing under
     * its id or answered what the adapter cannot read, to a debug line. The pass names such a
     * title in the task log and counts it in its one warning, so the Events page does not hold a
     * warning for each title.
     *
     * @template T
     * @param Result<T> $answer
     * @return Result<T>
     */
    public static function quietForOneTitle(Result $answer): Result
    {
        $reason = $answer->getFailureReason();

        return $reason === self::NotFound || $reason === self::BadAnswer ? $answer->withLogLevel(LogLevel::Debug) : $answer;
    }
}
