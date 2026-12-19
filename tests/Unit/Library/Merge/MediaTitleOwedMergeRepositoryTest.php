<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use Tests\Support\LibraryMutationDatabaseTest;

/** The owed merges a delete of provider data writes, and the generation a settle must match. */
final class MediaTitleOwedMergeRepositoryTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-11-13 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1, 2] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/tv/{$id}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    public function testASettleRepaysOnlyTheGenerationItRead(): void
    {
        $owed = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        self::assertTrue($owed->owe([1, 2, 0])->isSuccess());
        $read = $owed->owed(10)->getValue();
        self::assertSame([1 => 1, 2 => 1], $read);

        self::assertTrue($owed->owe([2])->isSuccess());
        self::assertTrue($owed->settle($read)->isSuccess());

        self::assertSame([2 => 2], $owed->owed(10)->getValue(), 'Title 2 was deleted again while its merge ran, so it stays owed.');
    }
}
