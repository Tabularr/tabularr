<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags a catch block that swallows the caught exception without either logging
 * it or converting it into a {@see \App\Core\Models\Result} failure.
 *
 * A catch block that does nothing with the exception. No log call, no throw,
 * no `Result::*Failure()`. Silently discards an error that should be surfaced
 * to the user. This rule catches the inverse of the throw-side enforcement
 * done by {@see NoThrowOutsideBootstrapRule}: exceptions caught at the boundary
 * must be translated, not eaten.
 *
 * Allowed (not flagged). The catch block does at least one of:
 *   - Throws (re-throw, or throw a new exception)
 *   - Calls a log/logging method (logger, trigger_error, etc.)
 *   - Calls {@see \App\Core\Logging\BootError}. The dependency-free logging floor for
 *     paths where no Logger is reachable. `BootError::capture()` has no "log" in its
 *     name, so it needs naming explicitly; without that, the one correct thing to do in
 *     a pre-container catch reads to this rule as swallowing.
 *   - Returns or creates a `Result::*Failure(...)`
 *
 * Flagged:
 *   catch (\Throwable $e) {
 *       return;                           // swallowed. No surface
 *   }
 *   catch (\Throwable $e) {
 *       $this->flag = true;               // swallowed. No log/throw/Result
 *   }
 *
 * @implements Rule<Catch_>
 */
final class NoCatchWithoutResultTranslationRule implements Rule
{
    /**
     * Names that never count as surfacing an error, whatever they look like.
     *
     * `error_log` is banned repo-wide (see {@see \Tests\Unit\Core\Logging\NoErrorLogInSourceTest})
     * because PHP routes it to the SAPI error log, which this deployment sends to
     * /dev/null. Accepting it here would let a catch look handled while surfacing the
     * error nowhere at all. The worst of both, since it also reads as handled in review.
     */
    private const array DENIED_CALL_NAMES = ['error_log'];

    /** Method/function simple names that count as "the error was surfaced". */
    private const array LOG_CALL_NAMES = [
        'debug', 'verbose', 'info', 'notice', 'warning', 'warn', 'error',
        'critical', 'alert', 'emergency', 'log', 'exceptionhandler', 'logexception',
        'trigger_error', 'syslog',
    ];

    /** The dependency-free logging floor; every call on it surfaces the error. */
    private const string BOOT_ERROR_CLASS = 'BootError';

    /**
     * @param string[] $entryPointPaths Directories ('web', 'bin') whose
     *   file-scope scripts are exempt. See {@see EntryPointScope}.
     * @param string[] $exemptNamespaces Namespaces of a separate program with neither a
     *   logger nor a Result, such as the website's `Site`.
     */
    public function __construct(
        private readonly array $entryPointPaths = [],
        private readonly array $exemptNamespaces = [],
    ) {}

    public function getNodeType(): string
    {
        return Catch_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof Catch_);

        // Application entry points run before (or instead of) the container, so the two
        // things this rule accepts as "surfaced". An injected logger and a Result. Are
        // both unavailable to them. bin/render-caddyfile.php reports to STDERR and
        // exits(1), which is the CLI equivalent and genuinely not a swallow. Note what is
        // NOT being blessed: a bare fwrite(STDERR) stays a swallow everywhere else,
        // because a systemd unit with StandardError=null sends it to /dev/null. See
        // {@see EntryPointScope} for why this is keyed on the file's directory.
        if ($scope->getClassReflection() === null && EntryPointScope::matches($scope, $this->entryPointPaths)) {
            return [];
        }

        $namespace = $scope->getNamespace() ?? '';
        foreach ($this->exemptNamespaces as $exempt) {
            if ($namespace === $exempt || str_starts_with($namespace, $exempt . '\\')) {
                return [];
            }
        }

        if ($this->catchSurfacesError($node->stmts)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'Caught exception is silently swallowed without logging or Result translation. '
                . 'Log the exception (e.g. $this->logger->error($e->getMessage())) '
                . 'or convert it to a Result::*Failure() before continuing.',
            )
                ->identifier('catch.swallowedException')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /**
     * True when any statement in the catch body logs, throws, or returns/creates
     * a Result failure. I.e. the exception is surfaced rather than swallowed.
     *
     * @param Node\Stmt[] $stmts
     */
    private function catchSurfacesError(array $stmts): bool
    {
        $finder = new NodeFinder();

        return $finder->findFirst($stmts, function (Node $n): bool {
            // Re-throw or throw a new exception. Explicitly surfacing the error.
            if ($n instanceof Throw_) {
                return true;
            }

            $name = $this->callSimpleName($n);

            // Checked BEFORE the name heuristics below, which would otherwise accept it
            // twice over: 'error_log' is in no allowlist any more, but it does contain
            // "log". Removing it from a list is not enough to reject it.
            if ($name !== null && in_array($name, self::DENIED_CALL_NAMES, true)) {
                return false;
            }

            if ($name !== null && (in_array($name, self::LOG_CALL_NAMES, true) || str_contains($name, 'log'))) {
                return true;
            }

            if (!$n instanceof StaticCall || !$n->class instanceof Name) {
                return false;
            }

            // BootError::capture(...) / BootError::log(...). Writes the exception to
            // app.log, the per-process log and stderr without needing a container.
            if ($n->class->getLast() === self::BOOT_ERROR_CLASS) {
                return true;
            }

            // Result::databaseFailure(...) / any Result::*Failure(...) static call
            // (e.g. Result::failure(...), Result::invalidJsonFailure(...)).
            return strtolower($n->class->getLast()) === 'result'
                && $n->name instanceof Identifier
                && str_ends_with(strtolower($n->name->toString()), 'failure');
        }) !== null;
    }

    /**
     * Returns the lowercased simple name when $n is a callable node whose
     * callee name is directly available, or null otherwise.
     */
    private function callSimpleName(Node $n): ?string
    {
        if (($n instanceof MethodCall || $n instanceof StaticCall) && $n->name instanceof Identifier) {
            return strtolower($n->name->toString());
        }
        if ($n instanceof FuncCall && $n->name instanceof Name) {
            return strtolower($n->name->getLast());
        }
        return null;
    }
}
