<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Config\SettingsRegistry;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * `Auto-accept Output` is offered only by a task that can stage its output, and it is hidden
 * while the run mode is Dry Run.
 *
 * A task that never stages never reads the option, so a box on its panel would be a control
 * wired to nothing. The hide is derived from `stagesOutput` rather than written into every
 * attribute, and this walks the real {@see TaskRegistry} to prove the derivation covers them.
 */
final class AutoAcceptOptionVisibilityTest extends TestCase
{
    public function testEveryTaskThatDoesNotStageHidesTheOption(): void
    {
        $checked = 0;
        foreach ((new TaskRegistry())->all() as $taskKey => $definition) {
            if ($definition->stagesOutput()) {
                continue;
            }

            $keys = array_column($definition->getMasterOptionsSchema(), 'key');
            self::assertNotContains('auto_accept', $keys, $taskKey . ' offers auto_accept but cannot stage');
            $checked++;
        }

        self::assertGreaterThan(0, $checked, 'no task was checked');
    }

    public function testATaskThatStagesOffersTheOption(): void
    {
        $keys = array_column($this->definition(stagesOutput: true)->getMasterOptionsSchema(), 'key');

        self::assertContains('auto_accept', $keys);
        self::assertNotContains('auto_accept', array_column($this->definition(stagesOutput: false)->getMasterOptionsSchema(), 'key'));
    }

    /** A staging task that cannot broadcast still hides the push options and shows this one. */
    public function testTheStagingHideAndThePushHideAreIndependent(): void
    {
        $hidden = $this->definition(stagesOutput: true, mutatesFiles: false)->getHiddenMasterOptions();

        self::assertSame(['ask_connections_to_rescan', 'rename_in_media_manager', 'update_version_tag', 'remove_temp_tracks'], $hidden);
    }

    public function testTheFieldIsHiddenInADryRun(): void
    {
        $field = MasterOptions::schemaForOnly(['auto_accept'])[0];

        self::assertTrue($field['live_only'] ?? false, 'a dry run writes nothing, so it has nothing to accept');
        self::assertSame('Auto-accept Output', $field['label']);
        self::assertSame('processing', $field['section']);
    }

    /**
     * The engine baseline and the Settings → Tasks default are both on, so a run that
     * never renders the panel installs its output as it always did.
     */
    public function testTheBaselineAndTheSettingDefaultAreOn(): void
    {
        self::assertTrue(RunOptionsFactory::with([])->isAutoAccept());
        self::assertTrue(SettingsRegistry::defaultBool('tasks.default_auto_accept'));
    }

    public function testThePerRunValueAndTheCliFlagReachTheGetter(): void
    {
        self::assertFalse(RunOptionsFactory::with(['auto_accept' => false])->isAutoAccept());
        self::assertFalse(RunOptionsFactory::fromCli(['auto-accept' => 'false'])->isAutoAccept());
    }

    private function definition(bool $stagesOutput, bool $mutatesFiles = true): TaskDefinition
    {
        return new TaskDefinition(
            key                       : 'fixture',
            className                 : 'App\\Tasks\\User\\Fixture',
            label                     : 'Fixture',
            description               : '',
            canRunParallel            : true,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : TaskDefinition::SCOPE_USER,
            optionsSchema             : [],
            defaultOptions            : [],
            mutatesFiles              : $mutatesFiles,
            stagesOutput              : $stagesOutput,
        );
    }
}
