<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandDeadline;
use App\Core\Process\CommandRunner;
use App\Core\Utils\MonotonicClock;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/** The redirect cleanup budget expires on its injected clock without waiting for real time. */
final class CommandRunnerMonotonicReleaseTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHeldRedirectNamesStopWaitingAtTheMonotonicDeadline(): void
    {
        require_once __DIR__ . '/../../../Support/Clock/redirect-release.php';
        $clock = $this->createMock(MonotonicClock::class);
        $clock->expects(self::exactly(2))->method('now')->willReturnOnConsecutiveCalls(1_000.0, 2_000.0);
        $logger = new SpyLogger();
        $runner = new CommandRunner(
            $clock,
            $logger,
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under(sys_get_temp_dir()),
            self::createStub(CommandDeadline::class),
        );
        (new ReflectionMethod($runner, 'awaitRedirectRelease'))->invoke(
            $runner,
            sys_get_temp_dir() . '/stdout.log',
            sys_get_temp_dir() . '/stderr.log',
        );
        self::assertCount(1, $logger->entries);
        self::assertIsString($logger->entries[0]['message']);
        self::assertStringContainsString('Redirect files still held after', $logger->entries[0]['message']);
    }
}
