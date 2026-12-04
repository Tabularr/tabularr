<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags the diagnostic-output family. The ways to emit a message that are neither the
 * injected {@see \App\Core\Logging\LoggerInterface} nor a sanctioned output boundary.
 *
 * {@see NoEchoForLoggingRule} covers `echo`/`print`, which are language constructs. This
 * covers the function-shaped siblings the same house rule names. "Never use
 * `echo`/`print`/`var_dump` for logging". Plus the two that route *around* the logger
 * entirely:
 *
 *  - `error_log()` is banned outright. It writes to whatever the SAPI decided its
 *    error log is, which is nowhere the app owns: under FrankenPHP it is the server's own
 *    stream, under `php -S` it is stderr, and under the CLI workers it can be `/dev/null`.
 *    So the line neither reaches `logs/` (the artifact operators actually paste into bug
 *    reports) nor obeys `minimum_log_level`, `--silent`, or the per-task log redirect.
 *    {@see \App\Tasks\Cli\CliTaskRunner} and `web/index.php` both record it being
 *    removed, and `bin/check-port.php` says it is banned here. Pre-boot failures, where
 *    no Logger exists yet, have their own channel: `bootError()`.
 *  - `trigger_error()` / `user_error()` hand the message to the error handler instead
 *    of to a sink, so what happens to it depends on `display_errors` and on whichever
 *    handler is installed at the time. It is also how a "log line" turns into a fatal:
 *    `E_USER_ERROR` is not catchable.
 *  - `var_dump()` / `debug_print_backtrace()`, and `print_r()` / `var_export()` in
 *    output mode, write straight to the response body or the console. In worker mode
 *    that lands in the middle of somebody's HTML.
 *
 * `print_r($x, true)` and `var_export($x, true)` return a string and are the normal way
 * to render a value into a log message, so they are flagged only when the return-mode
 * argument is absent or literally `false`.
 *
 * {@see \App\Core\Models\Result} is allowlisted for the documented `getValue()`-on-a-failure
 * tripwire: `getValue()` on a failure fires an `E_USER_WARNING` tripwire
 * (CODING_STANDARDS, Result Class). That is not a log line. It must fire regardless
 * of log threshold, because it marks a contract violation in the caller. The second
 * entry is a stream wrapper whose job is to reproduce the Drive filesystem's hazard: a
 * read that fails and raises a PHP warning while doing it.
 *
 * Both are allowlisted for `trigger_error` only. An exemption is for the one call a
 * class needs; granting it the rest of the family is how an `error_log()` ends up
 * somewhere nobody would look.
 *
 * @implements Rule<FuncCall>
 */
final class NoDiagnosticOutputRule implements Rule
{
    /**
     * Function => the sentence explaining what to do instead.
     *
     * @var array<string, string>
     */
    private const array BANNED = [
        'error_log' => 'it writes to the SAPI error log, which is not logs/ and ignores '
            . 'minimum_log_level, --silent and the per-task log redirect — inject LoggerInterface, '
            . 'or use bootError() if this runs before a Logger exists',
        'trigger_error' => 'it hands the message to the error handler rather than to a sink — '
            . 'inject LoggerInterface and log at the level you mean',
        'user_error' => 'it hands the message to the error handler rather than to a sink — '
            . 'inject LoggerInterface and log at the level you mean',
        'var_dump' => 'it writes straight to the output stream — build the string and log it',
        'debug_print_backtrace' => 'it writes straight to the output stream — '
            . 'use LoggerInterface::logThrowable(), or debug_backtrace() and log the result',
    ];

    /**
     * Functions that are fine in return mode and forbidden in output mode, mapped to the
     * position of the argument that selects return mode.
     *
     * @var array<string, int>
     */
    private const array RETURN_MODE_ARGUMENT = [
        'print_r' => 1,
        'var_export' => 1,
    ];

    /**
     * @param array<string, list<string>> $allowlistedClasses Class => the functions it may
     *        call. Per-function, not per-class: `Result` needs `trigger_error()` for its
     *        documented tripwire and has no business calling `error_log()`, and a blanket
     *        exemption would hand it. And the stream wrapper. The whole family for free.
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FuncCall);

        if (!$node->name instanceof Name) {
            return [];
        }

        $name = strtolower($scope->resolveName($node->name));

        $reason = self::BANNED[$name] ?? null;
        if ($reason === null) {
            if (!isset(self::RETURN_MODE_ARGUMENT[$name]) || $this->returnsItsOutput($node, $name)) {
                return [];
            }

            $reason = 'without its return-mode argument it writes straight to the output stream — '
                . 'pass true and log the returned string';
        }

        $callerClass = $scope->getClassReflection()?->getName();
        if ($callerClass !== null && \in_array($name, $this->allowlistedClasses[$callerClass] ?? [], true)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Calling %s() is not allowed: %s. See CODING_STANDARDS.md "Logging".',
                $name,
                $reason,
            ))
                ->identifier('logging.diagnosticOutput')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /**
     * True when the call passes a literal `true` in the return-mode position. The shape
     * that renders a value into a string for a log message rather than printing it.
     */
    private function returnsItsOutput(FuncCall $node, string $name): bool
    {
        $argument = $node->getArgs()[self::RETURN_MODE_ARGUMENT[$name]] ?? null;
        if ($argument === null) {
            return false;
        }

        return $argument->value instanceof ConstFetch
            && strtolower($argument->value->name->toString()) === 'true';
    }
}
