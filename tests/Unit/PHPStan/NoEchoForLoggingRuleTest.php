<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\NoEchoForLoggingRule;

/**
 * @extends RuleTestCase<NoEchoForLoggingRule>
 */
final class NoEchoForLoggingRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoEchoForLoggingRule(
            allowlistedClasses: [
                'App\Core\Logging\ConsoleSink',
                'App\Web\Http\Response',
                'App\Web\Controllers\FileStreamController',
                'App\Web\Controllers\FileSubtitleController',
                'App\Config\Cli\CliArgsParser',
                'App\MediaProcessing\Subtitles\Fixing\ConsoleReportPrinter',
            ],
            allowlistedNamespacePrefixes: [
                'App\Web\Templating',
                'App\Web\Views',
            ],
        );
    }

    public function testFlagsEchoAndPrintInAppCodeButNotAllowlistedBoundaries(): void
    {
        $message = 'Using echo/print for output is not allowed here. Inject the Logger '
            . '(App\Core\Logging\LoggerInterface) and log at the appropriate level; '
            . 'the console channel is owned by ConsoleSink. '
            . 'See CODING_STANDARDS.md "Logging".';

        // Flagged: an ordinary App\ class (echo + print); a non-allowlisted class sharing
        // a namespace with an allowlisted one (proves class-exact matching); and a
        // SubFixer plugin (proves that namespace has no blanket exemption, because
        // only ConsoleReportPrinter may echo there).
        // Every allowlisted category in the fixture. ConsoleSink, Http\Response,
        // FileStreamController, CliArgsParser, ConsoleReportPrinter and the Templating
        // subtree. And the non-App class produce no error.
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/no-echo-for-logging.php'],
            [
                [$message, 14],
                [$message, 15],
                [$message, 55],
                [$message, 110],
            ],
        );
    }
}
