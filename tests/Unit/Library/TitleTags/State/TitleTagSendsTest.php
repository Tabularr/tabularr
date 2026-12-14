<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use App\Config\SettingsRegistry;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use App\Library\TitleTags\State\TitleTagSends;
use Tests\Support\TitleTagStorageTest;

/**
 * The sends each link owes, as `tag_mapping_titles` keeps them: claiming the ready ones in their
 * order, an attempt and its backoff, a postponement that spends none, a refusal, a copy, letting a
 * link's sends go while it keeps what it confirmed, and settling what a read judged.
 *
 * The fixture is one Sonarr connection with tags 1 and 2 linked Both Ways as links 1 and 2, titles
 * 10, 11, and 12, and link 1 owing an add on title 10.
 */
final class TitleTagSendsTest extends TitleTagStorageTest
{
    private TitleTagSends $sends;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sends = $this->stack->sends;
    }

    public function testEmptyRequestsWriteNothing(): void
    {
        self::assertSame(0, self::assertSucceeded($this->sends->owe([])));
        self::assertSame(0, self::assertSucceeded($this->sends->oweRemovals(1, [])));
        self::assertSame(0, self::assertSucceeded($this->sends->markSent([])));
        self::assertSame(0, self::assertSucceeded($this->sends->markFailed([], 'no')));
        self::assertSame(0, self::assertSucceeded($this->sends->postpone([], 'no')));
        self::assertSame([['id' => 1]], $this->rows('SELECT id FROM tag_mapping_titles'));
    }

    /** The counts of a large selection add up across the chunks each statement runs in. */
    public function testCountsAccumulateAcrossStorageChunks(): void
    {
        $this->exec("WITH RECURSIVE ids(id) AS (SELECT 100 UNION ALL SELECT id + 1 FROM ids WHERE id < 699)
            INSERT INTO media_titles (id, title_path, kind, created_at, updated_at)
            SELECT id, '/many/' || id, 'movie', '2026-01-01', '2026-01-01' FROM ids");

        self::assertSame(600, self::assertSucceeded($this->sends->oweRemovals(1, range(100, 699))));
        $claimed = self::assertSucceeded($this->sends->claimReady(1000));
        self::assertCount(601, $claimed);
        self::assertSame(601, self::assertSucceeded($this->sends->markSent(array_column($claimed, 'id'))));
        self::assertSame([['sent' => 601]], $this->rows("SELECT COUNT(*) AS sent FROM tag_mapping_titles WHERE send_state = 'sent' AND attempts = 1"));
    }

    /** Ready sends come by link, additions before removals, then in the order they were owed, and the limit holds. */
    public function testReadySendsSortByLinkOperationAndIdAndRespectTheLimit(): void
    {
        self::assertSucceeded($this->sends->oweRemovals(2, [11]));
        self::assertSucceeded($this->sends->oweRemovals(1, [12]));

        self::assertSame(
            [[1, 10, 'add'], [1, 12, 'remove']],
            array_map(static fn(array $send): array => [$send['mapping_id'], $send['media_title_id'], $send['operation']], self::assertSucceeded($this->sends->claimReady(2))),
        );
        self::assertSame(
            [[2, 11, 'remove']],
            array_map(static fn(array $send): array => [$send['mapping_id'], $send['media_title_id'], $send['operation']], self::assertSucceeded($this->sends->claimReady(1, [2]))),
            'The links named first come first.',
        );
    }

    /** A send put off further ahead than any backoff can reach is ready, because the clock was set back. */
    public function testASendHeldFartherAheadThanAnyBackoffIsReadyAfterTheClockIsSetBack(): void
    {
        $this->exec("UPDATE tag_mapping_titles SET available_at = '2999-01-01 00:00:00' WHERE id = 1");

        self::assertCount(1, self::assertSucceeded($this->sends->claimReady(10)));
    }

    /** Each failed attempt counts one, waits longer, and a send whose attempts are spent is claimed no more. */
    public function testEachFailureSpendsOneAttemptAndDelaysTheNextTryUntilExhausted(): void
    {
        self::assertSame(1, self::assertSucceeded($this->sends->markFailed([1], 'Sonarr answered 500.')));
        self::assertSame([['send_state' => 'waiting', 'attempts' => 1, 'last_error' => 'Sonarr answered 500.', 'later' => 1]], $this->rows(
            "SELECT send_state, attempts, last_error, available_at > datetime('now') AS later FROM tag_mapping_titles WHERE id = 1",
        ));
        self::assertSame([], self::assertSucceeded($this->sends->claimReady(10)), 'A send waits for its backoff.');

        $this->exec('UPDATE tag_mapping_titles SET available_at = NULL, attempts = ' . SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS . ' WHERE id = 1');
        self::assertSame([], self::assertSucceeded($this->sends->claimReady(10)), 'A send whose attempts are spent is claimed no more.');
    }

    /** A postponed send keeps its attempts and the reason, and waits one backoff. */
    public function testAPostponedSendKeepsItsAttempts(): void
    {
        self::assertSame(1, self::assertSucceeded($this->sends->postpone([1], 'Sonarr is paused.')));

        self::assertSame([['attempts' => 0, 'last_error' => 'Sonarr is paused.']], $this->rows('SELECT attempts, last_error FROM tag_mapping_titles WHERE id = 1'));
        self::assertSame([], self::assertSucceeded($this->sends->claimReady(10)));
    }

    /** A send marked sent counts its attempt and waits for a read, and one sent again is claimed again without counting another. */
    public function testASentSendWaitsForItsReadAndOneSentAgainIsClaimedAgain(): void
    {
        self::assertSame(1, self::assertSucceeded($this->sends->markSent([1])));
        self::assertSame([], self::assertSucceeded($this->sends->claimReady(10)), 'A sent send waits for a read.');

        self::assertSame(1, self::assertSucceeded($this->sends->sendAgain([1])));

        self::assertCount(1, self::assertSucceeded($this->sends->claimReady(10)));
        self::assertSame([['send_state' => 'waiting', 'attempts' => 1]], $this->rows('SELECT send_state, attempts FROM tag_mapping_titles WHERE id = 1'));
    }

    /** A refused pair keeps its reason and is claimed no more, and a pair that owes nothing is not refused. */
    public function testARefusedPairIsClaimedNoMore(): void
    {
        self::assertSame(1, self::assertSucceeded($this->sends->refusePair(1, 10, 'Sonarr took it off again.')));
        self::assertSame(0, self::assertSucceeded($this->sends->refusePair(1, 11, 'Nothing owed.')));

        self::assertSame([['send_state' => 'refused', 'last_error' => 'Sonarr took it off again.']], $this->rows('SELECT send_state, last_error FROM tag_mapping_titles WHERE id = 1'));
        self::assertSame([], self::assertSucceeded($this->sends->claimReady(10)));
    }

    /** The sends of a copy the app holds at another folder wait as a copy and are claimed no more. */
    public function testACopysSendIsMarkedAndClaimedNoMore(): void
    {
        self::assertSame(1, self::assertSucceeded($this->sends->markCopy([1], 'Sonarr holds this series at /other.')));

        self::assertSame([['send_state' => 'copy']], $this->rows('SELECT send_state FROM tag_mapping_titles WHERE id = 1'));
        self::assertSame([], self::assertSucceeded($this->sends->claimReady(10)));
    }

    /** Owing a clear's removal brings back a refused send of the pair as a waiting removal. */
    public function testAClearsRemovalRevivesARefusedSend(): void
    {
        self::assertSucceeded($this->sends->refusePair(1, 10, 'Refused.'));

        self::assertSame(1, self::assertSucceeded($this->sends->oweRemovals(1, [10])));

        self::assertSame([['send_operation' => 'remove', 'send_state' => 'waiting', 'attempts' => 0, 'last_error' => null]], $this->rows('SELECT send_operation, send_state, attempts, last_error FROM tag_mapping_titles WHERE id = 1'));
    }

    /** A link that stops sending lets its sends go and keeps what it confirmed. */
    public function testClearingALinksSendsKeepsWhatItConfirmed(): void
    {
        $this->exec("UPDATE tag_mapping_titles SET confirmed = 1, confirmed_at = '2026-01-01' WHERE id = 1");
        self::assertSucceeded($this->sends->oweRemovals(2, [11]));

        self::assertSame(1, self::assertSucceeded($this->sends->clearForMapping(1)));

        self::assertSame([
            ['mapping_id' => 1, 'confirmed' => 1, 'send_state' => null],
            ['mapping_id' => 2, 'confirmed' => 1, 'send_state' => 'waiting'],
        ], $this->rows('SELECT mapping_id, confirmed, send_state FROM tag_mapping_titles ORDER BY mapping_id'));
    }

    /** Forgetting a pair, a link, or a connection deletes only what it names. */
    public function testForgettingDeletesOnlyWhatItNames(): void
    {
        self::assertSucceeded($this->sends->oweRemovals(1, [11, 12]));
        self::assertSucceeded($this->sends->oweRemovals(2, [11]));

        self::assertSame(1, self::assertSucceeded($this->sends->forgetPair(1, 11)));
        self::assertSame([[1, 10], [1, 12], [2, 11]], $this->pairs());
        self::assertSame(2, self::assertSucceeded($this->sends->forgetMapping(1)));
        self::assertSame([[2, 11]], $this->pairs());
        self::assertSucceeded($this->sends->forgetConnection(1));
        self::assertSame([], $this->pairs());
    }

    /**
     * What a read judged settles each send: an applied one is cleared, an unconfirmed one waits
     * for its backoff, and one whose attempts are spent is refused with a warning that names
     * the operation.
     */
    public function testSettlingClearsAppliedSendsAndRetriesOrRefusesUnconfirmedOnes(): void
    {
        self::assertSucceeded($this->sends->oweRemovals(1, [11, 12]));
        $this->exec("UPDATE tag_mapping_titles SET send_state = 'sent', attempts = 1");
        $this->exec('UPDATE tag_mapping_titles SET attempts = ' . SettingsRegistry::TITLE_TAG_PUSH_MAX_ATTEMPTS . ' WHERE media_title_id = 12');
        $this->exec('CREATE TEMP TABLE read_pairs (mapping_id INTEGER, media_title_id INTEGER, action TEXT)');
        $this->exec("INSERT INTO temp.read_pairs VALUES (1, 10, 'applied'), (1, 11, 'unconfirmed'), (1, 12, 'unconfirmed')");

        $settled = self::assertSucceeded($this->sends->settle(TitleTagSends::READ_TABLE, '2026-01-01 00:00:00'));

        self::assertSame(['applied' => 1, 'unconfirmed' => 1, 'refused' => 1], $settled);
        self::assertSame([
            ['media_title_id' => 10, 'send_state' => null, 'available_at' => null],
            ['media_title_id' => 11, 'send_state' => 'waiting', 'available_at' => '2026-01-01 00:' . sprintf('%02d', intdiv(SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS, 60)) . ':' . sprintf('%02d', SettingsRegistry::TITLE_TAG_PUSH_RETRY_SECONDS % 60)],
            ['media_title_id' => 12, 'send_state' => 'refused', 'available_at' => null],
        ], $this->rows('SELECT media_title_id, send_state, CASE WHEN send_state = \'refused\' THEN NULL ELSE available_at END AS available_at FROM tag_mapping_titles ORDER BY media_title_id'));
        self::assertStringContainsString('kept tag Tag 1 on Title 12 after', $this->scalarText('SELECT last_error FROM tag_mapping_titles WHERE media_title_id = 12'));
    }

    public function testTheRefusalReasonNamesTheOperation(): void
    {
        self::assertStringStartsWith('Sonarr did not keep tag Kids on Bluey after', TitleTagSends::refusalReason('Sonarr', 'Kids', 'Bluey', RemoteTagOperation::Add));
        self::assertStringStartsWith('Sonarr kept tag Kids on Bluey after', TitleTagSends::refusalReason('Sonarr', 'Kids', 'Bluey', RemoteTagOperation::Remove));
        self::assertStringContainsString('auto tagging rule', TitleTagSends::refusalReason('Sonarr', 'Kids', 'Bluey', RemoteTagOperation::Add));
        // A media server has no auto tagging rule, and answers a send into a section the title left
        // without keeping it, as Plex was measured to do.
        foreach ([RemoteTagOperation::Add, RemoteTagOperation::Remove] as $operation) {
            $plex = TitleTagSends::refusalReason('Plex', 'Kids', 'Bluey', $operation, true);
            self::assertStringNotContainsString('auto tagging rule', $plex);
            self::assertStringContainsString('another library section', $plex);
        }
    }

    public function testATableOtherThanAJudgedOneIsRefused(): void
    {
        $result = $this->sends->settle('tag_mapping_titles', '2026-01-01 00:00:00');

        self::assertSame([true, ResultSubtype::InvalidArgumentFailure], [$result->isFailure(), $result->getSubtype()]);
    }

    /** A refused write answers a database failure. */
    /** The comparison's line in the run log says what it changed in words a person reads. */
    public function testTheComparisonSaysHowManyChangesThatWaitItAddedOrDropped(): void
    {
        $owed = $this->sends->oweAll();

        self::assertTrue($owed->isSuccess(), $owed->getMessage());
        self::assertMatchesRegularExpression('/^The comparison with each connection added or dropped [0-9,]+ tag changes? that wait to be sent\.$/', $owed->getMessage());
    }

    public function testARefusedWriteReturnsADatabaseFailure(): void
    {
        $this->refuseWrite('tag_mapping_titles', 'UPDATE');

        $result = $this->sends->markSent([1]);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame([['send_state' => 'waiting']], $this->rows('SELECT send_state FROM tag_mapping_titles WHERE id = 1'));
    }

    /** @return list<array{int, int}> */
    private function pairs(): array
    {
        return array_map(
            static fn(array $row): array => [RowCast::int($row['mapping_id'] ?? null), RowCast::int($row['media_title_id'] ?? null)],
            $this->rows('SELECT mapping_id, media_title_id FROM tag_mapping_titles ORDER BY mapping_id, media_title_id'),
        );
    }

    private function scalarText(string $sql): string
    {
        $row = $this->rows($sql)[0] ?? [];

        return RowCast::string(reset($row));
    }
}
