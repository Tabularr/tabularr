<?php

declare(strict_types=1);

namespace Tests\PHPStan\Collectors;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use Tests\PHPStan\Rules\RequestInputMustUseRequestJsonRule;
use Tests\PHPStan\Rules\SourceTree;

/**
 * Gathers the facts {@see RequestInputMustUseRequestJsonRule} follows a value read from a request
 * by: which variables take such a value or another variable, which JSON decodes and which calls
 * a variable reaches, and which variables are a function's parameters.
 *
 * A value is read from a request when it is the result of a method of `App\Web\Http\Request`, or
 * one of the superglobals a request fills, such as `$_GET`. It stays that value through an
 * assignment, a list taken apart into variables, a `foreach`, an array offset, a concatenation,
 * a `??`, a cast, and the functions that only reshape text, such as `trim()` and `strtr()`. An
 * argument given by its parameter's name is followed as one given in its place.
 *
 * A property is followed by its declaring class and name, written as the variable
 * `@prop:Class::name` in every function, so a value one method keeps in a property and another
 * method reads stays the same value, and a promoted parameter of a public constructor sets its property. A
 * call to a method is followed through its return value: the variable `@ret:Class::method` holds
 * what the method returns of the values it reads itself, and a variable made for the call holds
 * what it returns of an argument, which the rule decides once it knows which parameters reach the
 * method's return. Only a property and a return typed as text are followed, because JSON is
 * decoded from text and anything else, such as a `Result` or an array of rows, holds many values.
 * A parameter typed as a number is not followed either, because a number carries no JSON, so a row
 * found by an id from the request is not followed, and neither is the result of a function that
 * is not a text function.
 *
 * Each fact is keyed by the function it is in, `Class::method`. A closure shares the key of the
 * function around it, because it shares that function's variable names, but a `return` in a
 * closure is the closure's own and not the function's.
 *
 * Each node's facts are kept as one line of JSON, which {@see self::facts()} reads back, because
 * PHPStan keeps what a collector returns in its result cache, and {@see self::encode()} says why.
 *
 * Every fact holds every key, and a key that does not apply to its kind is empty. The kinds are
 * `params`, whose `vars` are the parameters typed as a number; `flow` from `vars` to `to`; `sink`,
 * a decode of `vars`; `call`, `vars` passed as argument `arg` of `callee`; `propset`, the property
 * `to` set from `vars`; `return`, a function that returns `vars`; and `retarg`, the variable `to`
 * made for a call of `callee`, which holds `vars` when `callee` returns its argument `arg`.
 *
 * `whole` says whether the value is the one read, as it came or reshaped by a text function,
 * rather than text built around it, such as a sentence that names it. Variables follow both, as
 * they always did, but a property, a return, and an argument handed on follow only a whole value,
 * because JSON is decoded from a value as it came, and a message that names a request's file path
 * is no such value.
 *
 * @phpstan-type Fact array{kind: string, fn: string, file: string, line: int, to: string, vars: list<string>, direct: bool, callee: string, arg: int, params: array<string, int>, as: list<string>, whole: bool}
 * @implements Collector<Node, string>
 */
final class RequestInputFlowCollector implements Collector
{
    public const string REQUEST_CLASS = 'App\\Web\\Http\\Request';

    public const string JSON_CLASS = 'App\\Core\\Utils\\Json';

    /** The methods of {@see self::JSON_CLASS} that decode their first argument. */
    public const array JSON_DECODERS = ['decodevalue', 'decodestored', 'decodearrayorempty', 'decodestoredarrayorempty', 'decodeobjectorempty'];

    /** The classes whose own decodes are the boundary: the shared decoder and the one for request input. */
    public const array BOUNDARY_FILES = ['Core/Utils/Json.php', 'Core/Http/RequestJson.php'];

    /** Functions whose result is their first argument's text, reshaped, so the value stays the same input. */
    private const array PASS_THROUGH_FUNCTIONS = [
        'trim', 'ltrim', 'rtrim', 'strval', 'base64_decode', 'urldecode', 'rawurldecode', 'mb_convert_encoding',
        'substr', 'strtolower', 'stripslashes',
    ];

    /**
     * Functions that replace text, whose result holds the text of any of their arguments: the subject,
     * and what it is replaced with.
     */
    private const array REPLACING_FUNCTIONS = ['strtr', 'str_replace', 'str_ireplace', 'preg_replace'];

    /**
     * The name of the parameter that takes the text, for `json_decode()` and for each function above
     * whose text is not its first parameter named `string`, so an argument given by that name is
     * followed as one given in its place. A parameter named `subject` is the third.
     */
    private const array TEXT_PARAMETERS = ['strval' => 'value', 'json_decode' => 'json', 'str_replace' => 'subject', 'str_ireplace' => 'subject', 'preg_replace' => 'subject'];

    /** The superglobals a request fills. */
    private const array REQUEST_SUPERGLOBALS = ['_GET', '_POST', '_REQUEST', '_COOKIE', '_FILES'];

    /** @var list<Fact> The facts an expression gives along the way, such as the variable made for a call. */
    private array $pending = [];

    /** Static helpers that hand back the value they were given, typed or reshaped. */
    private const array PASS_THROUGH_CLASSES = ['App\\Core\\Utils\\Cast', 'App\\Core\\Utils\\RowCast', self::JSON_CLASS];

    public function __construct(
        private readonly ReflectionProvider $reflectionProvider,
        private readonly bool $sourceOnly = true,
    ) {}

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): ?string
    {
        $path = SourceTree::relativePath($scope->getFile());
        if ($this->sourceOnly && $path === null) {
            return null;
        }
        $boundary = $path !== null && in_array($path, self::BOUNDARY_FILES, true);
        if ($node instanceof Node\Stmt\ClassMethod) {
            return $boundary ? null : self::encode($this->parameters($node, $scope));
        }
        $fn = self::functionKey($scope);
        if ($fn === null) {
            return null;
        }
        $this->pending = [];
        $facts = match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp, $node instanceof Expr\AssignRef => $this->assignment($node, $scope, $fn),
            $node instanceof Node\Stmt\Foreach_ => $this->iteration($node, $scope, $fn),
            $node instanceof Expr\StaticCall, $node instanceof Expr\FuncCall, $node instanceof Expr\MethodCall,
            $node instanceof Expr\NullsafeMethodCall, $node instanceof Expr\New_ => $boundary ? [] : $this->call($node, $scope, $fn),
            $node instanceof Node\Stmt\Return_ => $boundary || $scope->isInAnonymousFunction() ? [] : $this->returned($node, $scope, $fn),
            default => [],
        };
        $facts = [...$facts, ...$this->pending];
        $this->pending = [];

        return $facts === [] ? null : self::encode($facts);
    }

    /** The key of the function the scope is in, or null outside one. */
    public static function functionKey(Scope $scope): ?string
    {
        $function = $scope->getFunctionName();
        if ($function === null) {
            return null;
        }
        $class = $scope->getClassReflection();

        return $class === null ? $function : $class->getName() . '::' . $function;
    }

    /**
     * The parameter names of a method by their place, and the parents and interfaces that declare
     * it too, so a call made through one of them reaches this method's decodes.
     *
     * @return list<Fact>
     */
    private function parameters(Node\Stmt\ClassMethod $node, Scope $scope): array
    {
        $class = $scope->getClassReflection();
        if ($class === null) {
            return [];
        }
        $method = $node->name->toString();
        $fn = $class->getName() . '::' . $method;
        $params = [];
        $numbers = [];
        $promoted = [];
        foreach ($node->params as $index => $param) {
            if (!$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                continue;
            }
            $name = $param->var->name;
            $params[$name] = $index;
            if ($param->type instanceof Identifier && in_array($param->type->toLowerString(), ['int', 'float', 'bool'], true)) {
                $numbers[] = $name;
            }
            // A promoted constructor parameter sets the property of its name. A class that keeps its
            // constructor private makes its values only through its own factories, such as one that
            // takes a name from a closed list, so its properties are not followed from there.
            if ($param->isPromoted() && $node->isPublic()) {
                $promoted[] = self::fact('propset', $fn, to: '@prop:' . $class->getName() . '::' . $name, vars: [$name]);
            }
        }
        $aliases = [];
        foreach ([...$class->getParents(), ...$class->getInterfaces()] as $ancestor) {
            if ($ancestor->hasNativeMethod($method)) {
                $aliases[] = $ancestor->getName() . '::' . $method;
            }
        }

        return [self::fact('params', $fn, vars: $numbers, params: $params, as: $aliases), ...$promoted];
    }

    /**
     * What an assignment writes. A list taken apart, such as `[$first] = $values`, writes each of
     * its variables and properties from the whole right side, because which element lands where
     * is not followed, and an element of an array built of whole values is itself a whole value.
     *
     * @return list<Fact>
     */
    private function assignment(Expr\Assign|Expr\AssignOp|Expr\AssignRef $node, Scope $scope, string $fn): array
    {
        if ($node instanceof Expr\Assign && ($node->var instanceof Expr\List_ || $node->var instanceof Expr\Array_)) {
            $targets = array_filter(array_map(fn(Expr $place): ?string => self::rootVariable($place) ?? $this->rootProperty($place, $scope), self::destructured($node->var)));
            if ($targets === []) {
                return [];
            }
            [$direct, $vars] = $this->origins($node->expr, $scope);
            $whole = $node->expr instanceof Expr\Array_ ? self::isWholeArray($node->expr) : self::isWhole($node->expr);
            $facts = [];
            foreach ($targets as $target) {
                $facts = [...$facts, ...self::written($fn, $target, $direct, $vars, $whole)];
            }

            return $facts;
        }
        $target = self::rootVariable($node->var) ?? $this->rootProperty($node->var, $scope);
        if ($target === null) {
            return [];
        }
        [$direct, $vars] = $this->origins($node->expr, $scope);
        $whole = !$node instanceof Expr\AssignOp && self::isWhole($node->expr);
        if ($node instanceof Expr\AssignOp) {
            $vars[] = $target;
        }

        return self::written($fn, $target, $direct, $vars, $whole);
    }

    /**
     * The fact of a write of a variable or a property from the expression's origins.
     *
     * @param list<string> $vars
     * @return list<Fact>
     */
    private static function written(string $fn, string $target, bool $direct, array $vars, bool $whole): array
    {
        if (str_starts_with($target, '@prop:')) {
            return $direct || $vars !== [] ? [self::fact('propset', $fn, to: $target, direct: $direct, vars: array_values(array_unique($vars)), whole: $whole)] : [];
        }

        return self::flow($fn, $target, $direct, $vars, $whole);
    }

    /**
     * The places a value is written to: the expression itself, or each variable or property that a
     * list taken apart names, at any depth.
     *
     * @return list<Expr>
     */
    private static function destructured(Expr $target): array
    {
        if (!$target instanceof Expr\List_ && !$target instanceof Expr\Array_) {
            return [$target];
        }
        $places = [];
        foreach ($target->items as $item) {
            if ($item !== null) {
                $places = [...$places, ...self::destructured($item->value)];
            }
        }

        return $places;
    }

    /** Whether every element of an array literal is a whole value, so whatever a list takes from it is one too. */
    private static function isWholeArray(Expr\Array_ $array): bool
    {
        return array_all($array->items, static fn(Node\ArrayItem $item): bool => $item->value instanceof Expr\Array_ ? self::isWholeArray($item->value) : self::isWhole($item->value));
    }

    /** @return list<Fact> */
    private function returned(Node\Stmt\Return_ $node, Scope $scope, string $fn): array
    {
        if ($node->expr === null) {
            return [];
        }
        [$direct, $vars] = $this->origins($node->expr, $scope);

        return $direct || $vars !== [] ? [self::fact('return', $fn, direct: $direct, vars: $vars, whole: self::isWhole($node->expr))] : [];
    }

    /**
     * The value of a call to a method: what it returns of the values it reads itself, and a variable
     * made for this call, which holds each argument the method may return.
     *
     * @return array{bool, list<string>}
     */
    private function callValue(Expr\StaticCall|Expr\MethodCall|Expr\NullsafeMethodCall $node, Scope $scope): array
    {
        $callee = $node->isFirstClassCallable() || !self::isText($scope->getType($node)) ? null : $this->callee($node, $scope);
        $fn = self::functionKey($scope);
        if ($callee === null || $fn === null) {
            return [false, []];
        }
        [$name, $parameters] = $callee;
        $made = '@call:' . $name . '@' . $node->getStartFilePos();
        foreach ($node->getArgs() as $position => $arg) {
            if ($arg->unpack) {
                continue;
            }
            $index = $arg->name instanceof Identifier ? ($parameters[$arg->name->toString()] ?? null) : $position;
            if ($index === null) {
                continue;
            }
            [$direct, $vars] = $this->origins($arg->value, $scope);
            if ($direct || $vars !== []) {
                $this->pending[] = self::fact('retarg', $fn, to: $made, callee: $name, arg: (int) $index, direct: $direct, vars: $vars, whole: self::isWhole($arg->value));
            }
        }

        return [false, ['@ret:' . $name, $made]];
    }

    /** @return list<Fact> */
    private function iteration(Node\Stmt\Foreach_ $node, Scope $scope, string $fn): array
    {
        [$direct, $vars] = $this->origins($node->expr, $scope);
        $facts = [];
        foreach ([...self::destructured($node->valueVar), $node->keyVar] as $target) {
            $name = $target === null ? null : self::rootVariable($target);
            if ($name !== null) {
                $facts = [...$facts, ...self::flow($fn, $name, $direct, $vars)];
            }
        }

        return $facts;
    }

    /**
     * @param list<string> $vars
     * @return list<Fact>
     */
    private static function flow(string $fn, string $target, bool $direct, array $vars, bool $whole = true): array
    {
        if (!$direct && $vars === []) {
            return [];
        }

        return [self::fact('flow', $fn, to: $target, direct: $direct, vars: array_values(array_unique($vars)), whole: $whole)];
    }

    /** @return list<Fact> */
    private function call(Expr\StaticCall|Expr\FuncCall|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\New_ $node, Scope $scope, string $fn): array
    {
        if ($node->isFirstClassCallable()) {
            return [];
        }
        $args = $node->getArgs();
        if ($this->isDecoder($node, $scope)) {
            $first = match (true) {
                $node instanceof Expr\FuncCall => self::textArgument($node, 'json_decode'),
                $node instanceof Expr\StaticCall => $this->firstArgument($node, $scope),
                default => null,
            };
            if ($first === null) {
                return [];
            }
            [$direct, $vars] = $this->origins($first->value, $scope);

            return $direct || $vars !== []
                ? [self::fact('sink', $fn, file: $scope->getFile(), line: $node->getStartLine(), direct: $direct, vars: $vars)]
                : [];
        }
        $callee = $this->callee($node, $scope);
        if ($callee === null) {
            return [];
        }
        [$name, $parameters] = $callee;
        $facts = [];
        foreach ($args as $position => $arg) {
            if (!$arg instanceof Arg || $arg->unpack) {
                continue;
            }
            $index = $arg->name instanceof Identifier ? ($parameters[$arg->name->toString()] ?? null) : $position;
            if ($index === null) {
                continue;
            }
            [$direct, $vars] = $this->origins($arg->value, $scope);
            if ($direct || $vars !== []) {
                $facts[] = self::fact('call', $fn, file: $scope->getFile(), line: $node->getStartLine(), callee: $name, arg: (int) $index, direct: $direct, vars: $vars, whole: self::isWhole($arg->value));
            }
        }

        return $facts;
    }

    /** Whether the call is `json_decode()` or one of the decoders of {@see self::JSON_CLASS}. */
    private function isDecoder(Expr\StaticCall|Expr\FuncCall|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\New_ $node, Scope $scope): bool
    {
        if ($node instanceof Expr\FuncCall) {
            return $node->name instanceof Name
                && $this->reflectionProvider->hasFunction($node->name, $scope)
                && strtolower($this->reflectionProvider->getFunction($node->name, $scope)->getName()) === 'json_decode';
        }

        return $node instanceof Expr\StaticCall
            && $node->class instanceof Name
            && $scope->resolveName($node->class) === self::JSON_CLASS
            && $node->name instanceof Identifier
            && in_array($node->name->toLowerString(), self::JSON_DECODERS, true);
    }

    /**
     * The method a call reaches, by the class that declares it, and its parameter places by name.
     *
     * @return array{string, array<string, int>}|null
     */
    private function callee(Expr\StaticCall|Expr\FuncCall|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\New_ $node, Scope $scope): ?array
    {
        if ($node instanceof Expr\FuncCall) {
            return null;
        }
        if ($node instanceof Expr\New_) {
            $classNames = $node->class instanceof Name ? [$scope->resolveName($node->class)] : [];
            $method = '__construct';
        } else {
            if (!$node->name instanceof Identifier) {
                return null;
            }
            $method = $node->name->toString();
            $classNames = $node instanceof Expr\StaticCall
                ? ($node->class instanceof Name ? [$scope->resolveName($node->class)] : [])
                : $scope->getType($node->var)->getObjectClassNames();
        }
        foreach ($classNames as $className) {
            if (!$this->reflectionProvider->hasClass($className)) {
                continue;
            }
            $class = $this->reflectionProvider->getClass($className);
            if (!$class->hasMethod($method)) {
                continue;
            }
            $reflection = $class->getMethod($method, $scope);
            $parameters = [];
            foreach ($reflection->getVariants()[0]->getParameters() as $index => $parameter) {
                $parameters[$parameter->getName()] = $index;
            }

            return [$reflection->getDeclaringClass()->getName() . '::' . $reflection->getName(), $parameters];
        }

        return null;
    }

    /**
     * Whether the expression holds a value read from a request, and the variables whose value it holds.
     *
     * @return array{bool, list<string>}
     */
    private function origins(Node $node, Scope $scope): array
    {
        if ($node instanceof Expr\Variable) {
            if (is_string($node->name) && in_array($node->name, self::REQUEST_SUPERGLOBALS, true)) {
                return [true, []];
            }

            return [false, is_string($node->name) && $node->name !== 'this' ? [$node->name] : []];
        }
        if ($node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch || $node instanceof Expr\StaticPropertyFetch) {
            $property = $this->rootProperty($node, $scope);

            return [false, $property === null ? [] : [$property]];
        }
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            return (new ObjectType(self::REQUEST_CLASS))->isSuperTypeOf($scope->getType($node->var))->yes() ? [true, []] : $this->callValue($node, $scope);
        }
        if ($node instanceof Expr\FuncCall) {
            if (!$node->name instanceof Name || $node->isFirstClassCallable()) {
                return [false, []];
            }
            $function = strtolower($node->name->toString());
            $args = match (true) {
                in_array($function, self::REPLACING_FUNCTIONS, true) => $node->getArgs(),
                in_array($function, self::PASS_THROUGH_FUNCTIONS, true) => array_filter([self::textArgument($node, $function)]),
                default => [],
            };

            return $this->originsOfAll(array_map(static fn(Arg $arg): Expr => $arg->value, $args), $scope);
        }
        if ($node instanceof Expr\StaticCall) {
            $passes = $node->class instanceof Name && in_array($scope->resolveName($node->class), self::PASS_THROUGH_CLASSES, true)
                && !($node->name instanceof Identifier && in_array($node->name->toLowerString(), self::JSON_DECODERS, true));
            if (!$passes) {
                return $this->callValue($node, $scope);
            }

            $first = $node->isFirstClassCallable() ? null : $this->firstArgument($node, $scope);

            return $first !== null ? $this->origins($first->value, $scope) : [false, []];
        }
        $children = match (true) {
            $node instanceof Expr\ArrayDimFetch => [$node->var],
            $node instanceof Expr\Ternary => [$node->if ?? $node->cond, $node->else],
            $node instanceof Expr\BinaryOp\Concat, $node instanceof Expr\BinaryOp\Coalesce => [$node->left, $node->right],
            $node instanceof Expr\Cast => [$node->expr],
            $node instanceof Expr\Array_ => array_map(static fn(Node\ArrayItem $item): Expr => $item->value, $node->items),
            $node instanceof Expr\Match_ => array_map(static fn(Node\MatchArm $arm): Expr => $arm->body, $node->arms),
            $node instanceof Expr\Assign => [$node->expr],
            $node instanceof Node\Scalar\InterpolatedString => array_filter($node->parts, static fn(Node $part): bool => $part instanceof Expr),
            default => [],
        };

        return $this->originsOfAll($children, $scope);
    }

    /**
     * Whether the expression is a value as it came, or reshaped by a text function, a cast, a `??`,
     * a choice, or an offset, rather than text or an array built around other values.
     */
    private static function isWhole(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\BinaryOp\Concat, $node instanceof Expr\AssignOp, $node instanceof Expr\Array_,
            $node instanceof Node\Scalar\InterpolatedString => false,
            $node instanceof Expr\Cast => self::isWhole($node->expr),
            $node instanceof Expr\BinaryOp\Coalesce => self::isWhole($node->left) && self::isWhole($node->right),
            $node instanceof Expr\Ternary => self::isWhole($node->if ?? $node->cond) && self::isWhole($node->else),
            $node instanceof Expr\Assign => self::isWhole($node->expr),
            $node instanceof Expr\Match_ => array_all($node->arms, static fn(Node\MatchArm $arm): bool => self::isWhole($arm->body)),
            $node instanceof Expr\FuncCall => self::isWholeText($node),
            default => true,
        };
    }

    /**
     * Whether a text function's result is its subject reshaped, with the subject a whole value. Any
     * other function's result is no request value at all, so it is whole for what it is.
     */
    private static function isWholeText(Expr\FuncCall $node): bool
    {
        $function = $node->name instanceof Name ? strtolower($node->name->toString()) : '';
        if ($node->isFirstClassCallable() || !in_array($function, [...self::PASS_THROUGH_FUNCTIONS, ...self::REPLACING_FUNCTIONS], true)) {
            return true;
        }
        $subject = self::textArgument($node, $function);

        return $subject !== null && self::isWhole($subject->value);
    }

    /**
     * The argument a call gives the parameter at the place, written in that place or by the
     * parameter's name, or null when the call leaves it out. A list unpacked at or before the place
     * may hold it, so it counts.
     *
     * @param array<Arg> $args
     */
    private static function argument(array $args, int $place, string $name): ?Arg
    {
        foreach ($args as $position => $arg) {
            if ($arg->name === null ? $position === $place || ($arg->unpack && $position < $place) : $arg->name->toString() === $name) {
                return $arg;
            }
        }

        return null;
    }

    /** The argument that gives a text function, or `json_decode()`, the text it reads. */
    private static function textArgument(Expr\FuncCall $node, string $function): ?Arg
    {
        $name = self::TEXT_PARAMETERS[$function] ?? 'string';

        return self::argument($node->getArgs(), $name === 'subject' ? 2 : 0, $name);
    }

    /** The argument a static method takes as its first parameter, by its place or by the name the method gives that parameter. */
    private function firstArgument(Expr\StaticCall $node, Scope $scope): ?Arg
    {
        $name = '';
        $class = $node->class instanceof Name ? $scope->resolveName($node->class) : '';
        if ($node->name instanceof Identifier && $class !== '' && $this->reflectionProvider->hasClass($class)) {
            $reflection = $this->reflectionProvider->getClass($class);
            if ($reflection->hasMethod($node->name->toString())) {
                $name = ($reflection->getMethod($node->name->toString(), $scope)->getVariants()[0]->getParameters()[0] ?? null)?->getName() ?? '';
            }
        }

        return self::argument($node->getArgs(), 0, $name);
    }

    /**
     * Whether any of the expressions holds a value read from a request, and the variables whose value they hold.
     *
     * @param array<array-key, Node> $nodes
     * @return array{bool, list<string>}
     */
    private function originsOfAll(array $nodes, Scope $scope): array
    {
        $direct = false;
        $vars = [];
        foreach ($nodes as $child) {
            [$childDirect, $childVars] = $this->origins($child, $scope);
            $direct = $direct || $childDirect;
            $vars = [...$vars, ...$childVars];
        }

        return [$direct, array_values(array_unique($vars))];
    }

    /**
     * The facts of one node as one line of JSON, with only the keys that differ from their empty value.
     *
     * PHPStan keeps what a collector returns in its result cache, and PHP compiles that whole file at
     * the start of every run over the whole tree. Kept as arrays with every key, these facts were
     * 132 MB of the 333 MB cache of 2026-11-30 and took 836 MB of the 2,174 MB its load took, where
     * one string per node is a single value to compile. The file a fact is in is left out, because
     * PHPStan keys the collected data by that file, which it makes absolute again in any tree.
     *
     * @param list<Fact> $facts
     */
    private static function encode(array $facts): string
    {
        $empty = self::fact('', '');
        $kept = [];
        foreach ($facts as $fact) {
            $kept[] = array_filter(
                $fact,
                static fn(mixed $value, string $key): bool => $key !== 'file' && $value !== $empty[$key],
                ARRAY_FILTER_USE_BOTH,
            );
        }

        return json_encode($kept, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The facts of one node, read back with every key from the text {@see self::processNode()} keeps.
     *
     * @param string $file the file PHPStan keyed the text by, which a sink and a call name
     * @return list<Fact>
     */
    public static function facts(string $text, string $file): array
    {
        $facts = [];
        $kept = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        foreach (is_array($kept) ? $kept : [] as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $kind = self::textOf($raw, 'kind');
            $facts[] = self::fact(
                $kind,
                self::textOf($raw, 'fn'),
                file: in_array($kind, ['sink', 'call'], true) ? $file : '',
                line: self::numberOf($raw, 'line', 0),
                to: self::textOf($raw, 'to'),
                vars: self::textsOf($raw, 'vars'),
                direct: ($raw['direct'] ?? false) === true,
                callee: self::textOf($raw, 'callee'),
                arg: self::numberOf($raw, 'arg', -1),
                params: self::placesOf($raw),
                as: self::textsOf($raw, 'as'),
                whole: ($raw['whole'] ?? true) !== false,
            );
        }

        return $facts;
    }

    /** @param array<mixed> $raw */
    private static function textOf(array $raw, string $key): string
    {
        return is_string($raw[$key] ?? null) ? $raw[$key] : '';
    }

    /** @param array<mixed> $raw */
    private static function numberOf(array $raw, string $key, int $empty): int
    {
        return is_int($raw[$key] ?? null) ? $raw[$key] : $empty;
    }

    /**
     * @param array<mixed> $raw
     * @return list<string>
     */
    private static function textsOf(array $raw, string $key): array
    {
        $values = $raw[$key] ?? null;

        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    /**
     * @param array<mixed> $raw
     * @return array<string, int>
     */
    private static function placesOf(array $raw): array
    {
        $places = [];
        foreach (is_array($raw['params'] ?? null) ? $raw['params'] : [] as $name => $index) {
            if (is_string($name) && is_int($index)) {
                $places[$name] = $index;
            }
        }

        return $places;
    }

    /**
     * One fact, with every key, so the rule reads any of them without asking whether it is there.
     *
     * @param list<string> $vars
     * @param array<string, int> $params
     * @param list<string> $as
     * @return Fact
     */
    private static function fact(
        string $kind,
        string $fn,
        string $file = '',
        int $line = 0,
        string $to = '',
        array $vars = [],
        bool $direct = false,
        string $callee = '',
        int $arg = -1,
        array $params = [],
        array $as = [],
        bool $whole = true,
    ): array {
        return ['kind' => $kind, 'fn' => $fn, 'file' => $file, 'line' => $line, 'to' => $to, 'vars' => $vars, 'direct' => $direct, 'callee' => $callee, 'arg' => $arg, 'params' => $params, 'as' => $as, 'whole' => $whole];
    }

    /** The variable an assignment target writes to, through any offsets, or null for a property or a list. */
    private static function rootVariable(Expr $target): ?string
    {
        while ($target instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
        }

        return $target instanceof Expr\Variable && is_string($target->name) ? $target->name : null;
    }

    /**
     * Whether a value of the type is text, which is all JSON can be decoded from. A property or a
     * method that holds anything else, such as a `Result` or an array of rows, is a container of
     * many values, and following it would make every value it ever held one read from a request.
     */
    private static function isText(Type $type): bool
    {
        return TypeCombinator::removeNull($type)->isString()->yes();
    }

    /**
     * The property an expression reads or writes, through any offsets, as the variable
     * `@prop:Class::name` of the class that declares it, or null when it is not one this can name.
     */
    private function rootProperty(Expr $target, Scope $scope): ?string
    {
        while ($target instanceof Expr\ArrayDimFetch) {
            $target = $target->var;
        }
        if ($target instanceof Expr\StaticPropertyFetch) {
            $classNames = $target->class instanceof Name ? [$scope->resolveName($target->class)] : [];
        } elseif ($target instanceof Expr\PropertyFetch || $target instanceof Expr\NullsafePropertyFetch) {
            $classNames = $scope->getType($target->var)->getObjectClassNames();
        } else {
            return null;
        }
        if (!$target->name instanceof Identifier) {
            return null;
        }
        $name = $target->name->toString();
        foreach ($classNames as $className) {
            if (!$this->reflectionProvider->hasClass($className)) {
                continue;
            }
            $class = $this->reflectionProvider->getClass($className);
            if (!$class->hasProperty($name)) {
                continue;
            }
            $property = $class->getProperty($name, $scope);

            return self::isText($property->getReadableType()) ? '@prop:' . $property->getDeclaringClass()->getName() . '::' . $name : null;
        }

        return null;
    }
}
