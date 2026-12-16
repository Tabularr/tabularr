<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\InterpolatedStringPart;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Flags a path written into a log message or a `Result` message without
 * {@see \App\Core\Logging\LogText::path()}. A log message is the message of a logger's call or of a
 * static log writer such as `BootError::log()`.
 *
 * Tabularr stores a path with forward slashes, so a Windows path written plainly shows as
 * `C:/media/TV` where Settings shows `C:\media\TV`, and a message that names a second path through
 * `LogText::path()` mixes both kinds in one line. `LogText::path()` writes a Windows path with
 * backslashes and isolates each right-to-left name, so the words around it keep their order.
 *
 * A path is a `string` to the type system, so the rule reads names, as
 * {@see LoggedUrlMustBeRedactedRule} does: a variable, a property, an array key, or a method named
 * for a path (`$path`, `$titlePath`, `$file_path`, `->path`, `['path']`, `->getPathname()`, a name
 * ending in Path, Paths, Dir, Directory, Folder, or Folders), `dirname()`, `realpath()`, and the
 * methods of `PathNormalizer` that answer a path, `forDisplay()` among them, because it leaves a
 * right-to-left name unisolated. It
 * follows the value through concatenation, an interpolated string, `sprintf()`, `vsprintf()`,
 * `implode()`, a ternary, `??`, a string cast, and `rtrim()`, `trim()`, and `ltrim()`, and stops at
 * any other call, whose answer is not the path. It cannot see a path held under another name, such
 * as `$source`, `$target`, `$file`, or `$name`, a message built in a variable before the call, or
 * a path a helper writes into the text it returns.
 *
 * @implements Rule<Node\Expr\CallLike>
 */
final class LoggedPathMustUseLogTextRule implements Rule
{
    /** Logger methods that write their message somewhere durable. */
    private const array LOG_METHODS = [
        'debug', 'verbose', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency', 'log',
    ];

    /**
     * Names that hold a path: whole words in any case (`$path`, `$dir`, `$file_path`), and a camel
     * suffix with its capital (`$titlePath`, `$libraryFolders`), so `$xpath` is not one.
     */
    private const string PATH_NAME_PATTERN = '/(?i:(?:^|_)(?:path|paths|dir|dirs|directory|directories|folder|folders|pathname)$)|(?:[a-z0-9](?:Path|Paths|Dir|Dirs|Directory|Directories|Folder|Folders|Pathname)$)/';

    /** Calls whose answer is a path when their first argument is one, followed into that argument. */
    private const array PASSES_A_PATH = ['rtrim', 'ltrim', 'trim'];

    /** Calls whose answer is a path, whatever their argument is named. */
    private const array MAKES_A_PATH = ['dirname', 'realpath'];

    /** Calls that join their arguments into the text, followed into every argument. */
    private const array JOINS = ['sprintf', 'vsprintf', 'implode', 'join'];

    /** The methods of the path normalizer whose answer is a path. */
    private const array NORMALIZER_PATHS = ['normalize', 'tounix', 'fordisplay', 'striptrailingslash', 'join', 'collapsetraversal', 'composed', 'asgiven'];

    private const string NORMALIZER_CLASS = 'App\\Core\\Utils\\PathNormalizer';

    /**
     * @param list<string> $loggerInterfaces FQCNs whose methods count as logging.
     * @param list<string> $resultClasses FQCNs whose static factories carry a logged message.
     * @param list<string> $allowlistedClasses FQCNs exempt from the rule.
     * @param list<string> $staticLogClasses FQCNs whose static methods write their `message` to a log, such as BootError.
     * @param list<string> $exemptNamespaces Namespace prefixes exempt from the rule, such as the tests', whose doubles' messages nobody reads.
     */
    public function __construct(
        private readonly array $loggerInterfaces = [],
        private readonly array $resultClasses = [],
        private readonly array $allowlistedClasses = [],
        private readonly array $exemptNamespaces = [],
        private readonly array $staticLogClasses = [],
    ) {}

    public function getNodeType(): string
    {
        return Node\Expr\CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof MethodCall && !$node instanceof StaticCall) {
            return [];
        }
        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null && \in_array($classReflection->getName(), $this->allowlistedClasses, true)) {
            return [];
        }
        $namespace = ($scope->getNamespace() ?? '') . '\\';
        if (\array_any($this->exemptNamespaces, static fn(string $prefix): bool => \str_starts_with($namespace, $prefix))) {
            return [];
        }
        $message = $this->messageOf($node, $scope);
        if ($message === null || !$this->holdsAPlainPath($message, $scope)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'A path is written into a log or Result message without LogText::path(), so a Windows path '
                . 'shows with forward slashes. Write it as LogText::path($path). See App\\Core\\Logging\\LogText::path().',
            )
                ->identifier('logging.plainPath')
                ->line($node->getStartLine())
                ->build(),
        ];
    }

    /**
     * The message argument of a logger call or a `Result` factory, by the parameter's name
     * `message`, or null for any other call.
     */
    private function messageOf(MethodCall|StaticCall $node, Scope $scope): ?Expr
    {
        if (!$node->name instanceof Identifier) {
            return null;
        }
        $method = $node->name->toString();
        if ($node instanceof StaticCall) {
            if (!$node->class instanceof Name || !\in_array($scope->resolveName($node->class), [...$this->resultClasses, ...$this->staticLogClasses], true)) {
                return null;
            }
            $type = new ObjectType($scope->resolveName($node->class));
        } else {
            if (!\in_array(\strtolower($method), self::LOG_METHODS, true)) {
                return null;
            }
            $type = $scope->getType($node->var);
            if (!\array_any($this->loggerInterfaces, static fn(string $logger): bool => (new ObjectType($logger))->isSuperTypeOf($type)->yes())) {
                return null;
            }
        }
        if (!$type->hasMethod($method)->yes()) {
            return null;
        }
        $parameters = $type->getMethod($method, $scope)->getOnlyVariant()->getParameters();
        $position = null;
        foreach ($parameters as $index => $parameter) {
            if ($parameter->getName() === 'message') {
                $position = $index;
            }
        }
        if ($position === null) {
            return null;
        }
        foreach ($node->getArgs() as $index => $arg) {
            if ($arg->name !== null ? $arg->name->toString() === 'message' : $index === $position) {
                return $arg->value;
            }
        }

        return null;
    }

    /** Whether the expression writes a path into the text without `LogText::path()`. */
    private function holdsAPlainPath(Node $node, Scope $scope): bool
    {
        return match (true) {
            $node instanceof Variable => \is_string($node->name) && self::isPathName($node->name) && self::mayBeText($node, $scope),
            $node instanceof PropertyFetch, $node instanceof NullsafePropertyFetch => $node->name instanceof Identifier && self::isPathName($node->name->toString()) && self::mayBeText($node, $scope),
            $node instanceof ArrayDimFetch => $node->dim instanceof String_ && self::isPathName($node->dim->value) && self::mayBeText($node, $scope),
            $node instanceof MethodCall, $node instanceof NullsafeMethodCall => $node->name instanceof Identifier && self::isPathMethod($node->name->toString()) && self::mayBeText($node, $scope),
            $node instanceof StaticCall => $node->class instanceof Name && $node->name instanceof Identifier
                && $scope->resolveName($node->class) === self::NORMALIZER_CLASS && \in_array(\strtolower($node->name->toString()), self::NORMALIZER_PATHS, true),
            $node instanceof FuncCall => $this->callHoldsAPlainPath($node, $scope),
            $node instanceof Concat => $this->holdsAPlainPath($node->left, $scope) || $this->holdsAPlainPath($node->right, $scope),
            $node instanceof InterpolatedString => \array_any($node->parts, fn(Node $part): bool => !$part instanceof InterpolatedStringPart && $this->holdsAPlainPath($part, $scope)),
            $node instanceof Ternary => ($node->if !== null && $this->holdsAPlainPath($node->if, $scope)) || $this->holdsAPlainPath($node->else, $scope),
            $node instanceof Coalesce => $this->holdsAPlainPath($node->left, $scope) || $this->holdsAPlainPath($node->right, $scope),
            $node instanceof Cast\String_ => $this->holdsAPlainPath($node->expr, $scope),
            default => false,
        };
    }

    private function callHoldsAPlainPath(FuncCall $node, Scope $scope): bool
    {
        if (!$node->name instanceof Name) {
            return false;
        }
        $function = \strtolower($node->name->toString());
        $args = \array_values(\array_filter($node->getArgs(), static fn(mixed $arg): bool => $arg instanceof Arg));

        return match (true) {
            \in_array($function, self::MAKES_A_PATH, true) => true,
            \in_array($function, self::PASSES_A_PATH, true) => $args !== [] && $this->holdsAPlainPath($args[0]->value, $scope),
            \in_array($function, self::JOINS, true) => \array_any($args, fn(Arg $arg): bool => $this->holdsAPlainPath($arg->value, $scope)),
            default => false,
        };
    }

    /**
     * Whether the value may be text, so a count named for paths, such as `$removedDirs` or
     * `getUnmatchedPaths()`, is not one.
     */
    private static function mayBeText(Expr $node, Scope $scope): bool
    {
        $type = $scope->getType($node);

        return !$type->isInteger()->yes() && !$type->isFloat()->yes() && !$type->isBoolean()->yes();
    }

    private static function isPathName(string $name): bool
    {
        return \preg_match(self::PATH_NAME_PATTERN, $name) === 1;
    }

    /** A getter named for a path, such as `getPath()`, `getPathname()`, `titlePath()`, or `path()`. */
    private static function isPathMethod(string $name): bool
    {
        return self::isPathName(\preg_replace('/^get(?=[A-Z])/', '', $name) ?? $name) || \preg_match('/^get(?:Path|Pathname|Dir|Directory|Folder)s?$/i', $name) === 1;
    }
}
