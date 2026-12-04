<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Process\ToolAvailability;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskToolPreflight;
use App\Tasks\System\RereadMediaInfoSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\PortableExecutable;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolAvailabilityFactory;

/** The one tool refusal the app, the API and `bin/run.php` all ask before a job exists. */
final class TaskToolPreflightTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAMissingDeclaredToolRefusesWithTheReasonAndTheFix(): void
    {
        $path = $this->createTemporaryDirectory('tool-preflight') . '/missing-mediainfo';
        $preflight = new TaskToolPreflight(ToolAvailabilityFactory::configured(['mediainfo' => $path]));

        self::assertSame(
            'Re-read MediaInfo cannot run: No executable exists at the path configured for MediaInfo ('
                . $path . '). ' . ToolAvailability::FIX_HINT,
            $preflight->refusal($this->updateMediaInfo()),
        );
    }

    public function testAnAvailableDeclaredToolLetsTheTaskRun(): void
    {
        $path = PortableExecutable::plant(
            $this->createTemporaryDirectory('tool-preflight'),
            'mediainfo',
            PortableExecutable::SUBSYSTEM_CONSOLE,
        );
        $preflight = new TaskToolPreflight(ToolAvailabilityFactory::configured(['mediainfo' => $path]));

        self::assertNull($preflight->refusal($this->updateMediaInfo()));
    }

    public function testATaskThatDeclaresNoToolIsNeverRefused(): void
    {
        $path = $this->createTemporaryDirectory('tool-preflight') . '/missing-mediainfo';
        $preflight = new TaskToolPreflight(ToolAvailabilityFactory::configured(['mediainfo' => $path]));
        $scan = (new TaskRegistry())->forScanPreset('scan');
        self::assertNotNull($scan);

        self::assertNull($preflight->refusal($scan));
    }

    private function updateMediaInfo(): TaskDefinition
    {
        $definition = (new TaskRegistry())->forClass(RereadMediaInfoSystemTask::class);
        self::assertNotNull($definition);

        return $definition;
    }
}
