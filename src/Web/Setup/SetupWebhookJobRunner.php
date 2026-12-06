<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Deployment\PortChangeNotice;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\SetupWebhooksUpdatedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * Runs the webhooks Setup writes in Sonarr, Radarr, Lidarr, and Bazarr as one background job for
 * each app, so the request that asked answers at once and an app that answers slowly, or never,
 * holds only its own job.
 *
 * {@see begin()} records a run in {@see SetupWebhookJobs} and starts a job for each app through
 * {@see SetupWebhookJobLauncher}. Each job runs {@see runStep()}, which asks its app through
 * {@see SetupTriggers}, records how the step ended, and publishes {@see SetupWebhooksUpdatedEvent}
 * on {@see MercureTopics::setupWebhooks()}, so an open page draws the result from the record, and a
 * page drawn later reads the same record. A move to a new port also keeps {@see PortChangeNotice}:
 * each app that answered is marked reached, so the offer names only the apps that are left, and the
 * record is cleared once every app of the run answered and none is turned off.
 */
class SetupWebhookJobRunner
{
    public function __construct(
        private readonly SetupWebhookJobs $jobs,
        private readonly SetupWebhookJobLauncher $launcher,
        private readonly SetupTriggers $triggers,
        private readonly PortChangeNotice $notice,
        private readonly MercurePublisher $publisher,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Records a run of `$kind` and starts a job for each of its apps, and answers the run, or null
     * while a job of the last run of that kind still runs. A job that cannot start ends at once
     * with the reason, so the page never waits for it.
     *
     * @param list<SetupWebhookJob> $steps
     * @param list<string> $off the apps a move does not ask, because their connection is turned off
     * @return Result<SetupWebhookRun|null>
     */
    public function begin(SetupWebhookJobKind $kind, array $steps, int $port = 0, array $off = []): Result
    {
        $begun = $this->jobs->begin($kind, $steps, $port, $off)->log($this->resultHandler, __METHOD__);
        if ($begun->isFailure() || $begun->getValue() === null) {
            return $begun;
        }
        $run = $begun->getValue();
        foreach ($run->jobs as $index => $job) {
            $started = $this->launcher->start($kind, $run->id, $index)->log($this->resultHandler, __METHOD__);
            if ($started->isFailure()) {
                $this->finish($kind, $run->id, $job->connectionId, SetupWebhookJob::FAILED, sprintf(
                    'Tabularr could not start the job that asks %s: %s',
                    $job->name,
                    ReaderMessage::of($started),
                ));
            }
        }

        return Result::successWithNullableObject($this->jobs->last($kind) ?? $run, SetupWebhookRun::class, 'Webhook jobs started.', LogLevel::Debug);
    }

    /**
     * Runs step `$step` of run `$runId`, which `bin/setup-webhook-job.php` calls in its own process.
     * A job that {@see SetupWebhookJobs::startedTooLate()} ends as failed without asking its app,
     * because the page may already read it as stopped and a newer run may ask the same app.
     *
     * @return Result<SetupWebhookJob>
     */
    public function runStep(SetupWebhookJobKind $kind, string $runId, int $step): Result
    {
        $run = $this->jobs->last($kind);
        $job = $run?->id === $runId ? ($run->jobs[$step] ?? null) : null;
        if ($run === null || $job === null) {
            return Result::fileNotFoundFailure(sprintf('No step %d of the webhook run %s is recorded, so there is nothing to do.', $step, $runId), LogLevel::Notice);
        }
        if (!$job->isRunning()) {
            return Result::successWithObject($job, 'The step already ended.', LogLevel::Debug);
        }

        if (SetupWebhookJobs::startedTooLate($job, time())) {
            [$state, $line] = [SetupWebhookJob::FAILED, sprintf(
                'Tabularr did not ask %1$s, because the job that asks it started more than a minute late, as it can on a busy computer, and a newer try could then ask %1$s at the same time. Try again to ask %1$s once more.',
                $job->name,
            )];
        } elseif ($kind === SetupWebhookJobKind::Save) {
            $outcome = $this->triggers->setUpApp($job->connectionId, $job->address, $job->replace)->log($this->resultHandler, __METHOD__);
            [$state, $line] = $outcome->isFailure()
                ? [SetupWebhookJob::FAILED, ReaderMessage::of($outcome)]
                : [$outcome->getValue() === '' ? SetupWebhookJob::UNCHANGED : SetupWebhookJob::DONE, $outcome->getValue()];
        } else {
            $change = $this->notice->read();
            if ($change === null) {
                [$state, $line] = [SetupWebhookJob::UNCHANGED, ''];
            } else {
                ['state' => $state, 'line' => $line] = $this->triggers->moveApp($job->connectionId, $change['from'], $change['to']);
            }
        }
        $after = $this->finish($kind, $runId, $job->connectionId, $state, $line);

        return Result::successWithObject($after?->job($job->connectionId) ?? $job->ended($state, $line, time()), sprintf('%s: %s', LogText::name($job->name), $state), LogLevel::Info);
    }

    /** Records how a step ended, keeps the port change record for a move, and tells the open pages. */
    private function finish(SetupWebhookJobKind $kind, string $runId, string $connectionId, string $state, string $line): ?SetupWebhookRun
    {
        // A move's port change record is kept under the run's lock, so a step that marks its app
        // reached never writes the record back after the last step cleared it.
        $settle = $kind === SetupWebhookJobKind::Move ? fn(SetupWebhookRun $after) => $this->settleMove($after, $connectionId, $state) : null;
        $finished = $this->jobs->finish($kind, $runId, $connectionId, $state, $line, null, $settle)->log($this->resultHandler, __METHOD__);
        $run = $finished->isSuccess() ? $finished->getValue() : null;
        $this->publisher->publishEvent(MercureTopics::setupWebhooks(), new SetupWebhooksUpdatedEvent($kind->value))
            ->log($this->resultHandler, __METHOD__);
        $this->logger->debug(sprintf('Webhook step %s of %s ended: %s.', $connectionId, $kind->value, $state), LogCategory::forClass(self::class));

        return $run;
    }

    /**
     * Marks an app that answered as reached, so the offer and the next click leave it out, and
     * clears the port change once every app of the run answered and none is turned off.
     */
    private function settleMove(SetupWebhookRun $run, string $connectionId, string $state): void
    {
        if ($state === SetupWebhookJob::DONE || $state === SetupWebhookJob::UNCHANGED) {
            $this->notice->markReached([$connectionId])->log($this->resultHandler, __METHOD__);
        }
        if ($run->isRunning() || $run->off !== [] || array_any($run->jobs, static fn(SetupWebhookJob $job): bool => $job->needsAction())) {
            return;
        }
        $this->notice->clear()->log($this->resultHandler, __METHOD__);
    }
}
