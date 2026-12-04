<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\MacMountListing;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `/sbin/mount` on a Mac, and nothing anywhere else. */
final class MacMountListingTest extends TestCase
{
    public function testAMacAsksMountWithNoArgumentsAndAnswersItsOutput(): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::once())
            ->method('runWithTimeout')
            ->with(self::callback(static fn(CommandLine $command): bool => $command->argv() === ['/sbin/mount']), 10)
            ->willReturn(Result::success());
        $runner->method('stdout')->willReturn("/dev/disk3s1s1 on / (apfs, local)\n");
        $runner->expects(self::once())->method('clearOutput');

        self::assertSame("/dev/disk3s1s1 on / (apfs, local)\n", ($this->listing($runner, HostPlatform::MacOs))());
    }

    /** A failed run gives no table, and the table then reads as having no mounts. */
    public function testAFailedRunAnswersNothing(): void
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('runWithTimeout')->willReturn(Result::commandFailure('mount timed out'));
        $runner->method('stdout')->willReturn('half a listing');

        self::assertSame('', ($this->listing($runner, HostPlatform::MacOs))());
    }

    /** @return iterable<string, array{HostPlatform}> */
    public static function otherHosts(): iterable
    {
        yield 'Linux' => [HostPlatform::Linux];
        yield 'Windows' => [HostPlatform::Windows];
        yield 'another family' => [HostPlatform::Other];
    }

    #[DataProvider('otherHosts')]
    public function testAnotherHostRunsNothing(HostPlatform $platform): void
    {
        $runner = $this->createMock(CommandRunner::class);
        $runner->expects(self::never())->method('runWithTimeout');

        self::assertSame('', ($this->listing($runner, $platform))());
    }

    private function listing(CommandRunner $runner, HostPlatform $platform): MacMountListing
    {
        return new MacMountListing($runner, new ResultHandler(self::createStub(LoggerInterface::class)), $platform);
    }
}
