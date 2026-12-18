<?php

declare(strict_types=1);

namespace Tests\Unit\Tools\Provisioning;

use App\Core\Process\ExternalTool;
use App\Tools\Provisioning\ExternalToolHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\PortableExecutable;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

final class ExternalToolHealthCheckBoundaryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAnAvailableFirstToolDoesNotHideLaterMissingToolsOrTheirConsequences(): void
    {
        $directory = $this->createTemporaryDirectory('tool-health-boundary');
        $paths = [];
        foreach (ExternalTool::cases() as $tool) {
            $paths[$tool->value] = $directory . '/missing-' . $tool->value;
        }
        $paths['ffmpeg'] = PortableExecutable::plant($directory, 'ffmpeg', PortableExecutable::SUBSYSTEM_CONSOLE);
        $availability = ToolAvailabilityFactory::configured($paths);

        $issues = (new ExternalToolHealthCheck($availability))->issues();

        self::assertSame(
            ['tool.ffprobe', 'tool.mediainfo', 'tool.mkvmerge', 'tool.mkvextract', 'tool.mkvpropedit', 'tool.dovi_tool', 'tool.tesseract', 'tool.sherpa-onnx-vad', 'tool.sherpa-onnx-offline-language-identification'],
            array_map(static fn($issue): string => $issue->key, $issues),
        );
        self::assertSame('FFprobe cannot run', $issues[0]->title);
        self::assertSame($availability->unavailableReason(ExternalTool::Ffprobe) . ' It is needed for this: ' . ExternalTool::Ffprobe->purpose(), $issues[0]->message);
    }
}
