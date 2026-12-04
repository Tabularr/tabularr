<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Metadata;

use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskLaunchOptions;
use App\Tasks\Execution\TaskPresetOptionsValidator;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Metadata\UnlockMetadataInPlex;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;

/** The options of the metadata tasks as a preset holds them, which a schedule and a trigger launch with. */
final class MetadataTaskPresetsTest extends TestCase
{
    use AssertsResults;

    /** @return array<string, array{class-string, non-empty-array<string, bool>}> */
    public static function tasks(): array
    {
        return [
            'lock'   => [LockMetadataInPlex::class, ['lock_titles' => false, 'lock_summaries' => true, 'lock_seasons_and_series' => true, 'skip_wrong_episodes' => false]],
            'unlock' => [UnlockMetadataInPlex::class, ['unlock_titles' => false, 'unlock_summaries' => true, 'keep_other_locks' => false]],
            'write'  => [WritePlexmatchFiles::class, ['save_watch_history' => false, 'refresh_in_plex' => false]],
            'remove' => [RemovePlexmatchFiles::class, ['save_watch_history' => false, 'refresh_in_plex' => false]],
        ];
    }

    /**
     * @param class-string $class
     * @param non-empty-array<string, bool> $options
     */
    #[DataProvider('tasks')]
    public function testAPresetHoldsTheOptionsAndARunGivesWayToWhatItIsToldItself(string $class, array $options): void
    {
        $definition = $this->definition($class);
        $first = array_keys($options)[0];

        $check = (new TaskPresetOptionsValidator())->check($options + ['dry_run' => true], $definition);
        self::assertSame([[], $options + ['dry_run' => true]], [$check->problems, $check->options]);
        self::assertNotSame([], (new TaskPresetOptionsValidator())->check([$first => 'yes'], $definition)->problems);

        $launch = TaskLaunchOptions::resolve($definition, [$this->preset($definition, $options)], ['dry_run' => true]);
        self::assertSame([$options + ['dry_run' => true], null], [$launch->options, $launch->refusal]);
        $told = TaskLaunchOptions::resolve($definition, [$this->preset($definition, $options)], [$first => true]);
        self::assertTrue($told->options[$first]);
    }

    public function testAPresetWithNothingToDoIsRefusedAtLaunch(): void
    {
        foreach ([LockMetadataInPlex::class => ['lock_titles' => false, 'lock_summaries' => false], UnlockMetadataInPlex::class => ['unlock_titles' => false, 'unlock_summaries' => false]] as $class => $options) {
            $definition = $this->definition($class);
            self::assertNotNull(TaskLaunchOptions::resolve($definition, [$this->preset($definition, $options)])->refusal);
        }
    }

    /** A run's number is this installation's, and the same number is another run's elsewhere. */
    public function testAPresetNamesNoRunToUndo(): void
    {
        $definition = $this->definition(UnlockMetadataInPlex::class);

        $check = (new TaskPresetOptionsValidator())->check(['undo_of_run' => 41, 'unlock_titles' => true], $definition);

        self::assertSame(['unlock_titles' => true], $check->options);
        self::assertSame(['Undone Run (undo_of_run) is of one run, which no preset names.'], $check->problems);
        self::assertSame(['undo_of_run' => 41], (new LaunchOptionSanitizer(new SpyLogger()))->sanitize(['undo_of_run' => 41], $definition), 'Undo Lock still fills it.');
    }

    /** @param class-string $class */
    private function definition(string $class): TaskDefinition
    {
        $definition = (new TaskRegistry())->forClass($class);
        self::assertNotNull($definition);

        return $definition;
    }

    /** @param array<string, bool> $options */
    private function preset(TaskDefinition $definition, array $options): TaskPreset
    {
        return self::assertSucceeded(TaskPreset::fromRow(['id' => 1, 'task_key' => $definition->getKey(), 'preset_name' => 'Mine', 'options_json' => json_encode($options)]));
    }
}
