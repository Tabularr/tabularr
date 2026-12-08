<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Identity;

use App\Library\Identity\TitleCreditChanges;
use App\Library\Identity\TitleCreditRow;
use PHPUnit\Framework\TestCase;

/** The writes that turn a title's stored credits into the ones a Plex sync lists. */
final class TitleCreditChangesTest extends TestCase
{
    public function testMatchingCreditsNeedNoWrite(): void
    {
        $changes = TitleCreditChanges::between(
            [self::stored(1, 10, 'actor', 'Hero', 0), self::stored(2, 11, 'director', null, 0)],
            [self::link(10, 'actor', 'Hero', 0), self::link(11, 'director', null, 0)],
            false,
        );

        self::assertNotNull($changes);
        self::assertTrue($changes->isEmpty());
    }

    public function testOnlyTheDifferencesAreWritten(): void
    {
        $changes = TitleCreditChanges::between(
            [self::stored(1, 10, 'actor', 'Hero', 0), self::stored(2, 11, 'actor', 'Villain', 1), self::stored(3, 12, 'actor', null, 2)],
            [self::link(10, 'actor', 'Hero', 0), self::link(11, 'actor', 'Antihero', 1), self::link(13, 'actor', null, 2), self::link(0, 'actor', null, 3)],
            false,
        );

        self::assertNotNull($changes);
        self::assertSame([3], $changes->deletes);
        self::assertSame([['id' => 2, 'character_name' => 'Antihero', 'sort_order' => 1, 'server_connection_id' => null]], $changes->updates);
        self::assertSame([self::link(13, 'actor', null, 2)], $changes->inserts);
        self::assertFalse($changes->isEmpty());
    }

    /** One person in two roles is two credits, and a person listed twice in a role keeps the later listing. */
    public function testACreditIsAPersonInARole(): void
    {
        $changes = TitleCreditChanges::between(
            [self::stored(1, 10, 'actor', 'Hero', 0)],
            [self::link(10, 'actor', 'Hero', 0), self::link(10, 'director', null, 0), self::link(10, 'actor', 'Hero', 5)],
            false,
        );

        self::assertNotNull($changes);
        self::assertSame([], $changes->deletes);
        self::assertSame([['id' => 1, 'character_name' => 'Hero', 'sort_order' => 5, 'server_connection_id' => null]], $changes->updates);
        self::assertSame([self::link(10, 'director', null, 0)], $changes->inserts);
    }

    /** A plain pass keeps a provider's cast, and a refresh takes it over. */
    public function testAProviderCastIsReplacedOnlyByARefresh(): void
    {
        $stored = [self::stored(1, 10, 'actor', 'Hero', 0, 9), self::stored(2, 11, 'actor', 'Friend', 1, 9)];
        $links = [self::link(10, 'actor', 'Hero', 0), self::link(12, 'actor', null, 1)];

        self::assertNull(TitleCreditChanges::between($stored, $links, false));

        $changes = TitleCreditChanges::between($stored, $links, true);
        self::assertNotNull($changes);
        self::assertSame([2], $changes->deletes);
        self::assertSame([['id' => 1, 'character_name' => 'Hero', 'sort_order' => 0, 'server_connection_id' => null]], $changes->updates, 'the listed provider credit becomes the sync\'s');
        self::assertSame([self::link(12, 'actor', null, 1)], $changes->inserts);
    }

    /** A sync that lists nobody deletes its own credits and keeps a provider's, in either pass. */
    public function testAnEmptyListingDeletesOnlyCreditsNoProviderWrote(): void
    {
        $stored = [self::stored(1, 10, 'actor', null, 0, 9), self::stored(2, 11, 'actor', null, 1)];

        foreach ([false, true] as $replaces) {
            $changes = TitleCreditChanges::between($stored, [self::link(0, 'actor', null, 0)], $replaces);
            self::assertNotNull($changes);
            self::assertSame([2], $changes->deletes);
            self::assertSame([], $changes->updates);
            self::assertSame([], $changes->inserts);
        }
    }

    /**
     * A sync records its media server connection on every credit it writes, and takes over a matching
     * credit whose server is empty or not in use, but leaves one that another server in use wrote as it
     * is, its character and billing included, so two servers that hold the title do not write it in turns.
     */
    public function testTheSyncTakesOverACreditWhoseServerIsEmptyOrNotInUse(): void
    {
        $changes = TitleCreditChanges::between(
            [
                self::stored(1, 10, 'actor', 'Hero', 0),
                self::stored(2, 11, 'actor', 'Friend', 1, server: 4, serverInUse: true),
                self::stored(3, 12, 'actor', 'Rival', 2, server: 6, serverInUse: false),
                self::stored(4, 13, 'actor', 'Lead', 3, server: 5, serverInUse: true),
                self::stored(5, 14, 'actor', 'Other', 4, server: 4, serverInUse: true),
            ],
            [
                self::link(10, 'actor', 'Hero', 0), self::link(11, 'actor', 'Friend', 1), self::link(12, 'actor', 'Rival', 2),
                self::link(13, 'actor', 'Lead', 3), self::link(14, 'actor', 'Another', 4),
            ],
            false,
            5,
        );

        self::assertNotNull($changes);
        self::assertSame([
            ['id' => 1, 'character_name' => 'Hero', 'sort_order' => 0, 'server_connection_id' => 5],
            ['id' => 3, 'character_name' => 'Rival', 'sort_order' => 2, 'server_connection_id' => 5],
        ], $changes->updates);
        self::assertSame([], $changes->deletes);
        self::assertSame([], $changes->inserts);
    }

    /**
     * A provider's cast stored beside the cast of a Plex that was off can credit one person in a role
     * twice. The Plex credit takes the listing, whichever comes first, and the provider's goes, so
     * the refresh never turns the provider's credit into a second Plex credit of that person.
     */
    public function testAPersonCreditedByPlexAndByAProviderKeepsThePlexCredit(): void
    {
        $changes = TitleCreditChanges::between(
            [
                self::stored(1, 10, 'actor', 'Tyler Durden', 0, 9),
                self::stored(2, 11, 'actor', 'Marla Singer', 1, 9),
                self::stored(3, 10, 'actor', 'Tyler', 1, server: 4, serverInUse: true),
            ],
            [self::link(10, 'actor', 'Tyler', 1)],
            true,
            4,
        );

        self::assertNotNull($changes);
        self::assertSame([1, 2], $changes->deletes);
        self::assertSame([], $changes->updates);
        self::assertSame([], $changes->inserts);
    }

    /**
     * Plex and Jellyfin can both hold a title, and each keeps its own cast. A Jellyfin sync deletes
     * only its own credits it no longer lists and the credits of a server that is off, and leaves
     * every credit Plex in use wrote, whether Jellyfin lists that person or not.
     */
    public function testASyncLeavesTheCreditsAnotherServerInUseWrote(): void
    {
        $changes = TitleCreditChanges::between(
            [
                self::stored(1, 10, 'actor', 'Walter White', 0, server: 4, serverInUse: true),
                self::stored(2, 11, 'actor', 'Jesse Pinkman', 1, server: 4, serverInUse: true),
                self::stored(3, 12, 'actor', 'Skyler White', 2, server: 7, serverInUse: true),
                self::stored(4, 13, 'actor', 'Hank Schrader', 3, server: 7, serverInUse: true),
                self::stored(5, 14, 'actor', 'Saul Goodman', 4, server: 6, serverInUse: false),
            ],
            [self::link(10, 'actor', 'Walter White / Heisenberg', 0), self::link(12, 'actor', 'Skyler White', 1), self::link(15, 'actor', 'Marie Schrader', 2)],
            true,
            7,
        );

        self::assertNotNull($changes);
        self::assertSame([4, 5], $changes->deletes, 'its own unlisted credit and the credit of a server that is off go');
        self::assertSame([['id' => 3, 'character_name' => 'Skyler White', 'sort_order' => 1, 'server_connection_id' => 7]], $changes->updates);
        self::assertSame([self::link(15, 'actor', 'Marie Schrader', 2)], $changes->inserts);
    }

    /** A sync that lists nobody keeps the credits another server in use wrote, as it keeps a provider's. */
    public function testAnEmptyListingKeepsTheCreditsAnotherServerInUseWrote(): void
    {
        $changes = TitleCreditChanges::between(
            [self::stored(1, 10, 'actor', null, 0, server: 4, serverInUse: true), self::stored(2, 11, 'actor', null, 1, server: 7, serverInUse: true), self::stored(3, 12, 'actor', null, 2)],
            [],
            true,
            7,
        );

        self::assertNotNull($changes);
        self::assertSame([2, 3], $changes->deletes);
    }

    private static function stored(int $id, int $person, string $role, ?string $character, int $order, ?int $provider = null, ?int $server = null, bool $serverInUse = false): TitleCreditRow
    {
        return TitleCreditRow::fromRow([
            'id' => $id, 'person_id' => $person, 'role_kind' => $role, 'character_name' => $character,
            'sort_order' => $order, 'provider_connection_id' => $provider, 'server_connection_id' => $server, 'server_in_use' => $serverInUse ? 1 : 0,
        ]);
    }

    /** @return array{person_id: int, role_kind: string, character_name: string|null, sort_order: int} */
    private static function link(int $person, string $role, ?string $character, int $order): array
    {
        return ['person_id' => $person, 'role_kind' => $role, 'character_name' => $character, 'sort_order' => $order];
    }
}
