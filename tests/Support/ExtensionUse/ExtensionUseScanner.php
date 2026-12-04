<?php

declare(strict_types=1);

namespace Tests\Support\ExtensionUse;

use PhpToken;

/**
 * Names the PHP extensions a body of source uses, from its tokens and a symbol map.
 *
 * A function counts where a global name is called, a class where a name resolves to a global
 * class, and a constant where an unqualified or global name is read. A string naming a symbol
 * to `function_exists()`, `class_exists()`, `defined()` or `extension_loaded()` counts too, so
 * a guarded optional use is found as well as a direct one. So does a stream wrapper an
 * extension registers, such as `compress.zlib://`. Members, declarations and named arguments
 * never count, and comments are separate tokens, so they never count either.
 */
final class ExtensionUseScanner
{
    /** Wrappers registered by an extension rather than by PHP itself, keyed by their prefix. */
    private const array STREAM_WRAPPERS = [
        'compress.zlib://' => 'zlib',
        'compress.bzip2://' => 'bz2',
        'compress.lzf://' => 'lzf',
        'phar://' => 'phar',
        'zip://' => 'zip',
        'ssh2.' => 'ssh2',
        'rar://' => 'rar',
        'expect://' => 'expect',
    ];

    /** Runtime checks whose first argument names a symbol, and the kind of symbol it names. */
    private const array NAMING_CALLS = [
        'function_exists' => 'function',
        'is_callable' => 'function',
        'class_exists' => 'class',
        'interface_exists' => 'class',
        'enum_exists' => 'class',
        'defined' => 'constant',
        'constant' => 'constant',
        'extension_loaded' => 'extension',
    ];

    /** Tokens after which a name is a declaration or a member rather than a use. */
    private const array NOT_A_USE_AFTER = [
        T_OBJECT_OPERATOR,
        T_NULLSAFE_OBJECT_OPERATOR,
        T_DOUBLE_COLON,
        T_FUNCTION,
        T_CONST,
        T_CLASS,
        T_INTERFACE,
        T_TRAIT,
        T_ENUM,
        T_NAMESPACE,
        T_GOTO,
        T_AS,
        T_INSTEADOF,
    ];

    /** @var array<string, string> lowercase function name to extension */
    private array $functions = [];

    /** @var array<string, string> lowercase class name to extension */
    private array $classes = [];

    /** @var array<string, string> constant name to extension, case kept */
    private array $constants = [];

    /** @var array<string, string> lowercase extension name to the name PHP reports */
    private array $extensions = [];

    /**
     * @param array<string, array{name: string, functions: list<string>, classes: list<string>, constants: list<string>}> $symbols
     *        lowercase extension name to its symbols, as tools/extension-symbols.php writes them
     */
    public function __construct(array $symbols)
    {
        foreach ($symbols as $extension => $entry) {
            $this->extensions[$extension] = $entry['name'];
            foreach ($entry['functions'] as $function) {
                $this->functions[strtolower($function)] = $extension;
            }
            foreach ($entry['classes'] as $class) {
                $this->classes[strtolower($class)] = $extension;
            }
            foreach ($entry['constants'] as $constant) {
                $this->constants[$constant] = $extension;
            }
        }
    }

    /**
     * Returns each extension the source uses, with the symbols that showed it.
     *
     * @return array<string, list<string>> lowercase extension name to `symbol` entries
     */
    public function scan(string $source): array
    {
        $tokens = array_values(array_filter(
            PhpToken::tokenize($source),
            static fn(PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $namespaced = false;
        foreach ($tokens as $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespaced = true;
                break;
            }
        }

        $found = [];
        $inUse = false;
        $groupPrefix = null;
        $depth = 0;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $previous = $i > 0 ? $tokens[$i - 1] : null;
            $next = $i + 1 < $count ? $tokens[$i + 1] : null;

            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                if ($inUse) {
                    $groupPrefix = $previous !== null && $previous->text === '\\' ? ($tokens[$i - 2]->text ?? '') : '';
                } else {
                    $depth++;
                }
                continue;
            }
            if ($token->text === '}') {
                if ($inUse && $groupPrefix !== null) {
                    $groupPrefix = null;
                } else {
                    $depth--;
                }
                continue;
            }
            if (
                $token->is(T_USE) && $depth === 0
                && ($previous === null || $previous->is(T_OPEN_TAG) || in_array($previous->text, [';', '{', '}'], true))
            ) {
                $inUse = true;
                continue;
            }
            if ($inUse && $token->text === ';') {
                $inUse = false;
                $groupPrefix = null;
                continue;
            }

            if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                $this->scanString($token, $previous, $tokens[$i - 2] ?? null, $found);
                continue;
            }

            if (!$token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                continue;
            }

            if ($inUse) {
                if ($token->is([T_FUNCTION, T_CONST]) || ($next !== null && $next->text === '\\')) {
                    continue;
                }
                $name = ltrim($token->text, '\\');
                if ($groupPrefix !== null) {
                    $name = rtrim(ltrim($groupPrefix, '\\'), '\\') . '\\' . $name;
                }
                $this->matchAny($name, $found);
                continue;
            }

            if ($previous !== null && $previous->is(self::NOT_A_USE_AFTER)) {
                continue;
            }
            // A typed constant, `const int AF_INET = 2;`, declares its name after the type.
            if ($next !== null && $next->text === '=' && ($tokens[$i - 2] ?? null)?->is(T_CONST) === true) {
                continue;
            }
            if (
                $next !== null && $next->text === ':' && $previous !== null
                && ($previous->text === '(' || $previous->text === ',')
            ) {
                continue;
            }

            $fullyQualified = $token->is(T_NAME_FULLY_QUALIFIED);
            $name = ltrim($token->text, '\\');
            $qualified = str_contains($name, '\\');
            $global = $fullyQualified || !$namespaced;
            $calls = $next !== null && $next->text === '(';

            if ($previous !== null && $previous->is(T_NEW)) {
                if ($global) {
                    $this->record($this->classes[strtolower($name)] ?? null, $name, $found);
                }
                continue;
            }
            if ($calls && !$qualified) {
                $this->record($this->functions[strtolower($name)] ?? null, $name . '()', $found);
                continue;
            }
            if ($global) {
                $this->record($this->classes[strtolower($name)] ?? null, $name, $found);
            }
            if (!$qualified && !$calls && ($next === null || $next->text !== '::')) {
                $this->record($this->constants[$name] ?? null, $name, $found);
            }
        }

        foreach ($found as $extension => $symbols) {
            $found[$extension] = array_values(array_unique($symbols));
        }
        ksort($found);
        return $found;
    }

    /**
     * Records what a string literal names, as an argument to a runtime check or as a wrapper.
     *
     * @param array<string, list<string>> $found
     */
    private function scanString(PhpToken $token, ?PhpToken $previous, ?PhpToken $callee, array &$found): void
    {
        $text = $token->text;
        if ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
            $text = substr($text, 1, -1);
        }
        foreach (self::STREAM_WRAPPERS as $prefix => $extension) {
            if (str_starts_with($text, $prefix)) {
                $this->record($extension, $prefix, $found);
            }
        }
        if ($previous === null || $previous->text !== '(' || $callee === null || !$callee->is([T_STRING, T_NAME_FULLY_QUALIFIED])) {
            return;
        }
        $kind = self::NAMING_CALLS[strtolower(ltrim($callee->text, '\\'))] ?? null;
        $name = ltrim($text, '\\');
        match ($kind) {
            'function' => $this->record($this->functions[strtolower($name)] ?? null, $name . '()', $found),
            'class' => $this->record($this->classes[strtolower($name)] ?? null, $name, $found),
            'constant' => $this->record($this->constants[$name] ?? null, $name, $found),
            'extension' => $this->record(
                isset($this->extensions[strtolower($name)]) ? strtolower($name) : null,
                "extension_loaded('{$name}')",
                $found,
            ),
            default => null,
        };
    }

    /** @param array<string, list<string>> $found */
    private function matchAny(string $name, array &$found): void
    {
        $this->record($this->classes[strtolower($name)] ?? null, $name, $found);
        $this->record($this->functions[strtolower($name)] ?? null, $name . '()', $found);
        $this->record($this->constants[$name] ?? null, $name, $found);
    }

    /** @param array<string, list<string>> $found */
    private function record(?string $extension, string $symbol, array &$found): void
    {
        if ($extension !== null) {
            $found[$extension][] = $symbol;
        }
    }
}
