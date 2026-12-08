<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\RefusedShareScans;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RefusedShareScanDuty;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\ProbeGuardFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A folder a scan refused while its share was marked is scanned once the share answers again,
 * and not while the share stays silent.
 */
#[CoversClass(RefusedShareScanDuty::class)]
final class RefusedShareScanDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private RefusedShareScans $refused;

    protected function setUp(): void
    {
        $this->refused = new RefusedShareScans($this->createTemporaryDirectory('refused-share-duty') . '/' . RefusedShareScans::DIRECTORY);
    }

    public function testAShareThatAnswersAgainGetsOneScanOfEveryFolderItIsOwed(): void
    {
        $base = $this->createTemporaryDirectory('refused-share-back');
        mkdir($base . '/Series');
        mkdir($base . '/Movies');
        $this->refused->owe($base, $base . '/Series');
        $this->refused->owe($base, $base . '/Movies');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')
            ->with(['task_key' => (new TaskRegistry())->scanKeyFor('scan'), 'target_paths' => [$base . '/Series', $base . '/Movies'], 'trigger_source' => 'auto', 'scan_gates' => 'scan'])
            ->willReturn(Result::successWithArray(['job_id' => 9]));
        $logger = new SpyLogger();
        $duty = $this->duty($handler, ProbeGuardFactory::probesEverything(), $logger);

        self::assertSame('refused-share-scans', $duty->name());
        self::assertFalse($duty->tick()->isNoOp());
        self::assertSame([], $this->refused->all(), 'the queued scan settles what the share was owed');
        self::assertStringContainsString('is answering again, so Tabularr queued a scan of the folders', implode(' ', $logger->messagesAt(\App\Core\Models\LogLevel::Info)));
        self::assertSame(30, $duty->secondsUntilNextTick());
    }

    /** A share whose mark still holds is not asked, and keeps what it is owed. */
    public function testAShareStillMarkedIsNotAskedAndKeepsItsScan(): void
    {
        $this->refused->owe('//nas/media', '//nas/media/Films');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty($handler, ProbeGuardFactory::skipping('//nas/media/Films'))->tick()->isNoOp());
        self::assertSame(['//nas/media' => ['//nas/media/Films']], $this->refused->all());
    }

    /** A share whose mark ended but which still gives no answer keeps what it is owed. */
    public function testAShareThatStillDoesNotAnswerKeepsItsScan(): void
    {
        $this->refused->owe('//nas/media', '//nas/media/Films');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        self::assertTrue($this->duty($handler, ProbeGuardFactory::silentShare('//nas/media'))->tick()->isNoOp());
        self::assertSame(['//nas/media' => ['//nas/media/Films']], $this->refused->all());
    }

    private function duty(TaskHandler $handler, UnreachableRootGuard $guard, ?SpyLogger $logger = null): RefusedShareScanDuty
    {
        return new RefusedShareScanDuty(
            $this->refused,
            $guard,
            $handler,
            new TaskRegistry(),
            new SettableMonotonicClock(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            $logger ?? new SpyLogger(),
        );
    }
}
