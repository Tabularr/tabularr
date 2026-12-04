<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\MediaProcessing\Audio\Processors\AudioTempFileRegistry;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Subtitles\SubtitleHelper;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Api\V1\Resources\TaskResource;
use App\Web\Presenters\TaskDefinitionPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * GET /tasks and the Run Task panel list only the shared options a task reads.
 *
 * A task reads Update Filename Version Tag when it can install a rewritten file, which stamps
 * the tag, and Remove Temporary Tracks when it extracts tracks to work on. Each is decided here
 * by the classes the task's constructor reaches, a slow and simple answer to hold the
 * declarations to. A task that fixes the option in its own defaults has decided it, and hides it.
 */
final class MasterOptionsReadTest extends TestCase
{
    public function testTheApiListsWhatThePanelDraws(): void
    {
        $presenter = new TaskDefinitionPresenter(RunOptionsFactory::with([]));
        $api = new TaskResource($presenter);
        foreach ((new TaskRegistry())->all() as $definition) {
            $panel = array_values(array_diff(self::keysOf($presenter->present($definition)), ['run_all']));
            $options = $api->toArray($definition)['options'];
            self::assertIsArray($options);
            /** @var list<string> $listed */
            $listed = array_column($options, 'key');

            self::assertSame([], array_values(array_diff($listed, $panel, self::launchStepKeys($definition))), $definition->getLabel());
        }
    }

    public function testUpdateFilenameVersionTagIsListedOnlyWhereTheTaskStampsIt(): void
    {
        $this->assertListedWhereRead('update_version_tag', static fn(TaskDefinition $definition): bool => $definition->mutatesFiles()
            && !array_key_exists('update_version_tag', $definition->getDefaultOptions())
            && self::reaches($definition, [VersionTagStyleFactory::class]));
    }

    public function testRemoveTemporaryTracksIsListedOnlyWhereTheTaskExtractsTracks(): void
    {
        $this->assertListedWhereRead('remove_temp_tracks', static fn(TaskDefinition $definition): bool => self::reaches($definition, [SubtitleHelper::class, AudioTempFileRegistry::class]));
    }

    /** @param \Closure(TaskDefinition): bool $reads */
    private function assertListedWhereRead(string $key, \Closure $reads): void
    {
        $presenter = new TaskDefinitionPresenter(RunOptionsFactory::with([]));
        $checked = 0;
        foreach ((new TaskRegistry())->all() as $definition) {
            if (!$definition->hasMasterOptions()) {
                continue;
            }
            self::assertSame($reads($definition), in_array($key, self::keysOf($presenter->presentForApi($definition)), true), $definition->getLabel());
            $checked++;
        }

        self::assertGreaterThan(75, $checked);
    }

    /**
     * Whether the task's class reaches one of the classes through constructor parameters, the
     * way the container builds it.
     *
     * @param list<class-string> $readers
     */
    private static function reaches(TaskDefinition $definition, array $readers): bool
    {
        $seen = [];
        $queue = [$definition->getClassName()];
        while ($queue !== []) {
            $class = array_shift($queue);
            if (isset($seen[$class]) || !(class_exists($class) || interface_exists($class))) {
                continue;
            }
            $seen[$class] = true;
            if (in_array($class, $readers, true)) {
                return true;
            }
            $constructor = (new \ReflectionClass($class))->getConstructor();
            foreach ($constructor?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $types = $type instanceof \ReflectionNamedType ? [$type] : ($type instanceof \ReflectionUnionType ? $type->getTypes() : []);
                foreach ($types as $named) {
                    if ($named instanceof \ReflectionNamedType && !$named->isBuiltin()) {
                        $queue[] = $named->getName();
                    }
                }
            }
        }

        return false;
    }

    /**
     * The fields another step of a launch decides, which the panel leaves out and a launch
     * through the API still names.
     *
     * @return list<string>
     */
    private static function launchStepKeys(TaskDefinition $definition): array
    {
        $keys = [];
        foreach ($definition->getOptionsSchema() as $field) {
            if (is_array($field) && ($field['showInTaskPicker'] ?? true) === false && is_string($field['key'] ?? null)) {
                $keys[] = $field['key'];
            }
        }

        return $keys;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return list<string>
     */
    private static function keysOf(array $payload): array
    {
        $schema = is_array($payload['options_schema'] ?? null) ? $payload['options_schema'] : [];

        return array_values(array_filter(array_column($schema, 'key'), is_string(...)));
    }
}
