<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\RowMutation;

use App\Realtime\Mercure\MercureEvent;
use App\Realtime\RowMutation\RowMutationEvent;
use PHPUnit\Framework\TestCase;

final class RowMutationEventTest extends TestCase
{
    // Single-row actions

    public function testReplaceShape(): void
    {
        $event = RowMutationEvent::replace(123, 'scan-abc');
        $this->assertInstanceOf(MercureEvent::class, $event);
        $this->assertSame('row.mutation', $event->eventType());

        $arr = $event->toArray();
        $this->assertSame(1, $arr['version']);
        $this->assertSame('row.mutation', $arr['event_type']);
        $this->assertSame('replace', $arr['action']);
        $this->assertSame(123, $arr['media_file_id']);
        $this->assertSame([], $arr['media_file_ids']);
        $this->assertNull($arr['old_media_file_id']);
        $this->assertSame('scan-abc', $arr['scan_job_id']);
        $this->assertArrayHasKey('timestamp', $arr);
    }

    public function testReplaceWithNullScanJobId(): void
    {
        $event = RowMutationEvent::replace(1);
        $this->assertNull($event->toArray()['scan_job_id']);
    }

    public function testInsertShape(): void
    {
        $event = RowMutationEvent::insert(456);
        $arr = $event->toArray();

        $this->assertSame('insert', $arr['action']);
        $this->assertSame(456, $arr['media_file_id']);
        $this->assertSame([], $arr['media_file_ids']);
        $this->assertNull($arr['old_media_file_id']);
    }

    public function testRemoveShape(): void
    {
        $event = RowMutationEvent::remove(789, 'scan-xyz');
        $arr = $event->toArray();

        $this->assertSame('remove', $arr['action']);
        $this->assertSame(789, $arr['media_file_id']);
        $this->assertSame([], $arr['media_file_ids']);
        $this->assertNull($arr['old_media_file_id']);
    }

    public function testARunAndTheFoldersOfAMoveGoWithTheEvent(): void
    {
        $event = RowMutationEvent::addRemove(20, 10)->ofRun(41, '/m/Show', '/m2/Show')->toArray();

        $this->assertSame([41, '/m/Show', '/m2/Show', 20, 10], [$event['task_job_id'], $event['left_folder'], $event['new_folder'], $event['media_file_id'], $event['old_media_file_id']]);
    }

    /** A library scan has no run to wait for, and JSON holds no text that is not UTF-8. */
    public function testAMissingRunAndAnUnreadableFolderAreLeftOut(): void
    {
        $event = RowMutationEvent::remove(10, 'scan-abc')->ofRun(0, "/m/\xE9t\xE9", '')->toArray();

        $this->assertSame([null, null, null, 'scan-abc'], [$event['task_job_id'], $event['left_folder'], $event['new_folder'], $event['scan_job_id']]);
    }

    // AddRemove

    public function testAddRemoveShape(): void
    {
        $event = RowMutationEvent::addRemove(200, 100);
        $arr = $event->toArray();

        $this->assertSame('add_remove', $arr['action']);
        $this->assertSame(200, $arr['media_file_id']);
        $this->assertSame([], $arr['media_file_ids']);
        $this->assertSame(100, $arr['old_media_file_id']);
        $this->assertNull($arr['scan_job_id']);
    }

    // Batch actions

    public function testInsertManyShape(): void
    {
        $event = RowMutationEvent::insertMany([10, 20, 30], 'scan-batch');
        $arr = $event->toArray();

        $this->assertSame('insert_many', $arr['action']);
        $this->assertSame(0, $arr['media_file_id']);
        $this->assertSame([10, 20, 30], $arr['media_file_ids']);
        $this->assertNull($arr['old_media_file_id']);
        $this->assertSame('scan-batch', $arr['scan_job_id']);
    }

    public function testReplaceManyShape(): void
    {
        $arr = RowMutationEvent::replaceMany([3 => 7, 5 => 9], 'scan-batch')->toArray();

        $this->assertSame(['replace_many', 0, [7, 9], null, 'scan-batch'], [$arr['action'], $arr['media_file_id'], $arr['media_file_ids'], $arr['old_media_file_id'], $arr['scan_job_id']]);
    }

    public function testInsertManyEmptyArray(): void
    {
        $event = RowMutationEvent::insertMany([]);
        $arr = $event->toArray();

        $this->assertSame([], $arr['media_file_ids']);
        $this->assertSame(0, $arr['media_file_id']);
    }

    public function testAddRemoveManyShape(): void
    {
        $event = RowMutationEvent::addRemoveMany([201, 202], 100);
        $arr = $event->toArray();

        $this->assertSame('add_remove_many', $arr['action']);
        $this->assertSame(0, $arr['media_file_id']);
        $this->assertSame([201, 202], $arr['media_file_ids']);
        $this->assertSame(100, $arr['old_media_file_id']);
        $this->assertNull($arr['scan_job_id']);
    }

    public function testAddRemoveManySingleNewId(): void
    {
        $event = RowMutationEvent::addRemoveMany([42], 10);
        $arr = $event->toArray();

        $this->assertSame('add_remove_many', $arr['action']);
        $this->assertSame([42], $arr['media_file_ids']);
        $this->assertSame(10, $arr['old_media_file_id']);
    }
    /**
     * THE ID LIST HAS TO SERIALIZE AS A JSON ARRAY, WHICH MEANS ITS KEYS MUST BE A LIST.
     *
     * Callers build these lists by filtering (`array_filter()` on a set of scan results
     * keeps the original keys), and a PHP array with gaps in its keys is encoded by
     * `json_encode()` as an OBJECT. `{"1":7,"3":9}` where the browser's row handler
     * iterates an array. The `array_values()` is the whole of that guarantee, and
     * nothing downstream repeats it.
     *
     * Kills `RowMutationEvent.php:68:UnwrapArrayValues` and `:83:UnwrapArrayValues`.
     */
    public function testGappyIdArraysAreRepackedIntoJsonArrays(): void
    {
        $gappy = array_filter([1 => 7, 2 => 0, 3 => 9]);

        $insert = RowMutationEvent::insertMany($gappy)->toArray();
        self::assertSame([7, 9], $insert['media_file_ids']);
        self::assertStringContainsString('[7,9]', (string) json_encode($insert));

        $addRemove = RowMutationEvent::addRemoveMany($gappy, 4)->toArray();
        self::assertSame([7, 9], $addRemove['media_file_ids']);
        self::assertStringContainsString('[7,9]', (string) json_encode($addRemove));
    }

}
