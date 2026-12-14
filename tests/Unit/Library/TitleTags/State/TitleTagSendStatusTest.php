<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\State;

use App\Core\Models\ResultSubtype;
use App\Library\TitleTags\State\TitleTagSendStatus;
use Tests\Support\TitleTagStorageTest;

/**
 * The reads of the sends each link owes, over the production schema. The fixture's link 1 owes
 * an add on title 10, so every read here has one send to report, and a read the database refuses
 * is a database failure, never an empty answer, because an empty answer would tell a page and
 * Sync Title Tags that nothing waits to be sent.
 */
final class TitleTagSendStatusTest extends TitleTagStorageTest
{
    private TitleTagSendStatus $status;

    protected function setUp(): void
    {
        parent::setUp();
        $this->status = new TitleTagSendStatus($this->main, $this->logger, $this->factory);
    }

    /** Each read reports the send link 1 owes on title 10. */
    public function testEachReadReportsTheSendALinkOwes(): void
    {
        self::assertSame(1, self::assertSucceeded($this->status->pendingForMapping(1)));
        self::assertSame(
            [['mapping_id' => 1, 'operation' => 'add', 'state' => 'waiting', 'reason' => '']],
            self::assertSucceeded($this->status->sendsForTitle(10)),
        );
        self::assertSame(1, self::assertSucceeded($this->status->statusByMapping())[1]['pending'] ?? null);
        self::assertSame([], self::assertSucceeded($this->status->statusByMapping([99])), 'a connection with no link owes nothing');
    }

    /** @return array<string, array{string, \Closure(TitleTagSendStatus): \App\Core\Models\Result<mixed>}> */
    public static function reads(): array
    {
        return [
            'a link\'s pending sends' => ['SELECT COUNT(*) FROM tag_mapping_titles WHERE mapping_id', static fn(TitleTagSendStatus $status) => $status->pendingForMapping(1)],
            'a title\'s sends' => ['SELECT mapping_id, send_operation', static fn(TitleTagSendStatus $status) => $status->sendsForTitle(10)],
            'every link\'s sends' => ['SELECT p.mapping_id', static fn(TitleTagSendStatus $status) => $status->statusByMapping()],
        ];
    }

    /** @param \Closure(TitleTagSendStatus): \App\Core\Models\Result<mixed> $read */
    #[\PHPUnit\Framework\Attributes\DataProvider('reads')]
    public function testARefusedReadIsADatabaseFailureAndNotNothingOwed(string $statement, \Closure $read): void
    {
        $this->db->refuseStatement($statement);

        $result = $read($this->status);

        self::assertSame([true, ResultSubtype::DatabaseFailure], [$result->isFailure(), $result->getSubtype()], $result->getMessage());
    }
}
