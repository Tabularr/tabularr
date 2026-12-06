<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\ScriptTaskApi;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use PhpToken;
use ReflectionClass;
use ReflectionFunction;

/**
 * Checks a script task file's tokens before anything loads it, and answers its class name.
 *
 * A script is one file holding an opening tag, an optional `declare(strict_types=1)`, the
 * `Tabularr\ScriptTasks` namespace, `use` statements and one class named after the file that
 * extends `AbstractBatchProcessor`. Loading it then runs no code, and neither does reading its
 * `#[Task]`, because an attribute of the class holds only literals, constants and class
 * constants, with no `new`, call or closure. Every name it uses resolves
 * to a PHP built-in, to a class marked `#[ScriptTaskApi]`, or to the class itself. It is a
 * contract check and not a sandbox: a name built at run time, such as `new $class`, is not
 * read. Docblock types are not read either.
 */
final class ScriptTaskFileShape
{
    /** The namespace every script task declares its class in. */
    public const string CLASS_NAMESPACE = 'Tabularr\\ScriptTasks';

    /** The most problems one answer lists, so a broken file still answers in a few lines. */
    private const int MAX_PROBLEMS = 10;

    /** Tokens that load or run code outside the class, refused anywhere in the file. */
    private const array REFUSED_TOKENS = [
        T_INCLUDE      => 'an include',
        T_INCLUDE_ONCE => 'an include_once',
        T_REQUIRE      => 'a require',
        T_REQUIRE_ONCE => 'a require_once',
        T_EVAL         => 'an eval',
        T_HALT_COMPILER => 'a __halt_compiler',
        T_INLINE_HTML  => 'text outside the PHP tags, which prints when the file loads',
        T_OPEN_TAG_WITH_ECHO => 'an echo tag',
    ];

    /** Tokens a reader of the code skips. */
    private const array IGNORED_TOKENS = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

    /** The tokens that carry a name. */
    private const array NAME_TOKENS = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];

    /** Unqualified words in a type or a literal that name no class, in lower case. */
    private const array RESERVED_WORDS = [
        'bool', 'false', 'float', 'int', 'iterable', 'mixed', 'never', 'null', 'object', 'parent', 'self',
        'string', 'true', 'void',
    ];

    /** Tokens after which a name is a class, whatever follows it. */
    private const array CLASS_AFTER = [T_NEW, T_INSTANCEOF, T_EXTENDS, T_IMPLEMENTS];

    /** Tokens before which a name is a class. */
    private const array CLASS_BEFORE = [T_DOUBLE_COLON, T_VARIABLE, T_ELLIPSIS];

    /** Tokens after which a name is a member and not a name of its own. */
    private const array MEMBER_AFTER = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];

    /** @var list<PhpToken> the file's tokens without whitespace and comments */
    private array $tokens = [];

    /** @var array<string, string> lower-case alias => class, from the `use` statements */
    private array $classImports = [];

    /** @var array<string, string> lower-case alias => function */
    private array $functionImports = [];

    /** @var array<string, string> alias => constant */
    private array $constantImports = [];

    /** @var list<string> */
    private array $problems = [];

    private string $className = '';

    /** @var array<string, true>|null the constants PHP and its extensions define */
    private static ?array $builtInConstants = null;

    /**
     * The fully qualified name of the class $source declares, or a failure listing each
     * problem with its line.
     *
     * @return Result<string>
     */
    public function check(string $fileName, string $source): Result
    {
        if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\.php$/D', $fileName, $match) !== 1) {
            return $this->refusal($fileName . ' is not named as a script task is: a class name followed by .php.');
        }
        $this->className = $match[1];
        $this->classImports = [];
        $this->functionImports = [];
        $this->constantImports = [];
        $this->problems = [];

        try {
            $all = PhpToken::tokenize($source, TOKEN_PARSE);
        } catch (\ParseError $error) {
            return Result::parsingFailure(LogText::name($fileName) . ' is not valid PHP: ' . $error->getMessage() . ' on line ' . $error->getLine() . '.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }

        foreach ($all as $index => $lexeme) {
            if (isset(self::REFUSED_TOKENS[$lexeme->id])) {
                $this->problem($lexeme, 'holds ' . self::REFUSED_TOKENS[$lexeme->id]);
            }
            if ($lexeme->id === T_OPEN_TAG && $index > 0) {
                $this->problem($lexeme, 'opens PHP a second time');
            }
        }
        $this->tokens = array_values(array_filter($all, static fn(PhpToken $lexeme): bool => !$lexeme->is(self::IGNORED_TOKENS)));

        $this->readTopLevel();

        if ($this->problems !== []) {
            return $this->refusal($fileName . " is not a script task:\n" . implode("\n", array_slice($this->problems, 0, self::MAX_PROBLEMS)));
        }

        return Result::successWithString(self::CLASS_NAMESPACE . '\\' . $this->className, LogText::name($fileName) . ' has the shape of a script task.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** Reads the statements outside the class, then the class. */
    private function readTopLevel(): void
    {
        $at = 0;
        if (($this->tokens[0] ?? null)?->id !== T_OPEN_TAG) {
            $this->problems[] = 'The file does not start with an opening PHP tag.';
            return;
        }
        $at++;

        if ($this->tokenAt($at)?->id === T_DECLARE) {
            $at = $this->readDeclare($at);
        }

        if ($this->tokenAt($at)?->id !== T_NAMESPACE) {
            $this->problems[] = 'The file does not declare the namespace ' . self::CLASS_NAMESPACE . ' first.';
            return;
        }
        $at = $this->readNamespace($at);

        while ($this->tokenAt($at)?->id === T_USE) {
            $at = $this->readUse($at);
        }

        $at = $this->readClass($at);

        $rest = $this->tokenAt($at);
        if ($rest !== null && $rest->id !== T_CLOSE_TAG) {
            $this->problem($rest, $rest->is([T_ATTRIBUTE, T_FINAL, T_ABSTRACT, T_READONLY, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])
                ? 'declares a second type, and a script holds one class and nothing else'
                : 'holds a statement after the class, and a script holds one class and nothing else');
        }
    }

    private function readDeclare(int $at): int
    {
        $expected = ['declare', '(', 'strict_types', '=', '1', ')', ';'];
        foreach ($expected as $offset => $text) {
            if (strtolower($this->tokenAt($at + $offset)->text ?? '') !== $text) {
                $this->problem($this->tokens[$at], 'declares something other than strict_types=1');
                return $this->skipPast($at, ';');
            }
        }

        return $at + count($expected);
    }

    private function readNamespace(int $at): int
    {
        $name = $this->tokenAt($at + 1);
        $end = $this->tokenAt($at + 2);
        if ($name === null || strcasecmp(ltrim($name->text, '\\'), self::CLASS_NAMESPACE) !== 0 || $end?->text !== ';') {
            $this->problem($this->tokens[$at], 'declares a namespace other than ' . self::CLASS_NAMESPACE . ', or declares it in braces');
            return $this->skipPast($at, ';');
        }

        return $at + 3;
    }

    /** Reads one `use` statement, recording and checking each name it imports. */
    private function readUse(int $at): int
    {
        $kind = 'class';
        $at++;
        if ($this->tokenAt($at)?->id === T_FUNCTION || $this->tokenAt($at)?->id === T_CONST) {
            $kind = $this->tokens[$at]->id === T_FUNCTION ? 'function' : 'constant';
            $at++;
        }

        $prefix = '';
        while (($lexeme = $this->tokenAt($at)) !== null && $lexeme->text !== ';') {
            if ($lexeme->is(self::NAME_TOKENS)) {
                if ($this->tokenAt($at + 1)?->id === T_NS_SEPARATOR) {
                    $prefix = ltrim($lexeme->text, '\\') . '\\';
                    $at += 2;
                    continue;
                }
                $name = $prefix . ltrim($lexeme->text, '\\');
                $alias = substr($name, (int) strrpos('\\' . $name, '\\'));
                if ($this->tokenAt($at + 1)?->id === T_AS && $this->tokenAt($at + 2) !== null) {
                    $alias = $this->tokens[$at + 2]->text;
                    $at += 2;
                }
                $this->import($kind, $name, $alias, $lexeme);
            } elseif ($lexeme->text === '}') {
                $prefix = '';
            }
            $at++;
        }

        return $at + 1;
    }

    private function import(string $kind, string $name, string $alias, PhpToken $lexeme): void
    {
        if ($kind === 'function') {
            $this->functionImports[strtolower($alias)] = $name;
            if (!$this->isBuiltInFunction($name)) {
                $this->problem($lexeme, 'imports the function ' . $name . ', which is not a PHP built-in');
            }
            return;
        }
        if ($kind === 'constant') {
            $this->constantImports[$alias] = $name;
            if (!$this->isBuiltInConstant($name)) {
                $this->problem($lexeme, 'imports the constant ' . $name . ', which is not a PHP built-in');
            }
            return;
        }

        $this->classImports[strtolower($alias)] = $name;
        $this->checkClass($name, $lexeme);
    }

    /** Reads the attributes, the modifiers and the class, and checks every name inside it. */
    private function readClass(int $at): int
    {
        $start = $at;
        while (($lexeme = $this->tokenAt($at)) !== null && $lexeme->id === T_ATTRIBUTE) {
            $groupEnd = $this->skipBracketed($at, '[', ']');
            $this->checkAttributeArguments($at, $groupEnd);
            $at = $groupEnd;
        }
        while (($lexeme = $this->tokenAt($at)) !== null && ($lexeme->id === T_FINAL || $lexeme->id === T_READONLY)) {
            $at++;
        }

        $keyword = $this->tokenAt($at);
        if ($keyword === null) {
            $this->problems[] = 'The file declares no class.';
            return $at;
        }
        if ($keyword->id === T_ABSTRACT) {
            $this->problem($keyword, 'declares an abstract class, which cannot run');
            return $this->skipClassBody($at);
        }
        if ($keyword->id !== T_CLASS) {
            $this->problem($keyword, $this->describeTopLevel($keyword));
            return count($this->tokens);
        }

        $name = $this->tokenAt($at + 1);
        if ($name?->text !== $this->className) {
            $this->problem($keyword, 'declares the class ' . ($name->text ?? '') . ', and a script declares the class its file is named after, ' . $this->className);
        }

        $parent = $this->tokenAt($at + 2)?->id === T_EXTENDS ? $this->tokenAt($at + 3) : null;
        if ($parent === null || strcasecmp($this->resolveClass($parent->text), AbstractBatchProcessor::class) !== 0) {
            $this->problem($keyword, 'declares a class that does not extend ' . AbstractBatchProcessor::class);
        }

        $end = $this->skipClassBody($at);
        $this->checkNames($start, $end);

        return $end;
    }

    /**
     * Refuses code in the arguments of the class attribute group between $start and $end. The
     * probe builds `#[Task]` to read it before the user switches the script on, so an argument
     * holds only literals, constants and class constants: no `new`, no call and no closure.
     */
    private function checkAttributeArguments(int $start, int $end): void
    {
        $rule = ', and an attribute of the class holds only literals, constants, and class constants, so that reading it runs no code';
        $depth = 0;
        for ($at = $start; $at < $end; $at++) {
            $lexeme = $this->tokens[$at];
            $inArguments = $depth >= 2;
            if ($lexeme->id === T_ATTRIBUTE || $lexeme->text === '[' || $lexeme->text === '(') {
                $depth++;
            } elseif ($lexeme->text === ']' || $lexeme->text === ')') {
                $depth--;
            }
            if (!$inArguments) {
                continue;
            }

            if ($lexeme->id === T_NEW) {
                $this->problem($lexeme, 'builds an object with new in an attribute' . $rule);
            } elseif ($lexeme->id === T_FUNCTION || $lexeme->id === T_FN) {
                $this->problem($lexeme, 'declares a closure in an attribute' . $rule);
            } elseif ($lexeme->is(self::NAME_TOKENS) && $this->tokenAt($at + 1)?->text === '(' && $this->tokenAt($at - 1)?->id !== T_NEW) {
                $this->problem($lexeme, 'calls ' . $lexeme->text . ' in an attribute' . $rule);
            }
        }
    }

    /** What a top-level token other than the class is, for the problem that refuses it. */
    private function describeTopLevel(PhpToken $lexeme): string
    {
        return match ($lexeme->id) {
            T_FUNCTION => 'declares a function, and a script holds one class and nothing else',
            T_INTERFACE, T_TRAIT, T_ENUM => 'declares an interface, a trait, or an enum, and a script holds one class and nothing else',
            default => 'holds a top-level statement, and a script holds one class and nothing else',
        };
    }

    /**
     * Checks every name between $start and $end, a class with its attributes.
     *
     * A name is skipped as a member, a declared method or constant, a named argument, a
     * reserved word or a literal array key inside a string. A name before `(` is a function.
     * Anything else is a constant when PHP defines one by that name in a place a class
     * cannot stand, and a class otherwise.
     */
    private function checkNames(int $start, int $end): void
    {
        $attributeDepth = 0;
        $attributeStart = false;
        $inString = false;
        $stringCodeDepth = 0;
        $inConstant = false;
        $braceDepth = 0;
        $classBodyDepth = 0;

        for ($at = $start; $at < $end; $at++) {
            $lexeme = $this->tokens[$at];
            $previous = $this->tokenAt($at - 1);
            $next = $this->tokenAt($at + 1);

            if ($lexeme->text === '"' || $lexeme->id === T_START_HEREDOC || $lexeme->id === T_END_HEREDOC) {
                $inString = $lexeme->text === '"' ? !$inString : $lexeme->id === T_START_HEREDOC;
                continue;
            }
            if ($inString) {
                if ($lexeme->id === T_CURLY_OPEN || $lexeme->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $stringCodeDepth++;
                } elseif ($lexeme->text === '}' && $stringCodeDepth > 0) {
                    $stringCodeDepth--;
                }
                if ($stringCodeDepth === 0) {
                    continue;
                }
            }

            if ($lexeme->id === T_ATTRIBUTE) {
                $attributeDepth = 1;
                $attributeStart = true;
                continue;
            }
            if ($attributeDepth > 0) {
                if ($lexeme->text === '[' || $lexeme->text === '(') {
                    $attributeDepth++;
                } elseif ($lexeme->text === ']' || $lexeme->text === ')') {
                    $attributeDepth--;
                } elseif ($lexeme->text === ',' && $attributeDepth === 1) {
                    $attributeStart = true;
                    continue;
                }
            }

            if ($lexeme->text === '{' || $lexeme->id === T_CURLY_OPEN || $lexeme->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $braceDepth++;
                if ($classBodyDepth === 0 && $lexeme->text === '{') {
                    $classBodyDepth = $braceDepth;
                }
            } elseif ($lexeme->text === '}') {
                $braceDepth--;
            }
            if ($lexeme->id === T_CONST) {
                $inConstant = true;
            } elseif ($lexeme->text === ';') {
                $inConstant = false;
            }
            if ($lexeme->id === T_FUNCTION && $next?->id === T_STRING && $braceDepth > $classBodyDepth && $classBodyDepth > 0) {
                $this->problem($lexeme, 'declares the function ' . $next->text . ' inside a method');
            }

            if (!$lexeme->is(self::NAME_TOKENS)) {
                continue;
            }

            $isAttributeClass = $attributeStart && $attributeDepth === 1;
            $attributeStart = false;
            $this->checkName($lexeme, $previous, $next, $isAttributeClass, $inConstant, $braceDepth === $classBodyDepth);
        }
    }

    private function checkName(PhpToken $lexeme, ?PhpToken $previous, ?PhpToken $next, bool $isAttributeClass, bool $inConstant, bool $inClassBody): void
    {
        if ($previous !== null && ($previous->is(self::MEMBER_AFTER) || $previous->id === T_FUNCTION || $previous->id === T_CLASS || $previous->id === T_GOTO)) {
            return;
        }
        if ($previous?->text === '&' && $this->isAfterFunctionKeyword($lexeme)) {
            return;
        }
        if ($inConstant && $next?->text === '=') {
            return;
        }
        if ($next?->text === ':' && in_array($previous?->text, ['(', ','], true)) {
            return;
        }
        if ($lexeme->id === T_STRING && in_array(strtolower($lexeme->text), self::RESERVED_WORDS, true)) {
            return;
        }

        $definiteClass = $isAttributeClass
            || ($previous !== null && $previous->is(self::CLASS_AFTER))
            || ($previous?->id === T_USE && $inClassBody)
            || ($next !== null && $next->is(self::CLASS_BEFORE));

        if (!$definiteClass && $next?->text === '(') {
            $function = $this->resolveFunction($lexeme);
            if (!$this->isBuiltInFunction($function)) {
                $this->problem($lexeme, 'calls the function ' . $function . ', which is not a PHP built-in');
            }
            return;
        }

        if (!$definiteClass && $this->isBuiltInConstant($this->resolveConstant($lexeme))) {
            return;
        }

        $this->checkClass($this->resolveClass($lexeme->text), $lexeme);
    }

    private function checkClass(string $class, PhpToken $lexeme): void
    {
        if (strcasecmp($class, self::CLASS_NAMESPACE . '\\' . $this->className) === 0 || $this->isBuiltInClass($class) || $this->isPublic($class)) {
            return;
        }

        $this->problem($lexeme, 'names ' . $class . ', which is neither a PHP built-in nor in the public set of script tasks');
    }

    /** The class a name in the file means, by PHP's resolution rules. */
    private function resolveClass(string $name): string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }
        if (strncasecmp($name, 'namespace\\', 10) === 0) {
            return self::CLASS_NAMESPACE . '\\' . substr($name, 10);
        }

        $parts = explode('\\', $name, 2);
        $imported = $this->classImports[strtolower($parts[0])] ?? null;
        if ($imported !== null) {
            return isset($parts[1]) ? $imported . '\\' . $parts[1] : $imported;
        }

        return self::CLASS_NAMESPACE . '\\' . $name;
    }

    /** The function a call means. An unqualified name falls back to the global function. */
    private function resolveFunction(PhpToken $lexeme): string
    {
        if ($lexeme->id === T_STRING) {
            return $this->functionImports[strtolower($lexeme->text)] ?? $lexeme->text;
        }

        return $this->resolveClass($lexeme->text);
    }

    /** The constant a name means. An unqualified name falls back to the global constant. */
    private function resolveConstant(PhpToken $lexeme): string
    {
        if ($lexeme->id === T_STRING) {
            return $this->constantImports[$lexeme->text] ?? $lexeme->text;
        }

        return $this->resolveClass($lexeme->text);
    }

    private function isAfterFunctionKeyword(PhpToken $lexeme): bool
    {
        $index = array_search($lexeme, $this->tokens, true);

        return is_int($index) && $this->tokenAt($index - 2)?->id === T_FUNCTION;
    }

    private function isBuiltInClass(string $class): bool
    {
        $exists = class_exists($class, false) || interface_exists($class, false) || enum_exists($class, false);

        return $exists && (new ReflectionClass($class))->isInternal();
    }

    /** Whether the class carries `#[ScriptTaskApi]`. Only an `App\` class is autoloaded to ask. */
    private function isPublic(string $class): bool
    {
        if (strncasecmp($class, 'App\\', 4) !== 0) {
            return false;
        }
        if (!class_exists($class) && !interface_exists($class) && !enum_exists($class)) {
            return false;
        }

        return (new ReflectionClass($class))->getAttributes(ScriptTaskApi::class) !== [];
    }

    private function isBuiltInFunction(string $function): bool
    {
        return function_exists($function) && (new ReflectionFunction($function))->isInternal();
    }

    private function isBuiltInConstant(string $constant): bool
    {
        if (self::$builtInConstants === null) {
            $defined = get_defined_constants(true);
            unset($defined['user']);
            self::$builtInConstants = [];
            foreach ($defined as $constants) {
                foreach (array_keys($constants) as $name) {
                    self::$builtInConstants[$name] = true;
                }
            }
        }

        return isset(self::$builtInConstants[$constant]);
    }

    private function tokenAt(int $at): ?PhpToken
    {
        return $this->tokens[$at] ?? null;
    }

    /** The index after the next token whose text is $text. */
    private function skipPast(int $at, string $text): int
    {
        while (($lexeme = $this->tokenAt($at)) !== null && $lexeme->text !== $text) {
            $at++;
        }

        return $at + 1;
    }

    /** The index after the bracket that closes the one opened at $at. */
    private function skipBracketed(int $at, string $open, string $close): int
    {
        $depth = 0;
        while (($lexeme = $this->tokenAt($at)) !== null) {
            if ($lexeme->text === $open || $lexeme->id === T_ATTRIBUTE) {
                $depth++;
            } elseif ($lexeme->text === $close) {
                $depth--;
                if ($depth === 0) {
                    return $at + 1;
                }
            }
            $at++;
        }

        return $at;
    }

    /** The index after the brace that closes the class body starting after $at. */
    private function skipClassBody(int $at): int
    {
        $depth = 0;
        while (($lexeme = $this->tokenAt($at)) !== null) {
            if ($lexeme->text === '{' || $lexeme->id === T_CURLY_OPEN || $lexeme->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($lexeme->text === '}') {
                $depth--;
                if ($depth === 0) {
                    return $at + 1;
                }
            }
            $at++;
        }

        return $at;
    }

    private function problem(PhpToken $lexeme, string $problem): void
    {
        $line = 'Line ' . $lexeme->line . ' ' . $problem . '.';
        if (!in_array($line, $this->problems, true)) {
            $this->problems[] = $line;
        }
    }

    /** @return Result<string> */
    private function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
