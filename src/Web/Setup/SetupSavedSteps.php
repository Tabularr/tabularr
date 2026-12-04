<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\AppSettingsRepository;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;

/**
 * The setup steps the person saved in Setup: Start Setup, Save and Continue, Save, or Start
 * Scan. A step's rail mark needs its save, so a default the app ships never marks a step.
 * Skip, Later, and a change on a settings page save no step.
 */
final readonly class SetupSavedSteps
{
    /** The setting that holds the saved steps, a JSON list of step names. */
    public const string SETTING = 'setup.saved_steps';

    public function __construct(
        private AppSettingsRepository $settings,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * The saved steps, read from the store itself, so a step marked earlier in the same
     * request counts. A failed read saves no step.
     *
     * @return list<SetupStep> In rail order.
     */
    public function all(): array
    {
        $read = $this->settings->getByKey(self::SETTING)->log($this->resultHandler, __METHOD__);
        $stored = $read->isSuccess() ? ($read->getValue()['value'] ?? []) : [];
        $names = is_array($stored) ? array_values(array_filter($stored, 'is_string')) : [];

        return array_values(array_filter(SetupStep::cases(), static fn(SetupStep $step): bool => in_array($step->value, $names, true)));
    }

    /**
     * Adds a step to the saved steps. Summary is never saved, since it saves nothing.
     *
     * @return Result<bool> True when the step was not saved before.
     */
    public function mark(SetupStep $step): Result
    {
        if ($step === SetupStep::Summary) {
            return Result::invalidArgumentFailure('Summary saves nothing.');
        }
        $saved = $this->all();
        if (in_array($step, $saved, true)) {
            return Result::successWithBool(false, 'The step was saved before.');
        }
        $saved[] = $step;
        $written = $this->settings->upsertJson(self::SETTING, array_map(static fn(SetupStep $each): string => $each->value, $saved));

        return $written->isFailure() ? $written : Result::successWithBool(true, 'The step is saved.');
    }
}
