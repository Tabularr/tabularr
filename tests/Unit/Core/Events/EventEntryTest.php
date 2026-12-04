<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Events;

use App\Core\Events\EventEntry;
use App\Core\Events\EventType;
use PHPUnit\Framework\TestCase;

/**
 * Reading a stored row back, and the two fields whose zero means "no value".
 *
 * `id` and `repeat_count` both arrive from SQLite as plain integers, and both have a
 * value that is not a value: an id of 0 is a row that was never persisted, and a repeat
 * count of 0 is a row that has occurred once. The column counts occurrences and the
 * first one is not stored as a repeat. Passing either through unchanged puts "occurred
 * 0 times" on the events page, or hands an update an id no row has.
 */
final class EventEntryTest extends TestCase
{
    public function testAFullRowIsReadFieldForField(): void
    {
        $entry = EventEntry::fromRow([
            'id' => 42,
            'created_at' => '2026-09-03 10:00:00.000',
            'last_at' => '2026-09-03 10:05:00.000',
            'level' => 'warning',
            'kind' => EventType::Warning->value,
            'message' => 'Scan hit a snag.',
            'origin' => 'LibraryScanSystemTask',
            'source_tag' => 'scan',
            'pid' => 4242,
            'job_id' => 7,
            'repeat_count' => 3,
        ]);

        self::assertSame(42, $entry->id);
        self::assertSame('2026-09-03 10:00:00.000', $entry->createdAt);
        self::assertSame('2026-09-03 10:05:00.000', $entry->lastAt);
        self::assertSame('warning', $entry->level);
        self::assertSame(EventType::Warning, $entry->eventType());
        self::assertSame('Scan hit a snag.', $entry->message);
        self::assertSame('LibraryScanSystemTask', $entry->origin);
        self::assertSame('scan', $entry->sourceTag);
        self::assertSame(4242, $entry->pid);
        self::assertSame(7, $entry->jobId);
        self::assertSame(3, $entry->repeatCount);
    }

    /**
     * An id of zero is not an id. Zero is what a row that has never been written reads
     * as, and null is how the rest of the code spells that. An entry carrying id 0
     * would be updated by id against a row that does not exist.
     */
    public function testAnIdOfZeroReadsAsNoId(): void
    {
        self::assertNull(EventEntry::fromRow(['id' => 0])->id);
        self::assertNull(EventEntry::fromRow([])->id, 'a missing id column is no id either');
    }

    /** One is an id, so the boundary is below it and not on it. */
    public function testTheLowestRealIdIsKept(): void
    {
        self::assertSame(1, EventEntry::fromRow(['id' => 1])->id);
    }

    /**
     * A repeat count of zero is one occurrence.
     *
     * The column exists to say "and it happened again N times"; a stored 0. From an
     * older row, or a column default is a row that happened once, and rendering it as
     * "0" says the event on screen never occurred.
     */
    public function testARepeatCountOfZeroReadsAsASingleOccurrence(): void
    {
        self::assertSame(1, EventEntry::fromRow(['repeat_count' => 0])->repeatCount);
        self::assertSame(1, EventEntry::fromRow([])->repeatCount, 'a missing column is one occurrence');
    }

    /** And one is already a valid count, so nothing is bumped past it. */
    public function testARepeatCountOfOneIsKeptAsOne(): void
    {
        self::assertSame(1, EventEntry::fromRow(['repeat_count' => 1])->repeatCount);
        self::assertSame(2, EventEntry::fromRow(['repeat_count' => 2])->repeatCount);
    }

    /**
     * `last_at` defaults to `created_at`, not to the empty string: a row written before
     * the column existed has occurred exactly once, at the moment it was created, and an
     * empty timestamp sorts before every real row on a page ordered by it.
     */
    public function testAMissingLastAtFallsBackToCreatedAt(): void
    {
        $entry = EventEntry::fromRow(['created_at' => '2026-09-03 10:00:00.000']);

        self::assertSame('2026-09-03 10:00:00.000', $entry->lastAt);
    }

    /**
     * A warning that differs only in its IPv6 address is the same condition, as one that
     * differs in its IPv4 address is, so a host rotating through its /64 folds into one row.
     */
    public function testAWarningFromAnotherIpv6AddressHasTheSameKey(): void
    {
        $key = static fn(string $message): string => self::warning($message)->matchKey();

        self::assertSame(
            $key('API token refused from 2001:db8:1:2::a1b: the token is invalid.'),
            $key('API token refused from 2001:db8:1:2:c:d:e:f: the token is invalid.'),
        );
        self::assertSame($key('Refused 203.0.113.9.'), $key('Refused 198.51.100.77.'));
        self::assertSame('API token refused from #: the token is invalid.', $key('API token refused from 2001:db8::beef: the token is invalid.'));
    }

    /** A colon between words is not an address, so a class name or a label keeps its letters. */
    public function testAMessageWithoutAnAddressKeepsItsWords(): void
    {
        self::assertSame('App\Cache::get failed: ab:cd', self::warning('App\Cache::get failed: ab:cd')->matchKey());
        self::assertNotSame(
            self::warning('App\Cache::get failed.')->matchKey(),
            self::warning('App\Cache::put failed.')->matchKey(),
        );
    }

    /** A curated event's key is its sentence, so a sign-in from another address is its own row. */
    public function testACuratedEventKeepsItsAddress(): void
    {
        $entry = static fn(string $message): EventEntry => EventEntry::fromRow(['kind' => EventType::LoginFailed->value, 'message' => $message]);

        self::assertNotSame(
            $entry('Sign-in failed from 2001:db8::a.')->matchKey(),
            $entry('Sign-in failed from 2001:db8::b.')->matchKey(),
        );
    }

    private static function warning(string $message): EventEntry
    {
        return EventEntry::fromRow(['kind' => EventType::Warning->value, 'message' => $message]);
    }

    /** A type written by an older vocabulary has no case, and says so rather than throwing. */
    public function testATypeOutsideTheVocabularyHasNoCase(): void
    {
        self::assertNull(EventEntry::fromRow(['kind' => 'scan.retired'])->eventType());
    }
}
