<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use Tests\PHPStan\Rules\ShellArgumentMustUseCommandLineRule;

/**
 * @extends RuleTestCase<ShellArgumentMustUseCommandLineRule>
 */
final class ShellArgumentMustUseCommandLineRuleTest extends RuleTestCase
{
    private const string MESSAGE_TAIL
        = '() must not be used to build a command. On Windows it replaces "%", "!" and \'"\' '
        . 'with SPACES, so a media file named "Airplane!.srt" or "Movie 100%.mkv" gets a path '
        . 'that does not exist — and the failure is silent. Build an App\\Core\\Process\\CommandLine '
        . 'and pass its argv() to proc_open(), which bypasses cmd.exe. If this call site genuinely '
        . 'cannot use argv, say why in its docblock and add the class to the rule\'s allowlist in '
        . 'phpstan.neon.';

    protected function getRule(): Rule
    {
        return new ShellArgumentMustUseCommandLineRule(
            allowlistedClasses: [
                'Tests\\PHPStan\\data\\AllowedShellStringBuilder',
            ],
        );
    }

    public function testFlagsShellEscapingOutsideTheAllowlist(): void
    {
        $this->analyse(
            [__DIR__ . '/../../PHPStan/data/shell-argument-must-use-command-line.php'],
            [
                ['escapeshellarg' . self::MESSAGE_TAIL, 12],
                ['escapeshellcmd' . self::MESSAGE_TAIL, 17],
            ],
        );
    }
}
