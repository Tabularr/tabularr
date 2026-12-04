<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoRequestStateOnLongLivedServiceRule;

/**
 * @extends RuleTestCase<NoRequestStateOnLongLivedServiceRule>
 */
final class NoRequestStateOnLongLivedServiceRuleTest extends RuleTestCase
{
    private const string REQUEST = 'App\Web\Http\Request';
    private const string RUN_OPTIONS = 'App\Config\Cli\RunOptions';

    private const string MESSAGE = 'Assigning %s to an instance property latches scoped state onto a '
        . 'container-lifetime object. The container is built once per process — under FrankenPHP '
        . 'worker mode it then serves thousands of requests, and a task worker drains many jobs — so '
        . 'the first request or run through the process would pin its answer for every later one, '
        . 'silently and only under load. Read the value where you use it (a local, a method argument, '
        . 'or a template global rebuilt in WebRuntimeBootstrapper::beginRequest()); hold the per-run '
        . 'options OBJECT and ask it live instead of freezing its answer. See CLAUDE.md "Runtime '
        . 'shape" and CODING_STANDARDS.md "Caching & cross-worker invalidation" / "Task options — '
        . 'three tiers, one owner".';

    protected function getRule(): Rule
    {
        return new NoRequestStateOnLongLivedServiceRule(
            [self::REQUEST],
            [self::RUN_OPTIONS],
            ['_GET', '_POST', '_REQUEST', '_COOKIE', '_SERVER', '_FILES', '_SESSION'],
        );
    }

    public function testFlagsScopedStateWrittenOntoInstancePropertiesInEverySpelling(): void
    {
        $request = self::REQUEST;
        $readFromRequest = 'a value read from ' . $request;

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-request-state-on-long-lived-service.php'],
            [
                //  The per-request object, and the textbook read off it
                [\sprintf(self::MESSAGE, $request), 25],
                [\sprintf(self::MESSAGE, $readFromRequest), 26],
                // Compound assignment is an assignment too.
                [\sprintf(self::MESSAGE, $readFromRequest), 27],

                //  Superglobals, whole and subscripted, plain and cast
                [\sprintf(self::MESSAGE, '$_GET'), 50],
                [\sprintf(self::MESSAGE, '$_POST'), 51],
                [\sprintf(self::MESSAGE, '$_SERVER'), 52],
                [\sprintf(self::MESSAGE, '$_FILES'), 53],
                [\sprintf(self::MESSAGE, '$_SESSION'), 54],

                //  The six wrapped spellings the top-level-node version missed
                [\sprintf(self::MESSAGE, $readFromRequest), 83],  // wrapped in a call
                [\sprintf(self::MESSAGE, $readFromRequest), 85],  // in a concatenation
                [\sprintf(self::MESSAGE, $readFromRequest), 87],  // in an array literal
                [\sprintf(self::MESSAGE, $readFromRequest), 89],  // in a ternary condition
                [\sprintf(self::MESSAGE, $readFromRequest), 91],  // through `?->`
                [\sprintf(self::MESSAGE, $readFromRequest), 93],  // into `$this->x['k']`
                [\sprintf(self::MESSAGE, $readFromRequest), 95],  // into `$this->x[]`

                //  Promotion: the property and the assignment in one breath
                [\sprintf(self::MESSAGE, $request), 107],

                //  A per-run singleton cuts the other way
                // `$this->runOptions = $runOptions` one line above is REQUIRED and is not
                // reported; only the value frozen out of it is. Nor is the promoted
                // RunOptions further down. Promoting one is the required shape.
                [\sprintf(self::MESSAGE, 'a value read from ' . self::RUN_OPTIONS), 175],
            ],
        );
    }
}
