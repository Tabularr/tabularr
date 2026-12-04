<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayItem;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Flags HTMX/API error responses that are sent to the client without any
 * server-side logging. So the error is invisible in the logs.
 *
 * Detected (flagged):
 *   public function doThing(): Response {
 *       return ApiResponder::error('Something went wrong', 500);
 *       // ← no logger call anywhere in this method
 *   }
 *
 *   public function doThing(): Response {
 *       return Response::json(['ok' => false, 'error' => 'Not found'], 404);
 *       // ← no logger call anywhere in this method
 *   }
 *
 * Accepted (not flagged). The method has at least one log call before the error:
 *   public function doThing(): Response {
 *       $this->logger->warning('Something went wrong');
 *       return ApiResponder::error('Something went wrong', 500);
 *   }
 *
 * Recognized log calls:
 *   - $this->logger->warning(...) / ->error(...) / ->info(...) etc.
 *   - $this->resultHandler->log(...)
 *   - $result->log($this->resultHandler, ...)
 *   - Logger::error(...) static calls
 *   - trigger_error(...)
 *
 * `error_log(...)` is NOT accepted. It is banned repo-wide (see
 * {@see \Tests\Unit\Core\Logging\NoErrorLogInSourceTest}): PHP routes it to the SAPI
 * error log, which this deployment discards, so it would satisfy this rule while
 * leaving the error payload unexplained anywhere anybody would actually look.
 *
 * Any log call earlier in the method (by source position) satisfies the rule
 * for every error payload that appears after it.
 *
 * @implements Rule<FunctionLike>
 */
final class ErrorPayloadMustBeLoggedRule implements Rule
{
    /** Method/function simple names that count as "a log call". */
    private const array LOG_CALL_NAMES = [
        'debug', 'verbose', 'info', 'notice', 'warning', 'warn', 'error',
        'critical', 'alert', 'emergency', 'log', 'exceptionhandler', 'logexception',
        'trigger_error', 'syslog',
    ];

    /**
     * @param string[] $allowlistedClasses FQCNs where error-payload
     *   construction without logging is expected (e.g. the ApiResponder
     *   helper itself, the global WebKernel error handler).
     * @param string[] $allowlistedPrefixes FQCN prefixes to skip entirely
     *   (e.g. 'Tests\\' for test classes that exercise error-payload helpers).
     * @param string[] $entryPointPaths Directories ('web', 'bin') whose
     *   file-scope scripts are exempt. See {@see EntryPointScope}.
     */
    public function __construct(
        private readonly array $allowlistedClasses = [],
        private readonly array $allowlistedPrefixes = [],
        private readonly array $entryPointPaths = [],
    ) {}

    public function getNodeType(): string
    {
        return FunctionLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        \assert($node instanceof FunctionLike);

        // Skip allowlisted classes (e.g. ApiResponder itself, WebKernel error handlers).
        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && $this->isAllowlisted($classReflection->getName())) {
            return [];
        }

        // Application entry points have no injected logger for this rule to find:
        // web/index.php's catastrophic-failure branch is reached precisely when the
        // container could not be built, and it reports through BootError before sending
        // its 500. See {@see EntryPointScope} for why this is keyed on the file's
        // directory and not on "has no enclosing class". src/Web/Views/*.php are file
        // scope too, and they are application code.
        if ($classReflection === null && EntryPointScope::matches($scope, $this->entryPointPaths)) {
            return [];
        }

        $stmts = $node->getStmts();
        if ($stmts === null) {
            return [];
        }

        $finder = new NodeFinder();

        // 1) Find every error-payload call in this method.
        $errorPayloadCalls = $finder->find($stmts, fn(Node $n): bool => $this->isErrorPayloadCall($n));
        if ($errorPayloadCalls === []) {
            return [];
        }

        // 2) Find every log call in this method and record its position.
        $logCalls = $finder->find($stmts, fn(Node $n): bool => $this->isLogCall($n));

        // 3) Determine the earliest log-call position.  If no log call exists
        //    in the entire method, every error payload is flagged.
        $earliestLogPos = $this->earliestPosition($logCalls);

        // 4) Flag every error-payload call that appears before the earliest log.
        $errors = [];
        foreach ($errorPayloadCalls as $errorNode) {
            $errorPos = $this->nodePosition($errorNode);
            if ($errorPos === null) {
                continue;
            }
            if ($earliestLogPos === null || $errorPos < $earliestLogPos) {
                $message = $this->extractErrorMessage($errorNode);
                $desc = $message !== null
                    ? sprintf('Error payload sent to client without logging: "%s".', $message)
                    : 'Error payload sent to client without logging.';
                $desc .= ' Add a $this->logger->warning(...) (or ->error()) call before the error '
                    . 'response so the error is visible in server logs.';

                $errors[] = RuleErrorBuilder::message($desc)
                    ->identifier('api.errorPayloadNotLogged')
                    ->line($errorNode->getStartLine())
                    ->build();
            }
        }

        return $errors;
    }

    // ----------------------------------------------------------------
    // Detection helpers
    // ----------------------------------------------------------------

    /**
     * True when the node is a call that sends an error to the client:
     *   - ApiResponder::error(...)
     *   - Response::json(['ok' => false, 'error' => ..., ...], ...)
     */
    private function isErrorPayloadCall(Node $n): bool
    {
        if ($n instanceof StaticCall
            && $n->class instanceof Name
            && $n->name instanceof Identifier
        ) {
            $className = $n->class->getLast();
            $methodName = $n->name->toString();

            // ApiResponder::error('message', ...)
            if (strtolower($className) === 'apiresponder' && strtolower($methodName) === 'error') {
                return true;
            }

            // Response::json(['ok' => false, 'error' => ..., ...], ...)
            if (strtolower($className) === 'response' && strtolower($methodName) === 'json') {
                return $this->arrayHasErrorKey($n->getArgs());
            }
        }

        return false;
    }

    /**
     * True when the Response::json() argument array contains an 'error' key.
     *
     * @param Arg[] $args
     */
    private function arrayHasErrorKey(array $args): bool
    {
        foreach ($args as $arg) {
            $val = $arg->value;
            if (!$val instanceof Array_) {
                continue;
            }
            foreach ($val->items as $item) {
                if (!$item instanceof ArrayItem) {
                    continue;
                }
                $key = $item->key;
                if ($key instanceof String_ && $key->value === 'error') {
                    // Only flag when the error value is not null.
                    $errorVal = $item->value;
                    if ($errorVal instanceof Node\Expr\ConstFetch) {
                        $constName = strtolower($errorVal->name->getLast());
                        if ($constName === 'null') {
                            return false; // ApiResponder::ok() sets 'error' => null. Skip it
                        }
                    }
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * True when the node is any recognized log call.
     *
     * Excludes ApiResponder::error() and Response::json(). Even though
     * "error" matches a log-call name, those are error-payload calls, not
     * log calls.
     */
    private function isLogCall(Node $n): bool
    {
        // Never treat an error-payload call as a log call.
        if ($this->isErrorPayloadCall($n)) {
            return false;
        }

        if ($n instanceof MethodCall || $n instanceof StaticCall) {
            if (!$n->name instanceof Identifier) {
                return false;
            }
            $methodName = strtolower($n->name->toString());

            // Any call whose simple name is a known log level.
            if (\in_array($methodName, self::LOG_CALL_NAMES, true)) {
                return true;
            }
        }

        if ($n instanceof FuncCall && $n->name instanceof Name) {
            $funcName = strtolower($n->name->getLast());
            if (\in_array($funcName, self::LOG_CALL_NAMES, true)) {
                return true;
            }
        }

        return false;
    }

    // ----------------------------------------------------------------
    // Position helpers
    // ----------------------------------------------------------------

    /**
     * Return the earliest start position from a list of nodes, or null if
     * the list is empty or no node has a valid position.
     *
     * @param Node[] $nodes
     */
    private function earliestPosition(array $nodes): ?int
    {
        $best = null;
        foreach ($nodes as $node) {
            $pos = $this->nodePosition($node);
            if ($pos !== null && ($best === null || $pos < $best)) {
                $best = $pos;
            }
        }
        return $best;
    }

    /**
     * Return a node's start file position (byte offset), falling back to
     * a synthetic value from the start line when the parser didn't record it.
     */
    private function nodePosition(Node $node): ?int
    {
        $pos = $node->getStartFilePos();
        if ($pos >= 0) {
            return $pos;
        }
        // Fallback: use line number (multiply to keep ordering roughly correct).
        $line = $node->getStartLine();
        return $line > 0 ? $line * 1000 : null;
    }

    // ----------------------------------------------------------------
    // Message extraction (for a more descriptive error)
    // ----------------------------------------------------------------

    /**
     * Try to extract a human-readable error message from the error-payload call.
     */
    private function extractErrorMessage(Node $node): ?string
    {
        // ApiResponder::error($message, ...). First argument is the message.
        if ($node instanceof StaticCall) {
            $args = $node->getArgs();
            if ($args !== [] && $args[0]->value instanceof String_) {
                return $args[0]->value->value;
            }
        }

        // Response::json(['ok' => false, 'error' => ..., ...])
        if ($node instanceof StaticCall) {
            foreach ($node->getArgs() as $arg) {
                $val = $arg->value;
                if (!$val instanceof Array_) {
                    continue;
                }
                foreach ($val->items as $item) {
                    if (!$item instanceof ArrayItem) {
                        continue;
                    }
                    if ($item->key instanceof String_ && $item->key->value === 'error'
                        && $item->value instanceof String_
                    ) {
                        return $item->value->value;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param string $className Fully-qualified class name from the scope.
     */
    private function isAllowlisted(string $className): bool
    {
        foreach ($this->allowlistedClasses as $allowed) {
            if ($className === $allowed) {
                return true;
            }
        }
        foreach ($this->allowlistedPrefixes as $prefix) {
            if (str_starts_with($className, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
