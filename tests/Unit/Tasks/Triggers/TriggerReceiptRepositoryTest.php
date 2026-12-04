<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Triggers;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Tasks\Triggers\TriggerCaller;
use App\Tasks\Triggers\TriggerOutcome;
use App\Tasks\Triggers\TriggerReceipt;
use App\Tasks\Triggers\TriggerReceiptRepository;
use App\Tasks\Triggers\TriggerRefusalCause;
use PHPUnit\Framework\TestCase;

/** The receipts a trigger keeps in `runtime.trigger_receipts`, and the prune each insert runs. */
final class TriggerReceiptRepositoryTest extends TestCase
{
    use \Tests\Support\AssertsResults;

    private SqliteConnection $db;
    private TriggerReceiptRepository $receipts;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        // A refusal is stored only for a trigger that exists, so the main table is stood in for.
        $this->db->exec('CREATE TABLE triggers (id INTEGER PRIMARY KEY)');
        $this->db->exec('INSERT INTO triggers (id) VALUES (1), (2)');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $this->receipts = new TriggerReceiptRepository($mainDatabase, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEachOutcomeIsStoredAsOneRowWithItsFields(): void
    {
        foreach (TriggerOutcome::cases() as $outcome) {
            self::assertSucceeded($this->receipts->record(3, $outcome, 'Download', 2, $outcome === TriggerOutcome::Queued ? null : 'Because.', $outcome === TriggerOutcome::Queued ? 41 : null));
        }

        $stored = self::assertSucceeded($this->receipts->listForTrigger(3));

        self::assertSame(['rejected', 'test', 'ignored', 'skipped', 'queued'], array_map(static fn(TriggerReceipt $r): string => $r->outcome->value, $stored));
        $queued = $stored[4];
        self::assertSame(3, $queued->triggerId);
        self::assertSame('Download', $queued->event);
        self::assertSame(2, $queued->pathCount);
        self::assertNull($queued->reason);
        self::assertSame(41, $queued->jobId);
        self::assertSame('Because.', $stored[0]->reason);
        self::assertNull($stored[0]->jobId);
        self::assertNotSame('', $queued->receivedAt);
    }

    public function testAnEmptyEventAndAMissingJobAreStoredAsNull(): void
    {
        self::assertSucceeded($this->receipts->record(3, TriggerOutcome::Test, '', 0, '', 0));

        $receipt = self::assertSucceeded($this->receipts->listForTrigger(3))[0];

        self::assertNull($receipt->event);
        self::assertNull($receipt->reason);
        self::assertNull($receipt->jobId);
    }

    public function testEachTriggerKeepsOnlyItsNewestRows(): void
    {
        $kept = SettingsRegistry::TRIGGER_RECEIPTS_KEPT;
        for ($i = 1; $i <= $kept + 5; $i++) {
            self::assertSucceeded($this->receipts->record(1, TriggerOutcome::Queued, null, 1, null, $i));
        }
        self::assertSucceeded($this->receipts->record(2, TriggerOutcome::Test, null, 0, 'Reached.'));

        $stored = self::assertSucceeded($this->receipts->listForTrigger(1, $kept + 50));

        self::assertCount($kept, $stored);
        self::assertSame($kept + 5, $stored[0]->jobId);
        self::assertSame(6, $stored[$kept - 1]->jobId);
        self::assertCount(1, self::assertSucceeded($this->receipts->listForTrigger(2)), 'the prune never reaches another trigger');
    }

    public function testThePruneReportsWhatItRemoved(): void
    {
        for ($i = 0; $i < SettingsRegistry::TRIGGER_RECEIPTS_KEPT; $i++) {
            self::assertSame(0, self::assertSucceeded($this->receipts->record(1, TriggerOutcome::Test, null, 0, 'Reached.')));
        }

        self::assertSame(1, self::assertSucceeded($this->receipts->record(1, TriggerOutcome::Test, null, 0, 'Reached.')));
    }

    public function testTheLatestReceiptOfEachTriggerIsKeyedByTrigger(): void
    {
        self::assertSucceeded($this->receipts->record(1, TriggerOutcome::Queued, null, 1, null, 5));
        self::assertSucceeded($this->receipts->record(1, TriggerOutcome::Rejected, null, 0, 'No.'));
        self::assertSucceeded($this->receipts->record(2, TriggerOutcome::Ignored, null, 0, 'Off.'));

        $latest = self::assertSucceeded($this->receipts->latestByTrigger());

        self::assertSame([1, 2], array_keys($latest));
        self::assertSame(TriggerOutcome::Rejected, $latest[1]->outcome);
        self::assertSame(TriggerOutcome::Ignored, $latest[2]->outcome);
    }

    public function testDeletingATriggersReceiptsLeavesTheOthers(): void
    {
        self::assertSucceeded($this->receipts->record(1, TriggerOutcome::Test, null, 0, 'Reached.'));
        self::assertSucceeded($this->receipts->record(2, TriggerOutcome::Test, null, 0, 'Reached.'));

        self::assertSame(1, self::assertSucceeded($this->receipts->deleteForTrigger(1)));

        self::assertSame([], self::assertSucceeded($this->receipts->listForTrigger(1)));
        self::assertCount(1, self::assertSucceeded($this->receipts->listForTrigger(2)));
    }

    /** A refusal replaces the trigger's previous one, and a request naming no trigger writes nothing. */
    public function testEachTriggerKeepsItsNewestRefusalAndNoOtherIdGetsOne(): void
    {
        self::assertSame(1, self::assertSucceeded($this->receipts->recordRefusal(1, 'The request carried no API token.', TriggerRefusalCause::BadToken, new TriggerCaller())));
        self::assertSame(1, self::assertSucceeded($this->receipts->recordRefusal(1, 'The API token is invalid, revoked or expired.', TriggerRefusalCause::BadToken, new TriggerCaller())));
        self::assertSame(0, self::assertSucceeded($this->receipts->recordRefusal(99, 'The request carried no API token.', TriggerRefusalCause::BadToken, new TriggerCaller())));

        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM runtime.trigger_refusals'));
        $listed = self::assertSucceeded($this->receipts->listForTrigger(1));
        self::assertCount(1, $listed);
        self::assertSame(TriggerOutcome::Rejected, $listed[0]->outcome);
        self::assertSame('The API token is invalid, revoked or expired.', $listed[0]->reason);
        self::assertSame(0, $listed[0]->id);
        self::assertNotSame('', $listed[0]->receivedAt);
    }

    /** The refusal takes its place among the receipts by time, and counts toward the limit. */
    public function testTheRefusalIsListedAmongTheReceiptsByTime(): void
    {
        self::assertSucceeded($this->receipts->record(1, TriggerOutcome::Queued, null, 1, null, 5));
        self::assertSucceeded($this->receipts->record(1, TriggerOutcome::Test, null, 0, 'Reached.'));
        $this->db->exec("UPDATE runtime.trigger_receipts SET received_at = CASE job_id WHEN 5 THEN '2026-11-20 10:00:00' ELSE '2026-11-20 12:00:00' END");
        self::assertSucceeded($this->receipts->recordRefusal(1, 'The request carried no API token.', TriggerRefusalCause::BadToken, new TriggerCaller()));
        $this->db->exec("UPDATE runtime.trigger_refusals SET refused_at = '2026-11-20 11:00:00'");

        $listed = self::assertSucceeded($this->receipts->listForTrigger(1));
        self::assertSame(['test', 'rejected', 'queued'], array_map(static fn(TriggerReceipt $r): string => $r->outcome->value, $listed));
        self::assertCount(2, self::assertSucceeded($this->receipts->listForTrigger(1, 2)));
    }

    /** Last Request shows a refusal newer than the trigger's newest receipt, and the receipt otherwise. */
    public function testTheLatestIsTheNewerOfTheReceiptAndTheRefusal(): void
    {
        self::assertSucceeded($this->receipts->record(1, TriggerOutcome::Queued, null, 1, null, 5));
        self::assertSucceeded($this->receipts->record(2, TriggerOutcome::Queued, null, 1, null, 6));
        $this->db->exec("UPDATE runtime.trigger_receipts SET received_at = '2026-11-20 12:00:00'");
        self::assertSucceeded($this->receipts->recordRefusal(1, 'Newer.', TriggerRefusalCause::BadToken, new TriggerCaller()));
        self::assertSucceeded($this->receipts->recordRefusal(2, 'Older.', TriggerRefusalCause::BadToken, new TriggerCaller()));
        $this->db->exec("UPDATE runtime.trigger_refusals SET refused_at = CASE trigger_id WHEN 1 THEN '2026-11-20 13:00:00' ELSE '2026-11-20 11:00:00' END");

        $latest = self::assertSucceeded($this->receipts->latestByTrigger());

        self::assertSame('Newer.', $latest[1]->reason);
        self::assertSame(TriggerOutcome::Queued, $latest[2]->outcome);
    }

    public function testDeletingATriggerDeletesItsRefusal(): void
    {
        self::assertSucceeded($this->receipts->recordRefusal(1, 'No token.', TriggerRefusalCause::BadToken, new TriggerCaller()));
        self::assertSucceeded($this->receipts->recordRefusal(2, 'No token.', TriggerRefusalCause::BadToken, new TriggerCaller()));

        self::assertSucceeded($this->receipts->deleteForTrigger(1));

        self::assertSame([], self::assertSucceeded($this->receipts->listForTrigger(1)));
        self::assertSame([2], array_keys(self::assertSucceeded($this->receipts->latestByTrigger())));
    }

    public function testTheOutcomeColumnRefusesAValueOutsideTheFive(): void
    {
        self::assertFalse(@$this->db->exec("INSERT INTO runtime.trigger_receipts (trigger_id, received_at, outcome) VALUES (1, 'now', 'launched')"));
    }
}
