<?php

declare(strict_types=1);

namespace FeedbackSite\Store;

use FeedbackSite\Form\Refusal;
use FeedbackSite\Form\Submission;

/**
 * Keeps each message as a row of `messages` in MariaDB.
 *
 * A named lock holds the count and the write together, so requests at the last place cannot pass the
 * ceiling together. The form's id is unique, so one form is one row whatever the ledger remembers.
 */
final readonly class MariaDbMessageStore implements MessageStore
{
    private const string LOCK = 'keep';

    /** How long a message waits for the one before it. Writing one takes milliseconds. */
    private const int LOCK_SECONDS = 5;

    /** MariaDB's number for a second row with a unique value. */
    private const int DUPLICATE = 1062;

    public function __construct(
        private Database $database,
    ) {}

    public function keep(Submission $sent, string $form, int $now): ?Refusal
    {
        try {
            if (!$this->database->takeLock(self::LOCK, self::LOCK_SECONDS)) {
                return Refusal::NotKept;
            }
        } catch (DatabaseFailure) {
            return Refusal::NotKept;
        }
        try {
            if ($this->database->number('SELECT COUNT(*) FROM messages') >= self::MOST) {
                return Refusal::Full;
            }
            $this->database->change(
                'INSERT INTO messages (form, kind, message, reply, app, received_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$form, $sent->kind->value, $sent->message, $sent->reply, $sent->app, gmdate('Y-m-d H:i:s', $now)],
            );

            return null;
        } catch (DatabaseFailure $failure) {
            return $failure->getCode() === self::DUPLICATE ? Refusal::SentBefore : Refusal::NotKept;
        } finally {
            $this->free();
        }
    }

    /** Frees the lock. A connection that is gone has freed it already. */
    private function free(): void
    {
        try {
            $this->database->freeLock(self::LOCK);
        } catch (DatabaseFailure) {
            // MariaDB frees a lock when its connection ends.
        }
    }
}
