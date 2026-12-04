<?php

declare(strict_types=1);

namespace Tests\Unit\Realtime\Mercure;

use App\Realtime\Mercure\MercureEvents;
use PHPUnit\Framework\TestCase;

final class MercureEventsTest extends TestCase
{
    public function testConstantValuesMatchLegacyStrings(): void
    {
        $this->assertSame('task.progress', MercureEvents::TASK_PROGRESS);
        $this->assertSame('task.jobs.mutated', MercureEvents::TASK_JOBS_MUTATED);
        $this->assertSame('task.file.updated', MercureEvents::TASK_FILE_UPDATED);
        $this->assertSame('file.scanning', MercureEvents::FILE_SCANNING);
        $this->assertSame('file.status', MercureEvents::FILE_STATUS);
        $this->assertSame('mem.summary', MercureEvents::MEM_SUMMARY);
    }
}
