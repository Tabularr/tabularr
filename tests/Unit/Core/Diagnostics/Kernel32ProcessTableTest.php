<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Diagnostics;

use App\Core\Diagnostics\Kernel32ProcessTable;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;

/**
 * Reading the PHP processes through kernel32 and ntdll, which only a Windows host can do, so the
 * cases that read run there and the others say what every other host gets.
 */
final class Kernel32ProcessTableTest extends TestCase
{
    public function testAnotherPlatformIsNotAsked(): void
    {
        self::assertNull((new Kernel32ProcessTable(HostPlatform::Linux))->phpProcesses(1, 'php.exe'));
    }

    public function testAnotherPlatformReadsNoPrivateMemoryOfItsOwn(): void
    {
        self::assertNull((new Kernel32ProcessTable(HostPlatform::Linux))->ownPrivateBytes());
    }

    /**
     * This process's private memory holds at least its PHP heap, and grows by what it allocates
     * outside PHP's reach as well as inside it, here a string of 32 MB.
     */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testReadsThisProcesssOwnPrivateMemory(): void
    {
        $table = new Kernel32ProcessTable(HostPlatform::Windows);
        $before = $table->ownPrivateBytes();
        self::assertNotNull($before, 'FFI could not reach kernel32.');
        self::assertGreaterThanOrEqual(memory_get_usage(true), $before);

        $held = str_repeat('x', 32 * 1048576);
        $after = (int) $table->ownPrivateBytes();
        self::assertGreaterThan($before + 24 * 1048576, $after);
        self::assertSame(32 * 1048576, strlen($held));
    }

    /** This test's own process is a PHP interpreter, so it is listed with its memory and its command line. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testListsThisProcessWithItsMemoryAndCommandLine(): void
    {
        $selfPid = getmypid();
        self::assertIsInt($selfPid);

        $rows = (new Kernel32ProcessTable(HostPlatform::Windows))->phpProcesses($selfPid, basename(PHP_BINARY));

        self::assertNotNull($rows, 'FFI could not reach kernel32 or ntdll.');
        $own = array_values(array_filter($rows, static fn(array $row): bool => $row['ProcessId'] === $selfPid));
        self::assertCount(1, $own);
        self::assertGreaterThan(1024 * 1024, $own[0]['WorkingSetSize']);
        self::assertStringContainsStringIgnoringCase('php', $own[0]['Name']);
        self::assertStringContainsString('phpunit', (string) $own[0]['CommandLine']);
    }

    /** Every row is a PHP process or the measuring one, as the CIM query's filter keeps. */
    #[RequiresOperatingSystemFamily('Windows')]
    public function testListsOnlyPhpProcessesAndTheMeasuringOne(): void
    {
        $rows = (new Kernel32ProcessTable(HostPlatform::Windows))->phpProcesses(4, '');

        self::assertNotNull($rows);
        foreach ($rows as $row) {
            self::assertTrue(
                $row['ProcessId'] === 4 || str_contains(strtolower($row['Name']), 'php'),
                $row['Name'] . ' is neither a PHP process nor the measuring one.',
            );
        }
    }
}
