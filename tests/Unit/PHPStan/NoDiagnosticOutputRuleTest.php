<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoDiagnosticOutputRule;

/**
 * @extends RuleTestCase<NoDiagnosticOutputRule>
 */
final class NoDiagnosticOutputRuleTest extends RuleTestCase
{
    private const string HANDLER = 'it hands the message to the error handler rather than to a sink — '
        . 'inject LoggerInterface and log at the level you mean';

    private const string OUTPUT_MODE = 'without its return-mode argument it writes straight to the '
        . 'output stream — pass true and log the returned string';

    private const string ERROR_LOG_REASON = 'it writes to the SAPI error log, which is not logs/ '
        . 'and ignores minimum_log_level, --silent and the per-task log redirect — inject '
        . 'LoggerInterface, or use bootError() if this runs before a Logger exists';

    private const string OUTPUT_STREAM_REASON = 'it writes straight to the output stream — build the '
        . 'string and log it';

    protected function getRule(): Rule
    {
        // Per function, not per class. The shape the real config uses for `Result` and
        // the Drive-filesystem stream wrapper.
        return new NoDiagnosticOutputRule([
            'Tests\PHPStan\data\DiagnosticOutput\ClassAllowlistedForOneFunction' => ['trigger_error'],
        ]);
    }

    public function testFlagsTheDiagnosticOutputFamilyButNotReturnModeRendering(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-diagnostic-output.php'],
            [
                [$this->message('error_log', self::ERROR_LOG_REASON), 18],
                [$this->message('trigger_error', self::HANDLER), 19],
                [$this->message('user_error', self::HANDLER), 20],
                [$this->message('var_dump', self::OUTPUT_STREAM_REASON), 21],
                [$this->message('debug_print_backtrace', 'it writes straight to the output stream — '
                    . 'use LoggerInterface::logThrowable(), or debug_backtrace() and log the '
                    . 'result'), 22],

                // print_r()/var_export() in OUTPUT mode: no second argument, and an
                // explicit `false`. Their return-mode uses further down are not flagged.
                [$this->message('print_r', self::OUTPUT_MODE), 34],
                [$this->message('var_export', self::OUTPUT_MODE), 35],
                [$this->message('print_r', self::OUTPUT_MODE), 36],

                // The allowlist is per FUNCTION: this class may raise E_USER_WARNING
                // (line 51, not reported) and may not do anything else in the family.
                [$this->message('error_log', self::ERROR_LOG_REASON), 54],
                [$this->message('var_dump', self::OUTPUT_STREAM_REASON), 55],
            ],
        );
    }

    private function message(string $function, string $reason): string
    {
        return \sprintf(
            'Calling %s() is not allowed: %s. See CODING_STANDARDS.md "Logging".',
            $function,
            $reason,
        );
    }
}
