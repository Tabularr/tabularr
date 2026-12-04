<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Web\Setup\SetupWebhookJobKind;
use App\Web\Setup\SetupWebhookJobLauncher;
use App\Web\Setup\SetupWebhookJobRunner;

/**
 * Runs each webhook job of Setup in the test's own process, at the moment the launcher would start
 * it, so a test reads the job's result as soon as the save or the click that started it returns.
 * A test that holds a job back sets {@see $hold}, and the job then stays as the launcher left it.
 */
final class InlineSetupWebhookJobLauncher extends SetupWebhookJobLauncher
{
    /** Whether a start leaves the job running, as a job that has not ended yet. */
    public bool $hold = false;

    /**
     * The steps started, each as `kind:step`.
     *
     * @var list<string>
     */
    public array $started = [];

    /**
     * What each job that ran answered, as `bin/setup-webhook-job.php` turns into its exit code.
     *
     * @var list<Result<mixed>>
     */
    public array $ran = [];

    /** @param \Closure(): SetupWebhookJobRunner $runner */
    public function __construct(private readonly \Closure $runner) {}

    public function start(SetupWebhookJobKind $kind, string $runId, int $step): Result
    {
        $this->started[] = $kind->value . ':' . $step;
        if (!$this->hold) {
            $this->ran[] = ($this->runner)()->runStep($kind, $runId, $step);
        }

        return Result::success('Ran the webhook job in the test.', LogLevel::Debug);
    }
}
