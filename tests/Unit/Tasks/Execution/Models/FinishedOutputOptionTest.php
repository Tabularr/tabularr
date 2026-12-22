<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Config\Cli\FinishedOutput;
use App\Config\Cli\OptionSpec;
use App\Config\Cli\OptionSpecRegistry;
use App\Config\SettingsRegistry;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * `Finished Output` is offered only by a task that can stage its output, and it is hidden
 * while the run mode is Dry Run. It takes three values, Always Wait, Wait When Unsure, and
 * Install, and a run that names none installs.
 *
 * A task that never stages never reads the option, so a box on its panel would be a control
 * wired to nothing. The hide is derived from `stagesOutput` rather than written into every
 * attribute, and this walks the real {@see TaskRegistry} to prove the derivation covers them.
 */
final class FinishedOutputOptionTest extends TestCase
{
    public function testEveryTaskThatDoesNotStageHidesTheOption(): void
    {
        $checked = 0;
        foreach ((new TaskRegistry())->all() as $taskKey => $definition) {
            if ($definition->stagesOutput()) {
                continue;
            }

            $keys = array_column($definition->getMasterOptionsSchema(), 'key');
            self::assertNotContains('finished_output', $keys, $taskKey . ' offers finished_output but cannot stage');
            $checked++;
        }

        self::assertGreaterThan(0, $checked, 'no task was checked');
    }

    public function testATaskThatStagesOffersTheOption(): void
    {
        $keys = array_column($this->definition(stagesOutput: true)->getMasterOptionsSchema(), 'key');

        self::assertContains('finished_output', $keys);
        self::assertNotContains('finished_output', array_column($this->definition(stagesOutput: false)->getMasterOptionsSchema(), 'key'));
    }

    /** A staging task that cannot broadcast still hides the push options and shows this one. */
    public function testTheStagingHideAndThePushHideAreIndependent(): void
    {
        $hidden = $this->definition(stagesOutput: true, mutatesFiles: false)->getHiddenMasterOptions();

        self::assertSame(['ask_connections_to_rescan', 'rename_in_media_manager', 'update_version_tag', 'remove_temp_tracks'], $hidden);
    }

    public function testTheFieldIsHiddenInADryRun(): void
    {
        $field = MasterOptions::schemaForOnly(['finished_output'])[0];

        self::assertTrue($field['live_only'] ?? false, 'a dry run writes nothing, so it has nothing to accept');
        self::assertSame('Finished Output', $field['label']);
        self::assertSame('select', $field['type']);
        self::assertIsArray($field['options'] ?? null);
        self::assertSame(['always-wait', 'wait-when-unsure', 'install'], array_column($field['options'], 'value'));
        self::assertSame(['Always Wait', 'Wait When Unsure', 'Install'], array_column($field['options'], 'label'));
        self::assertSame('processing', $field['section']);
    }

    /**
     * The engine baseline and the Settings → Tasks default are both Install, so a run that
     * never renders the panel installs its output as it always did.
     */
    public function testTheBaselineAndTheSettingDefaultInstall(): void
    {
        self::assertSame(FinishedOutput::Install, RunOptionsFactory::with([])->getFinishedOutput());
        self::assertSame('install', SettingsRegistry::defaultFor('tasks.default_finished_output'));
        self::assertArrayNotHasKey('tasks.default_auto_accept', SettingsRegistry::definitions(), 'no second key is left for the old switch');
    }

    public function testThePerRunValueAndTheCliFlagReachTheGetter(): void
    {
        self::assertSame(FinishedOutput::AlwaysWait, RunOptionsFactory::with(['finished_output' => 'always-wait'])->getFinishedOutput());
        self::assertSame(FinishedOutput::WaitWhenUnsure, RunOptionsFactory::fromCli(['finished-output' => 'wait-when-unsure'])->getFinishedOutput());
    }

    /** The old values and the old flag are gone, so a value that names no choice installs as the baseline does. */
    public function testAnOldOrUnknownValueReadsAsTheBaseline(): void
    {
        self::assertSame(FinishedOutput::Install, RunOptionsFactory::with(['finished_output' => 'later'])->getFinishedOutput());
        $keys = array_map(static fn(OptionSpec $spec): ?string => $spec->overrideKey, (new OptionSpecRegistry())->all());
        self::assertNotContains('auto_accept', $keys, 'no alias is left for the old switch');
        self::assertContains('finished_output', $keys);
    }

    /**
     * Split and Join wait for a look, Fix Audio Sync Delay waits only for a delay one reader alone
     * sees, the two Dolby Vision tasks wait only for a file whose enhancement layer they drop,
     * the four tasks that read image-based subtitles always wait for a person to check what Tesseract read, and every other task follows the setting, Convert to MP4 included.
     */
    public function testSplitAndJoinAlwaysWaitFixAudioSyncDelayWaitsWhenUnsureAndNoOtherTaskDeclaresAValue(): void
    {
        $declared = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $value = $definition->getDefaultOptions()['finished_output'] ?? null;
            if ($value !== null) {
                $declared[$definition->getLabel()] = $value;
            }
        }
        ksort($declared);

        self::assertSame([
            'Add SRT Files from Image-Based Subtitles' => 'always-wait',
            'Add SRT Tracks from Image-Based Subtitles' => 'always-wait',
            'Convert Dolby Vision Profile 7 to 8.1' => 'wait-when-unsure',
            'Convert Image-Based Subtitles to SRT Files' => 'always-wait',
            'Convert Image-Based Subtitles to SRT Tracks' => 'always-wait',
            'Fix Audio Sync Delay' => 'wait-when-unsure',
            'Join Video Parts' => 'always-wait',
            'Remove Dolby Vision Layer' => 'wait-when-unsure',
            'Split Multi-Episode Files' => 'always-wait',
        ], $declared);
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
