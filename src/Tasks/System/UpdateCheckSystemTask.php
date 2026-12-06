<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Updates\UpdateAvailability;
use App\Updates\UpdateService;
use App\Updates\UpdateSettings;
use App\Updates\UpdateStatus;
use Override;

/**
 * Asks the release feed whether a newer version exists, and records the answer.
 *
 * It runs on a daily schedule and behind the "Check Now" button on Settings, Status. It is
 * a task rather than something the page does, for the reason every outbound call in this
 * app is: a settings page that fetched a remote document while rendering would hold PHP's
 * session lock for the round trip and freeze every other tab in that browser, and would
 * hammer the publisher's host once per page view.
 *
 * It only ever writes a row. Nothing is downloaded here and nothing is installed. The
 * result is five `app_settings` rows and a line on a card. Applying an update is a
 * separate, explicitly pressed task, {@see InstallUpdateSystemTask}, and keeping them apart
 * is what makes it safe for this one to run unattended at 06:00.
 *
 * There is no setting for turning the daily run off, on purpose. This runs as a system schedule,
 * and Settings, Schedules already decides whether a schedule runs. A second switch would be a
 * second owner for one decision. Pressing Check Now still works with the schedule disabled,
 * because the person has unambiguously asked. `updates.feed_url` set to `off` leaves no feed to
 * ask, for an installation that must never ask.
 */
class UpdateCheckSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly UpdateService  $updates,
        private readonly UpdateSettings $settings,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Input validated.', \App\Core\Models\LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        if (!$this->settings->isConfigured()) {
            // This is a no-op with a sentence rather than a failure. A source tree has no feed
            // and config.json can say `off`, and a daily red task telling either so would be
            // noise the operator learns to ignore.
            $message = 'No update feed is configured, so there is nothing to check.';
            $reporter->emit('running', 100, $message, null, 'info');

            return Result::successWithObject(new SystemTaskOutcome($message, false), $message, LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $reporter->emit('running', 10, 'Reading the release feed...', null, 'info');

        $result = $this->updates->check();
        if ($result->isFailure()) {
            // The state row already carries the reason, because UpdateService records it on
            // both paths, so the card explains itself. The schedule tries again tomorrow, and a
            // feed that stays broken would turn a task red and raise an event every day. Only a
            // check someone pressed for ends red.
            if ($context->belongsToASchedule()) {
                $reporter->emit('running', 100, ReaderMessage::of($result), null, 'info');

                return Result::successWithObject(
                    new SystemTaskOutcome(ReaderMessage::of($result), false),
                    ReaderMessage::of($result),
                    LogLevel::Info,
                )->withCategory(LogCategory::forClass(self::class));
            }

            $reporter->emit('failed', 100, ReaderMessage::of($result), null, 'error');

            return $result;
        }

        /** @var UpdateStatus $status */
        $status = $result->getValue();
        $summary = $status->state === UpdateAvailability::NoRelease ? ReaderMessage::of($result) : $this->summary($status);

        $reporter->emit('running', 100, $summary, null, 'info');

        // A daily check that finds the same version is not news; one that finds a new
        // release is, and raises a desktop notification even when a schedule started it.
        $available = $status->state === UpdateAvailability::Available;
        return Result::successWithObject(
            new SystemTaskOutcome($summary, $available, news: $available),
            $summary,
            $status->state === UpdateAvailability::Available ? LogLevel::Info : LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    private function summary(UpdateStatus $status): string
    {
        return match ($status->state) {
            UpdateAvailability::Available => sprintf(
                'Update available: %s (this installation runs %s).',
                $status->latestVersion,
                $status->currentVersion,
            ),
            UpdateAvailability::UpToDate => sprintf(
                '%s is the newest release on the %s channel.',
                $status->currentVersion,
                $status->channel,
            ),
            default => 'Update check completed.',
        };
    }
}
