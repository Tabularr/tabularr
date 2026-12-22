<?php

declare(strict_types=1);

namespace App\Tasks\Triggers;

use App\Config\Cli\RunOptions;
use App\Core\Files\FileExtension;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ExtensionListParser;
use App\Library\Extensions\ExtensionGroupService;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;

/**
 * Chooses the one file a trigger's task runs on when the caller names both a subtitle and the
 * video beside it, as Bazarr does after writing a subtitle.
 *
 * The subtitle is chosen when the task's resolved `include_extensions` names its extension, and the
 * video otherwise. A subtitle task then reads the new subtitle and a container task reads the
 * video. The list resolves through the same tiers a run uses: the trigger's preset, then the
 * task attribute, then the master default. An empty list names no extension, so it chooses the
 * video, which such a task accepts as readily as the subtitle.
 */
class TriggerTargetFile
{
    public function __construct(
        private readonly TaskRegistry          $taskRegistry,
        private readonly TaskPresetRepository  $taskPresetRepository,
        private readonly RunOptions            $runOptions,
        private readonly ExtensionGroupService $extensionGroupService,
        private readonly ResultHandler         $resultHandler,
    ) {}

    /** The path the trigger's task runs on, `$subtitlePath` or `$mediaPath`. */
    public function choose(Trigger $trigger, string $subtitlePath, string $mediaPath): string
    {
        $extension = strtolower(FileExtension::of($subtitlePath));
        if ($extension === '') {
            return $mediaPath;
        }

        return in_array($extension, $this->includeExtensions($trigger), true) ? $subtitlePath : $mediaPath;
    }

    /**
     * The task's `include_extensions` as a run of this trigger resolves it, with `@group` tokens
     * expanded. An unknown group names nothing, and the run itself refuses it.
     *
     * @return list<string>
     */
    private function includeExtensions(Trigger $trigger): array
    {
        $definition = $this->taskRegistry->get($trigger->taskKey);
        if ($definition === null) {
            return [];
        }

        $raw = MasterOptions::resolveDefaults($definition->getDefaultOptions(), $this->runOptions)['include_extensions'] ?? [];
        if ($trigger->presetIds !== []) {
            $presets = $this->taskPresetRepository->getByIdsOrdered($trigger->presetIds, $trigger->taskKey)
                ->log($this->resultHandler, __METHOD__);
            $first = $presets->isSuccess() ? ($presets->getValue()[0] ?? null) : null;
            if ($first !== null && array_key_exists('include_extensions', $first->options)) {
                $raw = $first->options['include_extensions'];
            }
        }

        $tokens = is_array($raw) ? array_map(Cast::toString(...), $raw) : [Cast::toString($raw)];

        return ExtensionListParser::parse(implode(',', $tokens), $this->extensionGroupService->getMergedGroups());
    }
}
