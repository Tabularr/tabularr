<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\EpisodeOrders;

use App\Core\Utils\RowCast;
use App\MediaServer\EpisodeOrders\OrderFollowUp;
use App\MediaServer\EpisodeOrders\OrderFollowUpRepository;
use App\MediaServer\EpisodeOrders\OrderWaitingFile;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use Tests\Support\EpisodeOrderDatabaseTest;

/**
 * A follow-up keeps each waiting file with the episode the order lists at its number, whole enough
 * for the next read to judge a Jellyfin or Emby episode that has no GUID of a provider by its
 * number, its title, its IDs, and its date.
 */
final class OrderFollowUpRepositoryTest extends EpisodeOrderDatabaseTest
{
    public function testAWaitingFileReadsBackWithTheListedEpisodesNumberTitleIdsAndDate(): void
    {
        $then = new ServerEpisode('', 4, 1, 'tvdb://6142001', 'Swimming', '2017-08-07', ['tvdb' => ['6142001'], 'imdb' => ['tt6806392']]);
        $owed = $this->followUps()->owe(new OrderFollowUp(2, 1, 'server-a', 'show-guid', 0, [new OrderWaitingFile('jf-1', $then, 'S04E01 Swimming')], '', ''));
        self::assertTrue($owed->isSuccess(), $owed->getMessage());
        $this->exec("UPDATE runtime.mediaserver_order_follow_ups SET next_read_at = '2000-01-01 00:00:00'");

        $due = $this->followUps()->due(2);

        self::assertTrue($due->isSuccess(), $due->getMessage());
        $file = $due->getValue()[0]->waiting[0] ?? null;
        self::assertNotNull($file);
        self::assertSame(['jf-1', 'S04E01 Swimming'], [$file->remoteId, $file->label]);
        self::assertSame(
            [4, 1, 'tvdb://6142001', 'Swimming', '2017-08-07', ['tvdb' => ['6142001'], 'imdb' => ['tt6806392']]],
            [$file->then->season, $file->then->number, $file->then->guid, $file->then->title, $file->then->date, $file->then->ids],
        );
    }

    /** A row kept before the date was stored reads back with no date, rather than ending the wait. */
    public function testARowKeptWithoutADateStillReadsBack(): void
    {
        $this->exec("INSERT INTO runtime.mediaserver_order_follow_ups (connection_id, media_title_id, server_id, guid, set_at, reads, next_read_at, waiting_json, outcome_rest, outcome_kind)
            VALUES (2, 1, 'server-a', 'show-guid', '2000-01-01 00:00:00', 1, '2000-01-01 00:00:00',
            '[{\"remoteId\":\"jf-1\",\"label\":\"S04E01 Swimming\",\"then\":{\"season\":4,\"number\":1,\"guid\":\"tvdb://6142001\",\"title\":\"Swimming\",\"ids\":{\"tvdb\":[\"6142001\"]}}}]', '', '')");

        $file = $this->followUps()->due(2)->getValue()[0]->waiting[0] ?? null;

        self::assertNotNull($file);
        self::assertNull($file->then->date);
        self::assertSame('Swimming', $file->then->title);
    }

    /**
     * A follow-up whose server showed the same files otherwise at two reads in a row is left out of
     * the series the card says Updating for, so the card counts the files, but it is still due, so
     * the later owed reads look for the files.
     */
    public function testAStoppedFollowUpIsLeftOutOfTheNextReadsButStaysDue(): void
    {
        $file = new OrderWaitingFile('jf-1', new ServerEpisode('', 4, 1, 'tvdb://6142001', 'Swimming'), 'S04E01 Swimming');
        $followUp = new OrderFollowUp(2, 1, 'server-a', 'show-guid', 0, [$file], '', '');
        self::assertTrue($this->followUps()->owe($followUp)->isSuccess());
        self::assertSame([1], array_keys($this->followUps()->nextReads([1])->getValue()));

        self::assertTrue($this->followUps()->read($followUp, [$file], stopped: true)->isSuccess());
        $this->exec("UPDATE runtime.mediaserver_order_follow_ups SET next_read_at = '2000-01-01 00:00:00'");

        self::assertSame([], $this->followUps()->nextReads([1])->getValue());
        $due = $this->followUps()->due(2)->getValue()[0] ?? self::fail('The follow-up is not due.');
        self::assertTrue($due->stopped);
        self::assertSame(['jf-1'], array_map(static fn(OrderWaitingFile $waiting): string => $waiting->remoteId, $due->waiting));
        self::assertSame(1, $due->reads);
    }

    /**
     * The reads Set Episode Order makes before the first owed read keep the files that still wait,
     * so the first owed read compares with the read just before it, but they count no read and leave
     * the time of the next one.
     */
    public function testKeepingTheWaitingFilesCountsNoRead(): void
    {
        $one = new OrderWaitingFile('jf-1', new ServerEpisode('', 4, 1, 'tvdb://6142001', 'Swimming'), 'S04E01 Swimming');
        $two = new OrderWaitingFile('jf-2', new ServerEpisode('', 4, 2, 'tvdb://6142002', 'Diving'), 'S04E02 Diving');
        $followUp = new OrderFollowUp(2, 1, 'server-a', 'show-guid', 0, [$one, $two], '', '');
        self::assertTrue($this->followUps()->owe($followUp)->isSuccess());
        $next = $this->db->querySingle('SELECT next_read_at FROM runtime.mediaserver_order_follow_ups');

        self::assertTrue($this->followUps()->keepWaiting($followUp, [$two])->isSuccess());

        self::assertSame($next, $this->db->querySingle('SELECT next_read_at FROM runtime.mediaserver_order_follow_ups'));
        $kept = $this->followUps()->owedOf(2, [1])->getValue()[0] ?? self::fail('The follow-up is gone.');
        self::assertSame([0, ['jf-2'], false], [$kept->reads, array_map(static fn(OrderWaitingFile $waiting): string => $waiting->remoteId, $kept->waiting), $kept->stopped]);
    }

    /**
     * The Episode Matching card asks {@see OrderFollowUpRepository::nextReads()} which of its series
     * a server is still applying a new order to, so the read stays on this one table, which holds a
     * row only while a read is owed and forgets it within 15 minutes. It reads no other table and
     * sorts nothing, so it stays as quick as the handful of rows it holds.
     */
    public function testTheNextReadsOfTheCardsSeriesReadOnlyTheFollowUps(): void
    {
        $plan = $this->db->query('EXPLAIN QUERY PLAN SELECT media_title_id, connection_id, next_read_at FROM "runtime"."mediaserver_order_follow_ups"
            WHERE media_title_id IN (1, 2, 3) AND COALESCE(json_extract(CASE WHEN json_valid(waiting_json) THEN waiting_json END, \'$.stopped\'), 0) = 0');
        self::assertNotFalse($plan);
        $details = [];
        while (($row = $plan->fetchArray(SQLITE3_ASSOC)) !== false) {
            $details[] = RowCast::string($row['detail'] ?? null);
        }

        self::assertCount(1, $details, implode("\n", $details));
        self::assertMatchesRegularExpression('/^(SCAN|SEARCH) (runtime\\.)?mediaserver_order_follow_ups\b/', $details[0]);

        $owed = $this->followUps()->owe(new OrderFollowUp(2, 1, 'server-a', 'show-guid', 0, [], '', ''));
        self::assertTrue($owed->isSuccess(), $owed->getMessage());
        $next = $this->followUps()->nextReads([1, 5]);
        self::assertTrue($next->isSuccess(), $next->getMessage());
        self::assertSame([1], array_keys($next->getValue()));
        self::assertSame([2], array_keys($next->getValue()[1]));
    }
}
