<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Library\Scanner\NullRowUpdatePublisher;
use App\Library\Scanner\RowUpdatePublisher;
use PHPUnit\Framework\TestCase;

final class NullRowUpdatePublisherTest extends TestCase
{
    private NullRowUpdatePublisher $publisher;

    protected function setUp(): void
    {
        $this->publisher = new NullRowUpdatePublisher();
    }

    public function testImplementsInterface(): void
    {
        self::assertInstanceOf(RowUpdatePublisher::class, $this->publisher);
    }

    public function testPublishFileScanningIsNoOp(): void
    {
        $this->expectNotToPerformAssertions();
        // Should not throw
        $this->publisher->publishFileScanning(1);
        $this->publisher->publishFileScanning(0);
        $this->publisher->publishFileScanning(-1);
    }

    public function testPublishFileUpdatedIsNoOp(): void
    {
        $this->expectNotToPerformAssertions();
        $this->publisher->publishFileUpdated(42);
    }

    public function testPublishFileInsertedIsNoOp(): void
    {
        $this->expectNotToPerformAssertions();
        $this->publisher->publishFileInserted(100);
    }

    public function testPublishFilesInsertedIsNoOp(): void
    {
        $this->expectNotToPerformAssertions();
        $this->publisher->publishFilesInserted([100, 101]);
    }

    public function testPublishFileRemovedIsNoOp(): void
    {
        $this->expectNotToPerformAssertions();
        $this->publisher->publishFileRemoved(200);
    }

    public function testQueueStatusIsNoOp(): void
    {
        $this->expectNotToPerformAssertions();
        $this->publisher->queueStatus(1, 'skipped');
        $this->publisher->queueStatus(2, 'completed');
    }

    public function testFlushIsNoOp(): void
    {
        $this->expectNotToPerformAssertions();
        $this->publisher->flush();
    }
}
