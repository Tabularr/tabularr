<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Extraction\EmbeddedText;

use App\Core\Logging\LoggerInterface;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionLauncher;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see EmbeddedTextExtractionLauncher} short of a spawn. The environment it forwards
 * is held by `DetachedLauncherEnvContractTest`, and a real spawn is covered by the browser
 * check recorded in the subtitle manager plan.
 */
final class EmbeddedTextExtractionLauncherTest extends TestCase
{
    public function testTheWorkerScriptItStartsExists(): void
    {
        $launcher = new EmbeddedTextExtractionLauncher(self::createStub(LoggerInterface::class), new \App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionQueue(new \App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore()));

        self::assertFileExists($launcher->scriptPath());
        self::assertSame('embedded-text-extract.php', basename($launcher->scriptPath()));
    }

    public function testTheWorkerScriptRunsTheExtractionRunner(): void
    {
        $launcher = new EmbeddedTextExtractionLauncher(self::createStub(LoggerInterface::class), new \App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionQueue(new \App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextStore()));

        self::assertStringContainsString('EmbeddedTextExtractionQueueRunner::class', (string) file_get_contents($launcher->scriptPath()));
    }
}
