<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\DesktopOpenAction;
use App\Core\Process\DesktopOpener;
use PHPUnit\Framework\TestCase;
use Tests\Support\Process\RecordingDesktopSpawner;

/** A Mac hands every verb to `open`, because it has no `xdg-open` and no FileManager1. */
final class DesktopOpenerMacOsTest extends TestCase
{
    public function testEachVerbIsOneOpenCommand(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), platform: HostPlatform::MacOs);
        $path = '/Volumes/Media/Movies/Heat (1995)/Heat.mkv';

        self::assertSame([['open', $path]], $this->argvs($opener->commandsFor(DesktopOpenAction::Open, $path)));
        self::assertSame([['open', $path]], $this->argvs($opener->commandsFor(DesktopOpenAction::OpenWith, $path)));
        self::assertSame([['open', '-R', $path]], $this->argvs($opener->commandsFor(DesktopOpenAction::Reveal, $path)));
    }

    public function testLinuxKeepsXdgOpen(): void
    {
        $opener = new DesktopOpener(new RecordingDesktopSpawner(), platform: HostPlatform::Linux);

        self::assertSame('xdg-open', $opener->commandsFor(DesktopOpenAction::Open, '/media/x.mkv')[0]->program());
    }

    /**
     * @param list<CommandLine> $commands
     * @return list<list<string>>
     */
    private function argvs(array $commands): array
    {
        return array_map(static fn(CommandLine $command): array => $command->argv(), $commands);
    }
}
