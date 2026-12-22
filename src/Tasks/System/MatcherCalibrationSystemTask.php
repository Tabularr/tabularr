<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\Calibration\CalibrationLevel;
use App\MetadataProvider\Calibration\CalibrationOptions;
use App\MetadataProvider\Calibration\CalibrationRun;
use App\MetadataProvider\Calibration\MatcherCalibration;
use App\MetadataProvider\Calibration\NameStyle;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * Matcher Calibration, the developer-only blind run of the metadata provider matcher, or a
 * rescore of an earlier run from its recorded answers.
 *
 * It refuses to run unless `development_mode` is on, and is never in the task picker. Its
 * results page is Settings, Developer, Matcher Calibration.
 */
class MatcherCalibrationSystemTask implements ExecutableTask
{
    /** The `rescore_run` value that starts a new run. */
    public const int NEW_RUN = 0;

    public function __construct(
        private readonly MatcherCalibration $calibration,
        private readonly Config $config,
        private readonly TaskDeadline $deadline,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        if (!$this->config->fileSettingBool('development_mode')) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Matcher Calibration* runs only with development_mode on.'), LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $rescore = self::rescoreRun($context);
        $refusal = $rescore > 0 ? '' : self::options($context)->refusal();
        if ($refusal !== '') {
            return Result::invalidArgumentFailure($refusal, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $rescore = self::rescoreRun($context);
        $reporter->emit('running', 1, $rescore > 0 ? 'Rescoring calibration run ' . $rescore . '.' : 'Starting a matcher calibration run.', null, 'info');
        $progress = function (int $done, int $total) use ($reporter): bool {
            $percent = $total > 0 ? 1 + intdiv(98 * $done, $total) : 99;
            $reporter->systemCount($done, $total);
            $reporter->emit('running', $percent, 'Grading the titles.', null, 'info');

            return !$reporter->isCancelRequested() && !$this->deadline->runLimitReached();
        };

        $run = $rescore > 0
            ? $this->calibration->rescore($rescore, $progress)
            : $this->calibration->run(self::options($context), $context->getJobId(), $progress);
        $run->log($this->resultHandler, __METHOD__);
        if ($run->isFailure()) {
            $reporter->emit('failed', 100, ReaderMessage::of($run), null, 'error');

            return Result::runtimeFailure(ReaderMessage::of($run))->withCause($run)->withCategory(LogCategory::forClass(self::class));
        }
        $stopped = $this->deadline->runLimitFailure();
        if ($stopped !== null) {
            return $stopped;
        }

        $outcome = self::outcome($run->getValue());

        return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The outcome of a calibration run: its line, and the titles graded as its count, which the
     * results bar shows. The requests stay in the line, because they count another thing.
     */
    public static function outcome(CalibrationRun $value): SystemTaskOutcome
    {
        return new SystemTaskOutcome(
            sprintf(
                'Calibration run %d %s: %d requests sent, %d answered from the record.',
                $value->id,
                $value->state === CalibrationRun::FINISHED ? 'finished' : 'stopped early',
                $value->sent,
                $value->recorded,
            ),
            false,
            count: SystemTaskCount::all($value->titles, 'title', 'titles', 'graded'),
        );
    }

    private static function rescoreRun(TaskExecutionContext $context): int
    {
        return max(0, Cast::toInt($context->getConfig()['rescore_run'] ?? self::NEW_RUN));
    }

    private static function options(TaskExecutionContext $context): CalibrationOptions
    {
        $config = $context->getConfig();
        $styles = Cast::toList($config['name_styles'] ?? [SettingsRegistry::METADATA_PROVIDER_CALIBRATION_NAME_STYLE]);

        return new CalibrationOptions(
            trim(Cast::toString($config['provider'] ?? SettingsRegistry::METADATA_PROVIDER_CALIBRATION_PROVIDER)),
            CalibrationLevel::tryFrom(strtolower(trim(Cast::toString($config['level'] ?? SettingsRegistry::METADATA_PROVIDER_CALIBRATION_LEVEL)))) ?? CalibrationLevel::Full,
            NameStyle::fromValues(...array_map(Cast::toString(...), $styles)),
            CalibrationOptions::scopeOf(Cast::toString($config['scope'] ?? SettingsRegistry::METADATA_PROVIDER_CALIBRATION_SCOPE)),
            Cast::toInt($config['sample_size'] ?? 0),
            Cast::toString($config['seed'] ?? SettingsRegistry::METADATA_PROVIDER_CALIBRATION_SEED),
        );
    }
}
