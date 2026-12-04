<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\ProcessUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A stored process runs only when its pid runs with the same start mark. Another mark proves
 * it is gone, and a mark that cannot be read now, or was never stored, confirms nothing.
 */
final class ProcessIdentityTest extends TestCase
{
    /** @param ?bool $alive What the liveness probe answers. */
    #[DataProvider('cases')]
    public function testPresence(string $stored, ?bool $alive, ?string $readNow, ProcessPresence $expected): void
    {
        $presence = (new ProcessIdentity(4242, $stored))->presence(
            static fn(int $pid): ?bool => $alive,
            static fn(int $pid): ?string => $readNow,
        );

        self::assertSame($expected, $presence);
    }

    /** @return array<string, array{string, ?bool, ?string, ProcessPresence}> */
    public static function cases(): array
    {
        return [
            'same start'                       => ['boot:1', true, 'boot:1', ProcessPresence::Running],
            'another start on the pid'         => ['boot:1', true, 'boot:2', ProcessPresence::Gone],
            'another boot, same tick'          => ['a:100', true, 'b:100', ProcessPresence::Gone],
            'no process has the pid'           => ['boot:1', false, null, ProcessPresence::Gone],
            'mark unreadable now'              => ['boot:1', true, null, ProcessPresence::Unconfirmed],
            'no mark was stored'               => ['', true, 'boot:1', ProcessPresence::Unconfirmed],
            'liveness unknown, same start'     => ['boot:1', null, 'boot:1', ProcessPresence::Unconfirmed],
            'liveness unknown, another start'  => ['boot:1', null, 'boot:2', ProcessPresence::Gone],
        ];
    }

    public function testNoPidIsGoneAndThisProcessRuns(): void
    {
        self::assertSame(ProcessPresence::Gone, ProcessIdentity::none()->presence());
        self::assertFalse(ProcessIdentity::none()->isSet());
        self::assertSame(ProcessPresence::Running, ProcessIdentity::current()->presence());
    }

    /** PowerShell's FILETIME and kernel32's read the same mark. */
    public function testTheWindowsSubprocessReadingMatchesKernel32Text(): void
    {
        self::assertSame('windows:134401327017166628', ProcessUtils::startMarkFromFileTime("134401327017166628\r\n"));
        self::assertNull(ProcessUtils::startMarkFromFileTime(''));
        self::assertNull(ProcessUtils::startMarkFromFileTime("Get-Process : Cannot find a process\r\n"));
        self::assertNull(ProcessUtils::startMarkFromFileTime(null));
        if (PHP_OS_FAMILY === 'Windows') {
            $pid = (int) getmypid();
            self::assertNotNull(ProcessUtils::startMarkOf($pid));
            self::assertSame(ProcessUtils::startMarkOf($pid), ProcessUtils::startMarkByPowerShell($pid));
        }
    }

    /**
     * PowerShell is asked under a time limit, because a page asks it where PHP has no kernel32,
     * and on a loaded Windows guest a page that waited for PowerShell passed PHP's 30 seconds
     * and answered with a blank error page. A pid that runs no process reads no mark.
     */
    public function testPowerShellIsAskedForAStartUnderATimeLimit(): void
    {
        $reader = new class extends CommandOutputReader {
            /** @var list<array{string, float|null}> */
            public array $asked = [];

            public function read(CommandLine $command, array $emptyExitCodes = [], ?float $limitSeconds = null): Result
            {
                $this->asked[] = [implode(' ', $command->argv()), $limitSeconds];

                return Result::successWithString("134401327017166628\r\n");
            }
        };

        self::assertSame('windows:134401327017166628', ProcessUtils::startMarkByPowerShell(4242, $reader));
        self::assertSame(
            [['powershell.exe -NoProfile -NonInteractive -Command (Get-Process -Id 4242 -ErrorAction Stop).StartTime.ToFileTimeUtc()', (float) SettingsRegistry::PROCESS_START_READ_LIMIT_SECONDS]],
            $reader->asked,
        );
        if (PHP_OS_FAMILY === 'Windows') {
            self::assertNull(ProcessUtils::startMarkByPowerShell(0x7FFFFFF0));
        }
    }
}
