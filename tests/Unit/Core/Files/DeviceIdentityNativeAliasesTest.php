<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\DeviceIdentity;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandLine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins device identity through native directory aliases backed by temporary directories. */
final class DeviceIdentityNativeAliasesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testSubstAliasAndItsBackingDirectoryAreOneDevice(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Subst aliases require Windows.');
        }
        $root = $this->createTemporaryDirectory('subst-device');
        mkdir($root . '/source');
        mkdir($root . '/target');
        file_put_contents($root . '/source/movie', 'original');
        $letter = '';
        $aliases = $this->command(['subst']);
        foreach (['Q', 'R', 'S', 'U', 'V', 'W', 'X'] as $candidate) {
            if (!file_exists($candidate . ':/') && !str_contains($aliases, $candidate . ':')) {
                $letter = $candidate;
                break;
            }
        }
        if ($letter === '') {
            self::fail('No unused drive letter for the temporary subst alias.');
        }
        $this->command(['subst', $letter . ':', str_replace('/', '\\', $root)]);
        try {
            $identity = new DeviceIdentity(self::createStub(LoggerInterface::class), FileTransferFactory::inheritedPermissions());
            self::assertTrue($identity->sameDevice($root . '/source/movie', $letter . ':/target'));
        } finally {
            $this->command(['subst', $letter . ':', '/D']);
        }
    }

    #[DataProvider('directoryAliases')]
    public function testDirectoryAliasesResolveToTheBackingDevice(string $kind): void
    {
        $root = $this->createTemporaryDirectory('native-device-alias');
        mkdir($root . '/source');
        mkdir($root . '/target');
        file_put_contents($root . '/source/movie', 'original');
        $alias = $root . '/alias';
        if ($kind === 'junction') {
            if (PHP_OS_FAMILY !== 'Windows') {
                self::markTestSkipped('Junctions require Windows.');
            }
            $this->command(['cmd', '/c', 'mklink', '/J', str_replace('/', '\\', $alias), str_replace('/', '\\', $root . '/target')]);
        } elseif (!symlink($root . '/target', $alias)) {
            self::fail('Cannot create the temporary directory symlink.');
        }
        try {
            $identity = new DeviceIdentity(self::createStub(LoggerInterface::class), FileTransferFactory::inheritedPermissions());
            self::assertTrue($identity->sameDevice($root . '/source/movie', $alias));
        } finally {
            PHP_OS_FAMILY === 'Windows' ? rmdir($alias) : unlink($alias);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function directoryAliases(): iterable
    {
        yield 'junction' => ['junction'];
        yield 'symlink' => ['symlink'];
    }

    /**
     * Runs an alias command and closes its pipes before temporary directory cleanup.
     * @param list<string> $command
     */
    private function command(array $command): string
    {
        $rendered = implode(' ', array_map(static fn(string $argument): string => CommandLine::quoteFor($argument, true), $command));
        $process = proc_open($rendered, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if ($process === false) {
            self::fail('Cannot start the temporary alias command.');
        }
        $output = '';
        foreach ($pipes as $pipe) {
            $output .= stream_get_contents($pipe);
            fclose($pipe);
        }
        if (proc_close($process) !== 0) {
            self::fail('Cannot run the temporary alias command: ' . $output);
        }
        return $output;
    }
}
