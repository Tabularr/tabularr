<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use App\Core\Utils\RowCast;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TitleTagStateDatabaseTest;

/**
 * Random changes on every side with the faults a real sync meets, held against a model of what
 * the design promises once the faults stop.
 *
 * Each seed runs several epochs over six titles, three tags, and four connections linked Both
 * Ways: Plex, Jellyfin, Emby, and Sonarr. An epoch makes random changes here and in the
 * connections, runs two rounds in which each send may be lost (the connection takes it and keeps
 * nothing, as Plex does for a wrong section type) and each connection's read may fail or answer
 * with no tags (both are no read, because the refresher holds an empty answer). Before its changes,
 * a connection may make a title's item again under a new number, holding its old tags or none, and
 * is read: a change made on an item that is made again before any read sees it is lost by design,
 * because a read of a made-again item records it and changes nothing. A second set of
 * changes follows, made against what each side holds by then, so two sides can change one pair in
 * opposite directions while a send is on its way. Rounds with no fault then run until nothing is
 * owed.
 *
 * The model records, for each pair, the directions its changes took in the epoch. Afterwards:
 *
 * - every connection holds exactly the tags that are on here, and no send waits;
 * - a pair nobody changed keeps its value, so no fault turns a tag on or off by itself;
 * - a pair whose changes all took one direction ends in that direction, so a removal in one
 *   server stays removed (606's case) and an addition stays added.
 *
 * A pair changed in both directions is held only to the first rule, because which change counts
 * depends on when each side was read; TitleTagSyncCasesTest holds decision 1 on fixed cases.
 */
final class TitleTagSyncPropertyTest extends TitleTagStateDatabaseTest
{
    private const array CONNECTIONS = [self::PLEX, self::JELLYFIN, self::EMBY, self::SONARR];
    private const array TITLES = [10, 11, 12, 13, 14, 15];
    private const array TAGS = [1, 2, 3];

    /** @var array<int, array<int, string>> the item number each connection holds each title under */
    private array $items = [];
    private int $nextItem = 1000;

    #[DataProvider('seeds')]
    public function testEverySideAgreesAfterFaultsAndKeepsEveryOneWayChange(int $seed): void
    {
        mt_srand($seed);
        foreach (self::TAGS as $tagId) {
            $this->tag($tagId, self::CONNECTIONS);
        }
        foreach (self::CONNECTIONS as $connection) {
            foreach (self::TITLES as $title) {
                $this->items[$connection][$title] = (string) $this->nextItem++;
                $this->holds($connection, $title, [], $this->items[$connection][$title]);
            }
            $this->read($connection);
        }

        for ($epoch = 0; $epoch < 4; $epoch++) {
            /** @var array<string, array<string, true>> $directions pair => direction => true */
            $directions = [];
            $this->remakeSomeItems();
            foreach (self::CONNECTIONS as $connection) {
                $this->read($connection);
            }
            $this->settle($seed, $epoch);
            $before = $this->stateHere();
            $this->changeSomething($directions);
            $this->faultyRound();
            $this->changeSomething($directions);
            $this->faultyRound();
            $this->settle($seed, $epoch);

            $after = $this->stateHere();
            foreach (self::TITLES as $title) {
                foreach (self::TAGS as $tagId) {
                    $pair = $title . ':' . $tagId;
                    $made = array_keys($directions[$pair] ?? []);
                    $where = sprintf('seed %d, epoch %d, title %d, tag %d, changes %s', $seed, $epoch, $title, $tagId, implode(' ', $made));
                    if ($made === []) {
                        self::assertSame($before[$pair], $after[$pair], 'Nobody changed it, so it keeps its value: ' . $where);
                    } elseif (count($made) === 1) {
                        self::assertSame($made[0] === 'add', $after[$pair], 'Every change took one direction: ' . $where);
                    }
                }
            }
        }
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        foreach (range(1, 24) as $seed) {
            yield 'seed ' . $seed => [$seed];
        }
    }

    /**
     * A few random changes: a person here, or a connection's own change of its item, each made
     * against what that side holds now.
     *
     * @param array<string, array<string, true>> $directions
     */
    private function changeSomething(array &$directions): void
    {
        $here = $this->stateHere();
        for ($change = mt_rand(1, 5); $change > 0; $change--) {
            $title = self::TITLES[mt_rand(0, count(self::TITLES) - 1)];
            $tagId = self::TAGS[mt_rand(0, count(self::TAGS) - 1)];
            $side = mt_rand(0, count(self::CONNECTIONS));
            $pair = $title . ':' . $tagId;
            if ($side === 0) {
                $on = $here[$pair];
                $on ? $this->removeHere($title, $tagId) : $this->addHere($title, $tagId);
                $here[$pair] = !$on;
                $directions[$pair][$on ? 'remove' : 'add'] = true;
                continue;
            }
            $connection = self::CONNECTIONS[$side - 1];
            $held = $this->itemsOf($connection, $title)[0][1];
            $has = in_array($tagId, $held, true);
            $tags = $has ? array_values(array_diff($held, [$tagId])) : [...$held, $tagId];
            $this->holds($connection, $title, $tags, $this->items[$connection][$title]);
            $directions[$pair][$has ? 'remove' : 'add'] = true;
        }
    }

    /** One sync with faults: each send may be lost, and each connection's read may fail or answer with no tags. */
    private function faultyRound(): void
    {
        foreach (self::CONNECTIONS as $connection) {
            $this->deliverLosing($connection, 25);
            if (mt_rand(1, 100) > 30) {
                $this->read($connection);
            }
        }
    }

    /** A connection makes some titles' items again under a new number, holding its old tags or none. */
    private function remakeSomeItems(): void
    {
        foreach (self::CONNECTIONS as $connection) {
            foreach (self::TITLES as $title) {
                if (mt_rand(1, 100) > 10) {
                    continue;
                }
                $held = mt_rand(0, 1) === 1 ? $this->itemsOf($connection, $title)[0][1] : [];
                $old = $this->items[$connection][$title];
                $this->items[$connection][$title] = (string) $this->nextItem++;
                if ($this->isServer($connection)) {
                    $this->exec("DELETE FROM mediaserver_titles WHERE connection_id = {$connection} AND remote_id = '{$old}'");
                }
                $this->holds($connection, $title, $held, $this->items[$connection][$title]);
            }
        }
    }

    /** Syncs with no fault until nothing is owed and every connection holds what is on here. */
    private function settle(int $seed, int $epoch): void
    {
        for ($round = 0; $round < 8; $round++) {
            foreach (self::CONNECTIONS as $connection) {
                $this->deliver($connection);
                $this->read($connection);
            }
            if ($this->agreed()) {
                return;
            }
        }
        self::fail(sprintf('Seed %d, epoch %d did not settle: %s', $seed, $epoch, json_encode([
            'owed' => $this->rows("SELECT mapping_id, media_title_id, send_operation, send_state, attempts, last_error FROM tag_mapping_titles WHERE send_state IS NOT NULL"),
            'here' => $this->stateHere(),
        ])));
    }

    private function agreed(): bool
    {
        if ($this->rows('SELECT 1 FROM tag_mapping_titles WHERE send_state IS NOT NULL') !== []) {
            return false;
        }
        $here = $this->stateHere();
        foreach (self::CONNECTIONS as $connection) {
            foreach (self::TITLES as $title) {
                $held = $this->itemsOf($connection, $title)[0][1];
                foreach (self::TAGS as $tagId) {
                    if (in_array($tagId, $held, true) !== $here[$title . ':' . $tagId]) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /** @return array<string, bool> whether each pair is on here */
    private function stateHere(): array
    {
        $out = [];
        foreach (self::TITLES as $title) {
            $on = $this->on($title);
            foreach (self::TAGS as $tagId) {
                $out[$title . ':' . $tagId] = in_array($tagId, $on, true);
            }
        }

        return $out;
    }

    /** Delivers a connection's waiting sends, losing each with the chance given in percent: a lost send is taken and does nothing. */
    private function deliverLosing(int $connection, int $lossPercent): void
    {
        $waiting = $this->rows("SELECT r.id, r.media_title_id, r.send_operation, m.tag_id FROM tag_mapping_titles r
            JOIN tag_mappings m ON m.id = r.mapping_id WHERE r.send_state = 'waiting' AND m.connection_id = {$connection}");
        foreach ($waiting as $send) {
            if (mt_rand(1, 100) <= $lossPercent) {
                $this->exec("UPDATE tag_mapping_titles SET send_state = 'sent', attempts = attempts + 1 WHERE id = " . RowCast::int($send['id'] ?? null));
                continue;
            }
            $title = RowCast::int($send['media_title_id'] ?? null);
            $tagId = RowCast::int($send['tag_id'] ?? null);
            $held = $this->itemsOf($connection, $title)[0][1];
            $tags = $send['send_operation'] === 'add' ? array_values(array_unique([...$held, $tagId])) : array_values(array_diff($held, [$tagId]));
            $this->holds($connection, $title, $tags, $this->items[$connection][$title]);
            $this->exec("UPDATE tag_mapping_titles SET send_state = 'sent', attempts = attempts + 1 WHERE id = " . RowCast::int($send['id'] ?? null));
        }
    }
}
