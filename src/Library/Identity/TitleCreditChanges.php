<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * The writes that turn a title's stored credits into the credits a Plex sync brings, so
 * {@see PeopleRepository::replaceTitlePeople()} writes only what differs.
 *
 * Invariants:
 * - A credit is a person in a role. A stored credit the sync no longer lists is deleted, and
 *   one it lists with another character or billing is updated. A listed credit with nothing
 *   stored is inserted. A stored credit that matches is not written.
 * - A provider's credit the sync lists becomes the sync's, through an update that clears the
 *   provider columns, and every other provider credit is deleted, because Plex outranks a
 *   metadata provider. Where a credit no provider wrote holds the same person in the same role,
 *   as when a provider's cast was stored beside the cast of a Plex that was off, that credit takes
 *   the listing and the provider's is deleted.
 * - A sync that lists no credits deletes only the credits no provider wrote.
 * - A credit the sync writes names the sync's media server connection, except a credit another
 *   server in use wrote, which keeps its own, so two servers that hold a title do not take its
 *   credits from each other on every pass. A credit whose server is empty, off, or deleted is
 *   taken over.
 */
final readonly class TitleCreditChanges
{
    /**
     * @param list<int> $deletes stored credit ids
     * @param list<array{id: int, character_name: string|null, sort_order: int, server_connection_id: int|null}> $updates
     * @param list<array{person_id: int, role_kind: string, character_name: string|null, sort_order: int}> $inserts
     */
    private function __construct(
        public array $deletes,
        public array $updates,
        public array $inserts,
    ) {}

    /**
     * The changes from `$stored` to `$links`, or null when the title keeps the provider's
     * cast it holds because the sync may not replace another source's. A link with no person
     * is skipped, and a person listed twice in one role takes the later listing. `$serverConnectionId`
     * is the media server connection of the sync, or null for a caller that has none.
     *
     * @param list<TitleCreditRow> $stored
     * @param list<array{person_id: int, role_kind: string, character_name: string|null, sort_order: int}> $links
     */
    public static function between(array $stored, array $links, bool $replacesOtherSources, ?int $serverConnectionId = null): ?self
    {
        $incoming = [];
        foreach ($links as $link) {
            if ($link['person_id'] > 0) {
                $incoming[TitleCreditRow::keyOf($link['person_id'], $link['role_kind'])] = $link;
            }
        }
        if ($incoming === []) {
            $deletes = array_values(array_map(
                static fn(TitleCreditRow $row): int => $row->id,
                array_filter($stored, static fn(TitleCreditRow $row): bool => $row->providerConnectionId === null),
            ));

            return new self($deletes, [], []);
        }
        foreach ($stored as $row) {
            if ($row->providerConnectionId !== null && !$replacesOtherSources) {
                return null;
            }
        }

        // A person a provider's cast and a Plex cast both credit is stored once by each, so the
        // credit no provider wrote takes the listing and the provider's goes, whichever was read first.
        usort($stored, static fn(TitleCreditRow $a, TitleCreditRow $b): int => ($a->providerConnectionId !== null) <=> ($b->providerConnectionId !== null));
        $deletes = [];
        $updates = [];
        foreach ($stored as $row) {
            $link = $incoming[$row->key()] ?? null;
            if ($link === null) {
                $deletes[] = $row->id;
                continue;
            }
            unset($incoming[$row->key()]);
            $server = $row->serverConnectionId !== null && $row->serverInUse ? $row->serverConnectionId : $serverConnectionId;
            if ($row->providerConnectionId !== null || $row->characterName !== $link['character_name'] || $row->sortOrder !== $link['sort_order']
                || $row->serverConnectionId !== $server) {
                $updates[] = ['id' => $row->id, 'character_name' => $link['character_name'], 'sort_order' => $link['sort_order'], 'server_connection_id' => $server];
            }
        }

        return new self($deletes, $updates, array_values($incoming));
    }

    /** Whether the stored credits match already, so nothing is written. */
    public function isEmpty(): bool
    {
        return $this->deletes === [] && $this->updates === [] && $this->inserts === [];
    }
}
