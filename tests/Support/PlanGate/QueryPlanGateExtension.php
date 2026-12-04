<?php

declare(strict_types=1);

namespace Tests\Support\PlanGate;

use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * The pre-merge query-plan gate. It turns {@see \App\Core\Database\QueryPlanAuditor}'s collecting
 * sink on for the whole run and, once every test has finished, fails the build if any statement
 * the suite exercised through {@see \App\Core\Database\SqliteConnectionFactory} planned as a full
 * scan of a hot table or an incomplete key seek.
 *
 * It is registered by the dedicated `tests/phpunit-plan-gate.xml.dist` config, run over the integration
 * suite via `composer test:plan-gate`, and not by the default config. That leaves the ordinary
 * `composer test` baseline untouched, and the unit-suite tests that drive the sink directly
 * ({@see \Tests\Unit\Core\Database\QueryPlanAuditorTest}) never contend with the global
 * collection lifecycle.
 */
final class QueryPlanGateExtension implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscribers(
            new StartCollectingSubscriber(),
            new FailOnViolationsSubscriber(),
        );
    }
}
