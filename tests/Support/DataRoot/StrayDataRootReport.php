<?php

declare(strict_types=1);

namespace Tests\Support\DataRoot;

use App\Config\AppDataRoot;

/**
 * The message the stray-data-root guard prints when a test run scaffolds `<checkout>/data`.
 *
 * It is pure, taking findings in and handing text out, so the wording and the attribution to a
 * test are asserted without terminating the process.
 * {@see \Tests\Support\PlanGate\QueryPlanGateReport} splits its decision from
 * {@see \Tests\Support\PlanGate\FailOnViolationsSubscriber}'s `exit()` the same way.
 */
final class StrayDataRootReport
{
    /**
     * @param string       $path      the directory the run created
     * @param list<string> $offenders ids of the tests observed to have created it
     * @param list<string> $entries   top-level names found inside it, for the read-out
     * @param bool         $removed   whether the guard managed to delete it again
     */
    public function __construct(
        private readonly string $path,
        private readonly array $offenders,
        private readonly array $entries,
        private readonly bool $removed,
    ) {}

    public function message(): string
    {
        $lines = [
            '',
            'STRAY DATA ROOT — this test run created ' . $this->path,
            '',
            '  Created by:',
        ];
        foreach ($this->offenders as $offender) {
            $lines[] = '    - ' . $offender;
        }

        $lines = array_merge($lines, [
            '',
            '  Contents: ' . ($this->entries === [] ? '(empty)' : implode(', ', $this->entries)),
            '',
            '  Those tests resolved App\Config\AppDataRoot without first pointing it somewhere',
            '  disposable, so the app data root landed in the checkout. That directory is not',
            '  harmless: a preview server started here without TABULARR_DATA_DIR opens the empty',
            '  tabularr.db inside it, every page renders, nothing errors, and every list',
            '  is merely blank — indistinguishable from a filter that matched nothing.',
            '',
            '  Fix the test, not this guard. In setUp():',
            '',
            '      putenv(AppDataRoot::ENV_VAR . \'=\' . $someTempDir);',
            '      AppDataRoot::resetForTests();',
            '',
            '  and undo both in tearDown(). The putenv alone is not enough — resolve()',
            '  memoizes for the process lifetime, so an earlier test has usually resolved',
            '  already and the override never takes. See',
            '  tests/Integration/Core/Process/NonInheritingSpawnExecutionTest.php.',
            '',
        ]);

        $lines[] = $this->removed
            ? '  The directory has been removed, so the next run starts from the same clean'
                . ' slate. (A data root that already existed when the run began is a real dev'
                . ' root: the guard leaves it alone and stays silent.)'
            : '  The directory could NOT be removed — delete it by hand before running the'
                . ' app from this checkout.';
        $lines[] = '';

        return implode(PHP_EOL, $lines) . PHP_EOL;
    }

    /** Where the guard watches: the default root, beside the program files. */
    public static function guardedPath(string $checkoutRoot): string
    {
        return rtrim($checkoutRoot, '/\\') . DIRECTORY_SEPARATOR . AppDataRoot::FOLDER_NAME;
    }
}
