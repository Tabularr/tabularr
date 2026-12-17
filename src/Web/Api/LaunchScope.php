<?php

declare(strict_types=1);

namespace App\Web\Api;

use App\Library\Access\LibraryPathGuard;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskLaunchOptions;
use App\Web\Api\V1\Http\Problem;

/**
 * The scope a launch from outside the app asks for: the `targetPaths` it names, or `runAll`.
 *
 * `POST /api/v1/jobs` and a script trigger share it. A task that needs a scope and gets none
 * is refused before anything is queued, and so is a call that sends both.
 */
final class LaunchScope
{
    /**
     * The launch keys the engine writes on a job beside its options, which a caller never
     * sends as options, each with the sentence that says what to send instead. A saved preset
     * or schedule still sets them.
     */
    public const array LAUNCH_KEYS = [
        'run_all'    => 'run_all is not an option of this launch. Send runAll true beside options to run the task over its whole scope.',
        'scan_gates' => 'scan_gates is not an option of this launch. A scan runs the kind its task names, so launch the scan task that runs it, such as Scan & Update.',
    ];

    /** The detail of a `targetPaths` that names no path, such as an empty list. */
    public const string EMPTY_PATHS = 'targetPaths names no file. Name a file or folder, or leave targetPaths out and send runAll true to run the task over its whole scope.';

    /**
     * Whether a request's `runAll` asks for a whole-scope run. A JSON body's value is read as
     * `POST /api/v1/jobs` reads it, a boolean or absent. A form field's `true`, `1`, `false`,
     * `0` or empty text is the boolean it spells. An absent value is false, and anything else
     * is null.
     */
    public static function runAllFromField(mixed $raw, bool $jsonBody = false): ?bool
    {
        if ($raw === null || is_bool($raw)) {
            return $raw ?? false;
        }
        if ($jsonBody || (!is_string($raw) && !is_int($raw))) {
            return null;
        }

        return match (strtolower(trim((string) $raw))) {
            'true', '1' => true,
            'false', '0', '' => false,
            default => null,
        };
    }

    /**
     * The problem that refuses a launch's `options` for naming a launch key, or null when they
     * name none. `run_all` is the launch's `runAll`, and a scan's kind is the task it launches.
     *
     * @param array<mixed> $options the launch's own options
     * @param string $fieldPrefix `/` for a JSON body, whose fields are JSON Pointers, and empty for a form
     */
    public static function optionRefusal(array $options, string $fieldPrefix): ?Problem
    {
        foreach (self::LAUNCH_KEYS as $key => $message) {
            if (array_key_exists($key, $options)) {
                return Problem::invalidField($fieldPrefix === '/' ? '/options/' . $key : 'options.' . $key, 'unknown_field', $message);
            }
        }

        return null;
    }

    /**
     * The problem that refuses a launch's scope, or null when the launch may go ahead.
     *
     * A task that takes `runAll` needs a scope: named paths, `runAll`, or options that give
     * one, such as a scan preset's `library_ids`. A task that finds its own work, such as a
     * report, runs with none.
     *
     * @param string $fieldPrefix `/` for a JSON body, whose fields are JSON Pointers, and empty for a form
     * @param list<TaskPreset> $presets the presets the launch names, in its order
     * @param array<string, mixed> $options the launch's own options
     */
    public static function refusal(
        ?TaskDefinition $definition,
        bool $namesPaths,
        bool $runAll,
        string $fieldPrefix,
        array $presets = [],
        array $options = [],
    ): ?Problem {
        if ($namesPaths && $runAll) {
            return Problem::invalidField(
                $fieldPrefix . 'runAll',
                'conflict',
                'Send targetPaths or runAll, not both. targetPaths runs the task on the files and folders it names, and runAll runs it over its whole scope.',
            );
        }
        // A task that takes files out of the library runs on the titles a caller names, and never
        // over every library, as TaskHandler::launch() refuses it for every caller.
        if ($runAll && $definition !== null && $definition->refusesWholeLibraries()) {
            return Problem::invalidField($fieldPrefix . 'runAll', 'unsupported', LibraryPathGuard::everyLibraryRefusal($definition->getLabel()));
        }
        if ($namesPaths || $runAll || $definition === null || !$definition->takesRunAll()) {
            return null;
        }
        if ($definition->optionsGiveScope(TaskLaunchOptions::resolve($definition, $presets, $options)->options)) {
            return null;
        }

        return Problem::invalidField(
            $fieldPrefix . 'targetPaths',
            'required',
            $definition->removesFiles()
                ? sprintf('%s needs a target. Name its files, or the folder of one title, in targetPaths.', $definition->getLabel())
                : sprintf('%s needs a target. Name its files and folders in targetPaths, or send runAll true to run it over its whole scope.', $definition->getLabel()),
        );
    }
}
