<?php

declare(strict_types=1);

namespace Tests\Support\PlanGate;

use App\Core\Database\QueryPlanAuditor;
use PHPUnit\Event\TestRunner\ExecutionStarted;
use PHPUnit\Event\TestRunner\ExecutionStartedSubscriber;

/**
 * Arms the auditor's collecting sink before the first test runs, so every plan
 * violation the run produces is gathered for {@see FailOnViolationsSubscriber}.
 */
final class StartCollectingSubscriber implements ExecutionStartedSubscriber
{
    public function notify(ExecutionStarted $event): void
    {
        QueryPlanAuditor::startCollecting();
    }
}
