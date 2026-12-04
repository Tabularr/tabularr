<?php

declare(strict_types=1);

namespace Tests\Support\Temp;

use App\Core\Process\CommandLine;
use PHPUnit\Framework\Attributes\After;

/** Creates real directory links and removes them before temporary directory cleanup. */
trait CreatesDirectoryLinks
{
    /** @var list<string> */
    private array $directoryLinks = [];

    /** @return iterable<string, array{string}> */
    public static function directoryLinkKinds(): iterable
    {
        yield 'symlink' => ['symlink'];
        yield 'Windows junction' => ['junction'];
    }

    protected function createDirectoryLink(string $kind, string $target, string $link): void
    {
        if ($kind === 'junction') {
            if (PHP_OS_FAMILY !== 'Windows') {
                self::markTestSkipped('Junctions require Windows.');
            }
            $command = implode(' ', array_map(
                static fn(string $argument): string => CommandLine::quoteFor($argument, true),
                ['cmd', '/c', 'mklink', '/J', str_replace('/', '\\', $link), str_replace('/', '\\', $target)],
            ));
            exec($command, $output, $code);
            if ($code !== 0) {
                self::markTestSkipped('Cannot create a junction here.');
            }
        } elseif (!@symlink($target, $link)) {
            self::markTestSkipped('Cannot create a directory symlink here.');
        }
        $this->directoryLinks[] = $link;
    }

    /**
     * Creates a Windows junction at $link to $target spelled through its volume name,
     * `\\?\Volume{...}\`, which `realpath()` leaves at the link's own path.
     */
    protected function createVolumeNameJunction(string $target, string $link): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Volume names and junctions are Windows.');
        }
        $target = str_replace('/', '\\', $target);
        $output = [];
        exec(CommandLine::quoteFor('mountvol', true) . ' ' . CommandLine::quoteFor(substr($target, 0, 2) . '\\', true) . ' /L', $output, $code);
        $volume = trim(implode('', $output));
        if ($code !== 0 || preg_match('/\A\\\\\\\\\?\\\\Volume\{[0-9a-f-]+\}\\\\\z/i', $volume) !== 1) {
            self::markTestSkipped('mountvol named no volume for ' . substr($target, 0, 2));
        }
        $this->createDirectoryLink('junction', $volume . substr($target, 3), $link);
    }

    /** Removes a link the code under test created or renamed with the links this test made. */
    protected function trackDirectoryLink(string $link): void
    {
        $this->directoryLinks[] = $link;
    }

    #[After(10)]
    protected function removeDirectoryLinks(): void
    {
        foreach (array_reverse($this->directoryLinks) as $link) {
            PHP_OS_FAMILY === 'Windows' ? @rmdir($link) : @unlink($link);
        }
        $this->directoryLinks = [];
    }
}
