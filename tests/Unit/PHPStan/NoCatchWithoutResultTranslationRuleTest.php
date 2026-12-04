<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoCatchWithoutResultTranslationRule;

/**
 * @extends RuleTestCase<NoCatchWithoutResultTranslationRule>
 */
final class NoCatchWithoutResultTranslationRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        // The fixture directory doubles as an entry-point directory so the file-scope
        // try/catch at the bottom of the fixture stands in for bin/render-caddyfile.php,
        // which reports to STDERR and exits. Drop the argument and that catch is flagged.
        return new NoCatchWithoutResultTranslationRule(['tests/PHPStan/data'], ['Site']);
    }

    public function testFlagsOnlySwallowedCatches(): void
    {
        $message = 'Caught exception is silently swallowed without logging or Result translation. '
            . 'Log the exception (e.g. $this->logger->error($e->getMessage())) '
            . 'or convert it to a Result::*Failure() before continuing.';

        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-catch-without-result-translation.php'],
            [
                [$message, 19], // swallowedBareReturn(): catch with bare return
                [$message, 30], // swallowedReturnNull(): catch with return null
                [$message, 40], // swallowedFlagSet(): catch with flag set only
                // error_log() no longer counts as surfacing an error: it writes to the SAPI
                // error log, which this deployment discards. The two BootError cases just
                // above it in the fixture must NOT appear here. That is the whole point.
                [$message, 145], // swallowedViaErrorLog(): logs to a discarded stream
            ],
        );
    }

    /**
     * A namespace named as exempt is skipped, and only that namespace.
     */
    public function testSkipsAnExemptNamespace(): void
    {
        $this->analyse([__DIR__ . '/../../PHPStan/data/no-catch-without-result-translation-site.php'], []);
    }
}
