<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Notices;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Notices\Notice;
use App\Core\Notices\NoticeKind;
use App\Core\Notices\NoticeRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Every method of the notices store against the real `notices` table, and the prefix that
 * keeps one kind's rows out of another kind's reads.
 */
final class NoticeRepositoryTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec(CurrentSchema::noticesDdl());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAnEmptyTableReturnsNoNotices(): void
    {
        $all = $this->repository()->all(NoticeKind::Health);

        self::assertTrue($all->isSuccess());
        self::assertSame([], $all->getValue());
    }

    public function testDismissStoresTheKeyUnderItsPrefixAndReadsItBackWithout(): void
    {
        $repository = $this->repository();

        self::assertSame(1, self::assertSucceeded($repository->dismiss(NoticeKind::Health, 'task.failures', '42')));

        self::assertSame('health.task.failures', $this->db->querySingle('SELECT notice_key FROM notices'));
        $notice = $this->only($repository, NoticeKind::Health);
        self::assertSame(NoticeKind::Health, $notice->kind);
        self::assertSame('task.failures', $notice->key);
        self::assertSame('42', $notice->fingerprint);
        self::assertNull($notice->raisedAt);
        self::assertNull($notice->payloadJson);
        self::assertNotNull($notice->dismissedAt);
    }

    public function testDismissReplacesTheFingerprintOnTheSameKey(): void
    {
        $repository = $this->repository();
        self::assertSucceeded($repository->dismiss(NoticeKind::Health, 'task.failures', '42'));
        self::assertSucceeded($repository->dismiss(NoticeKind::Health, 'task.failures', '101'));

        self::assertSame('101', $this->only($repository, NoticeKind::Health)->fingerprint);
    }

    public function testDismissingARaisedNoticeKeepsItsPayloadAndRaisedStamp(): void
    {
        $repository = $this->repository();
        self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'tvmaze_ids', '[3,7]'));
        $raisedAt = $this->only($repository, NoticeKind::Refresh)->raisedAt;

        self::assertSucceeded($repository->dismiss(NoticeKind::Refresh, 'tvmaze_ids'));

        $notice = $this->only($repository, NoticeKind::Refresh);
        self::assertSame('[3,7]', $notice->payloadJson);
        self::assertSame($raisedAt, $notice->raisedAt);
        self::assertNotNull($notice->dismissedAt);
    }

    public function testRaiseRecordsThePayloadAndStampOnce(): void
    {
        $repository = $this->repository();

        self::assertSame(1, self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'tvmaze_ids', '[3]')));
        self::assertSame(0, self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'tvmaze_ids', '[9]')));

        $notice = $this->only($repository, NoticeKind::Refresh);
        self::assertSame('tvmaze_ids', $notice->key);
        self::assertSame('[3]', $notice->payloadJson);
        self::assertSame('', $notice->fingerprint);
        self::assertNotNull($notice->raisedAt);
        self::assertNull($notice->dismissedAt);
    }

    public function testRaiseWithoutAPayloadStoresNull(): void
    {
        $repository = $this->repository();
        self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'names'));

        self::assertNull($this->only($repository, NoticeKind::Refresh)->payloadJson);
    }

    public function testRaiseDoesNotBringBackADismissedNotice(): void
    {
        $repository = $this->repository();
        self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'tvmaze_ids'));
        self::assertSucceeded($repository->dismiss(NoticeKind::Refresh, 'tvmaze_ids'));

        self::assertSame(0, self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'tvmaze_ids')));
        self::assertNotNull($this->only($repository, NoticeKind::Refresh)->dismissedAt);
    }

    public function testUpdatePayloadReplacesThePayloadAndKeepsTheStamps(): void
    {
        $repository = $this->repository();
        self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'tvmaze_ids', '[1,2]'));
        $raisedAt = $this->only($repository, NoticeKind::Refresh)->raisedAt;

        self::assertSame(1, self::assertSucceeded($repository->updatePayload(NoticeKind::Refresh, 'tvmaze_ids', '[2]')));

        $notice = $this->only($repository, NoticeKind::Refresh);
        self::assertSame('[2]', $notice->payloadJson);
        self::assertSame($raisedAt, $notice->raisedAt);
        self::assertNull($notice->dismissedAt);
    }

    public function testUpdatePayloadOfAnAbsentKeyWritesNothing(): void
    {
        $repository = $this->repository();

        self::assertSame(0, self::assertSucceeded($repository->updatePayload(NoticeKind::Refresh, 'tvmaze_ids', '[2]')));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM notices'));
    }

    public function testResolveRemovesOneKeyOfOneKind(): void
    {
        $repository = $this->repository();
        self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'tvmaze_ids'));
        self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'names'));
        self::assertSucceeded($repository->dismiss(NoticeKind::Help, 'tvmaze_ids', '1'));

        self::assertSame(1, self::assertSucceeded($repository->resolve(NoticeKind::Refresh, 'tvmaze_ids')));
        self::assertSame(0, self::assertSucceeded($repository->resolve(NoticeKind::Refresh, 'tvmaze_ids')));

        self::assertSame(['names'], array_keys(self::assertSucceeded($repository->all(NoticeKind::Refresh))));
        self::assertSame(['tvmaze_ids'], array_keys(self::assertSucceeded($repository->all(NoticeKind::Help))));
    }

    public function testResetRemovesEveryRowOfOneKindAndNoOther(): void
    {
        $repository = $this->repository();
        self::assertSucceeded($repository->dismiss(NoticeKind::Help, 'libraries.scan_kinds', '1'));
        self::assertSucceeded($repository->dismiss(NoticeKind::Help, 'status.health', '2'));
        self::assertSucceeded($repository->dismiss(NoticeKind::Health, 'task.failures', '42'));
        self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'tvmaze_ids'));

        self::assertSame(2, self::assertSucceeded($repository->reset(NoticeKind::Help)));

        self::assertSame([], self::assertSucceeded($repository->all(NoticeKind::Help)));
        self::assertSame(['task.failures'], array_keys(self::assertSucceeded($repository->all(NoticeKind::Health))));
        self::assertSame(['tvmaze_ids'], array_keys(self::assertSucceeded($repository->all(NoticeKind::Refresh))));
    }

    public function testAllReturnsOnlyTheKindAskedFor(): void
    {
        $repository = $this->repository();
        self::assertSucceeded($repository->dismiss(NoticeKind::Health, 'task.failures', '42'));
        self::assertSucceeded($repository->dismiss(NoticeKind::Help, 'task.failures', 'v2'));
        self::assertSucceeded($repository->raise(NoticeKind::Refresh, 'task.failures'));
        // A key that only shares the prefix's letters belongs to no kind.
        $this->db->exec("INSERT INTO notices (notice_key) VALUES ('healthy'), ('helper.tip')");

        foreach ([[NoticeKind::Health, '42'], [NoticeKind::Help, 'v2'], [NoticeKind::Refresh, '']] as [$kind, $fingerprint]) {
            $notice = $this->only($repository, $kind);
            self::assertSame($kind, $notice->kind);
            self::assertSame('task.failures', $notice->key);
            self::assertSame($fingerprint, $notice->fingerprint);
        }
    }

    public function testAMissingTableIsADatabaseFailure(): void
    {
        $this->db->exec('DROP TABLE notices');

        $all = $this->repository()->all(NoticeKind::Health);

        self::assertTrue($all->isDatabaseFailure(), $all->getMessage());
    }

    private function only(NoticeRepository $repository, NoticeKind $kind): Notice
    {
        $notices = self::assertSucceeded($repository->all($kind));
        self::assertCount(1, $notices);

        return array_values($notices)[0];
    }

    private function repository(): NoticeRepository
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);

        return new NoticeRepository(
            $mainDatabase,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );
    }
}
