<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\MediaProcessing\SpokenLanguage\SpokenLanguageListener;
use App\Tasks\Batch\Models\MissingNeed;
use App\Tasks\Batch\Processors\RunStartNeeds;
use App\Tasks\Contracts\TaskModel;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tools\Provisioning\OcrModels;
use App\Tools\Provisioning\OcrModelSet;
use App\Tools\Provisioning\ToolPackage;

/**
 * The tools and models a task needs that cannot run here, answered in one place for Run Task's row
 * and for the start of a run, so both name the same thing with the same step.
 *
 * A tool every file needs is declared in `requiredTools`, and {@see TaskToolPreflight} refuses the
 * launch while it is missing. A tool some files need is declared in `toolsFor`, and a model in
 * `models`. Run Task names both on the task's row while the task stays launchable, because a run
 * may hold no file that needs them, and a run whose every file needs one stops at its start with
 * {@see forRun()}.
 */
final readonly class TaskNeeds
{
    /** Where a person installs a tool that is not installed, which the Media Tools page does or says how to. */
    public const string INSTALL_TOOL = NameMark::OPEN . SettingsPath::Tools->value . NameMark::CLOSE . ' installs it, or says how to.';

    public function __construct(
        private ToolAvailability $tools,
        private OcrModels $ocrModels,
        private SpokenLanguageListener $speech,
    ) {}

    /**
     * Each tool of `requiredTools` that cannot run, which keeps the task from launching, so Run Task
     * names it on the task's row as the reason the row is off.
     *
     * @return list<MissingNeed>
     */
    public function requiredMissing(TaskDefinition $definition): array
    {
        $missing = [];
        foreach ($definition->getRequiredTools() as $tool) {
            if (!$this->tools->isAvailable($tool)) {
                $missing[] = $this->toolNeed($tool);
            }
        }

        return $missing;
    }

    /**
     * What Run Task names on the task's row while the task stays launchable: each tool of `toolsFor`
     * that cannot run and is not also in `requiredTools`, and each model of `models` that is not
     * installed, in the order the task declares them.
     *
     * @return list<MissingNeed>
     */
    public function missing(TaskDefinition $definition): array
    {
        $missing = [];
        foreach ($definition->getRequiredTools() as $tool) {
            $missing[$tool->value] = null;
        }
        foreach ($definition->getToolsFor() as $tools) {
            foreach ($tools as $tool) {
                if (!array_key_exists($tool->value, $missing) && !$this->tools->isAvailable($tool)) {
                    $missing[$tool->value] = $this->toolNeed($tool);
                }
            }
        }
        foreach ($definition->getModels() as $model) {
            if (!$this->isInstalled($model)) {
                $missing[$model->value] = self::modelNeed($model);
            }
        }

        return array_values(array_filter($missing, static fn(?MissingNeed $need): bool => $need !== null));
    }

    /**
     * What {@see requiredMissing()} and {@see missing()} answer from, as one short text that changes
     * once a tool or a model does, so a kept answer of theirs is known to be old. The disk changes
     * them without any write of Tabularr's, so no version counter can say it.
     */
    public function state(): string
    {
        $state = [];
        foreach (ExternalTool::cases() as $tool) {
            if (!$this->tools->isAvailable($tool)) {
                $need = $this->toolNeed($tool);
                $state[] = $tool->value . ': ' . $need->cause . ' ' . $need->step;
            }
        }
        foreach (TaskModel::cases() as $model) {
            $state[] = $model->value . ': ' . ($this->isInstalled($model) ? 'installed' : 'missing');
        }

        return implode("\n", $state);
    }

    /** The check a run of the task makes before its first file, which checks nothing while nothing is missing. */
    public function forRun(TaskDefinition $definition, object $processor): RunStartNeeds
    {
        $byFiles = [];
        foreach ($definition->getToolsFor() as $files => $tools) {
            foreach ($tools as $tool) {
                if (!$this->tools->isAvailable($tool)) {
                    $byFiles[$files][] = $this->toolNeed($tool);
                }
            }
        }

        return RunStartNeeds::of($byFiles, $processor);
    }

    /** A tool that cannot run, as its diagnosis says it, and where to install it or set its place. */
    public function toolNeed(ExternalTool $tool): MissingNeed
    {
        return new MissingNeed(
            $tool->value,
            rtrim($this->tools->unavailableReason($tool), '.'),
            $this->tools->isNotInstalled($tool) ? self::INSTALL_TOOL : ToolAvailability::FIX_HINT,
        );
    }

    public function isInstalled(TaskModel $model): bool
    {
        return match ($model) {
            TaskModel::TesseractEnglish => $this->ocrModels->setInstalled(OcrModelSet::English),
            TaskModel::SpeechLanguage   => $this->speech->isInstalled(),
        };
    }

    /** A model that is not installed, and the button on Settings → Media Tools that installs it. */
    public static function modelNeed(TaskModel $model): MissingNeed
    {
        return match ($model) {
            TaskModel::TesseractEnglish => new MissingNeed($model->value, "Tesseract's English model is not installed", OcrModelSet::English->installStep()),
            TaskModel::SpeechLanguage   => new MissingNeed(
                $model->value,
                'The speech language model is not installed',
                'Press *Install* beside *' . ToolPackage::SpeechLanguageModel->label() . '* on ' . NameMark::of(SettingsPath::Tools->value) . '.',
            ),
        };
    }
}
