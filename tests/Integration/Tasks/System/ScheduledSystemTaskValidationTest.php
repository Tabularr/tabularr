<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\System;

use App\Core\Models\ReaderMessage;
use App\Scheduling\ScheduledTaskLauncher;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskOptionRequirements;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\CleanUpAfterUpgradesSystemTask;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * Every system task a person's schedule may run passes the worker's first step, validate(),
 * with what a schedule gives it: the task's defaults and no option a dialog would give, once
 * with no target path and once with the path of one library.
 *
 * A schedule cannot answer a dialog, so a task that needs one fails here, as Clean Up After
 * Media Manager Upgrades does without the upgrade a webhook reports, and its answer must refuse
 * a schedule. The worker builds the context the same way, in TaskWorkerService.
 */
final class ScheduledSystemTaskValidationTest extends ControllerDatabaseTest
{
    /**
     * One media server and TMDB are connected, because Save Watch History asks for a media server
     * and Fetch Other Orders for TMDB or TVDB, and a missing connection is something a person adds
     * rather than a dialog a schedule cannot answer.
     */
    #[\Override]
    protected function definitionOverrides(): array
    {
        return [\App\Connections\Registry\ConnectionRegistry::class => \Tests\Support\StubConnectionRegistry::withTypes('plex', 'themoviedb')];
    }

    public function testEverySystemTaskAScheduleMayRunPassesValidationWithNoTargetAndWithOneLibrary(): void
    {
        $registry = $this->service(TaskRegistry::class);
        $checked = [];
        $refused = [];
        foreach ($registry->all() as $definition) {
            if (!$definition->isSystemTask() || $definition->scheduleRefusal() !== null) {
                continue;
            }
            self::assertNull(TaskOptionRequirements::refusal($definition, []), $definition->getLabel() . ' needs an option set before it runs.');
            // A scan schedule with no path covers every library, because the launcher resolves
            // the active library paths for it, so its no-target run names the one library here.
            $noTarget = $registry->isScanFamily($definition->getKey()) ? [$this->libraryPath] : [];
            foreach (['with no target' => $noTarget, 'with one library' => [$this->libraryPath]] as $case => $targets) {
                $result = $this->validate($definition, $targets);
                if ($result !== null) {
                    $refused[] = $definition->getLabel() . ' ' . $case . ': ' . $result;
                }
            }
            $checked[] = $definition->getLabel();
        }

        self::assertSame([], $refused);
        self::assertContains('Read Detailed MediaInfo', $checked);
        self::assertCount(29, $checked, 'Every system task that answers Yes is checked: ' . implode(', ', $checked));
    }

    public function testCleanUpAfterMediaManagerUpgradesCannotRunWithoutTheUpgradeAWebhookReports(): void
    {
        $definition = $this->service(TaskRegistry::class)->get($this->service(TaskRegistry::class)->keyFor(CleanUpAfterUpgradesSystemTask::class));
        self::assertNotNull($definition);

        self::assertSame('Nothing was cleaned up, because the run names no upgrade. Sonarr or Radarr names the replaced files and the new file when it upgrades one.', $this->validate($definition, [$this->libraryPath]));
        self::assertNotNull($definition->scheduleRefusal());
    }

    /**
     * The reason validate() refuses the run, or null when it passes.
     *
     * @param list<string> $targets
     */
    private function validate(TaskDefinition $definition, array $targets): ?string
    {
        $class = $definition->getClassName();
        self::assertTrue(class_exists($class), $class . ' is not a class.');
        $task = $this->service($class);
        self::assertInstanceOf(ExecutableTask::class, $task);
        $options = $definition->getDefaultOptions();
        if ($targets !== []) {
            $options['target_paths'] = $targets;
        }
        /** @var array<string, mixed> $options */
        $result = $task->validate(new TaskExecutionContext(1, $definition->getKey(), $options, $targets, null, [], ScheduledTaskLauncher::TRIGGER_SCHEDULE));

        return $result->isFailure() ? ReaderMessage::of($result) : null;
    }
}
