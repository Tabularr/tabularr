<?php

declare(strict_types=1);

/**
 * What of a PHP file other code can reach by the names it holds.
 *
 * A comment is no part of it. A class member is part of it when the other code names the member,
 * because a call site names what it calls.
 */
final class GateSource
{
    /**
     * The parts of a file that code holding these words can reach by name: the file but its members,
     * the members the words name, and the members those name.
     *
     * @param array<string,true> $words
     */
    public static function reach(string $code, array $words): string
    {
        $parsed = self::parse($code);
        $reached = [];
        $todo = array_values(array_filter(array_map(strval(...), array_keys($parsed['members'])), static fn(string $name): bool => isset($words[$name])));
        while (($name = array_pop($todo)) !== null) {
            if (isset($reached[$name])) {
                continue;
            }
            $reached[$name] = $parsed['members'][$name];
            preg_match_all('/[A-Za-z_]\w*/', $parsed['members'][$name], $match);
            foreach (array_unique($match[0]) as $named) {
                if (isset($parsed['members'][$named])) {
                    $todo[] = $named;
                }
            }
        }
        ksort($reached);

        return $parsed['rest'] . "\n" . implode("\n", $reached);
    }

    /**
     * The members of the file's one class by name, and the rest of the file, without comments.
     *
     * A file with no class, or with several, is all rest. A member's text ends with the full names
     * of the imports it uses, so an import may change without changing the members that do not.
     *
     * @return array{members: array<string,string>, rest: string}
     */
    private static function parse(string $code): array
    {
        try {
            $tokens = array_values(array_filter(
                PhpToken::tokenize($code),
                static fn(PhpToken $token): bool => !$token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
            ));
        } catch (ParseError) {
            return ['members' => [], 'rest' => $code];
        }
        $whole = ['members' => [], 'rest' => implode(' ', array_map(static fn(PhpToken $token): string => $token->text, $tokens))];
        $opens = [];
        $depth = 0;
        foreach ($tokens as $index => $token) {
            $depth += self::depth($token);
            $previous = $tokens[$index - 1] ?? null;
            if ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $depth === 0 && !($previous?->is([T_DOUBLE_COLON, T_NEW]) ?? false)) {
                $opens[] = $index;
            }
            if ($token->is(T_FUNCTION) && $depth === 0) {
                return $whole;
            }
        }
        if (count($opens) !== 1) {
            return $whole;
        }
        $open = null;
        for ($index = $opens[0]; $index < count($tokens); $index++) {
            if ($tokens[$index]->text === '{') {
                $open = $index;
                break;
            }
        }
        if ($open === null) {
            return $whole;
        }

        $imports = [];
        $rest = [];
        for ($index = 0; $index <= $open; $index++) {
            if ($index < $opens[0] && $tokens[$index]->is(T_USE)) {
                $import = '';
                for ($index++; $index < $open && $tokens[$index]->text !== ';'; $index++) {
                    $import .= ' ' . $tokens[$index]->text;
                }
                if (str_contains($import, '{') || str_contains($import, ',')) {
                    return $whole;
                }
                $parts = explode(' ', trim($import));
                $imports[str_contains($import, ' as ') ? (string) end($parts) : substr((string) strrchr('\\' . (string) end($parts), '\\'), 1)] = trim($import);
                continue;
            }
            $rest[] = $tokens[$index]->text;
        }

        $members = [];
        $statement = [];
        $depth = 1;
        for ($index = $open + 1; $index < count($tokens); $index++) {
            $token = $tokens[$index];
            $depth += self::depth($token);
            if ($depth === 0) {
                $rest[] = '}';
                for ($index++; $index < count($tokens); $index++) {
                    $rest[] = $tokens[$index]->text;
                }
                break;
            }
            $statement[] = $token;
            $ended = $depth === 1 && ($token->text === ';' || $token->text === '}');
            // A property with a default and a hook, or a constant array, ends at its own semicolon.
            if (!$ended || ($token->text === '}' && ($tokens[$index + 1]->text ?? '') === ';')) {
                continue;
            }
            $name = self::memberName($statement);
            $text = implode(' ', array_map(static fn(PhpToken $part): string => $part->text, $statement));
            $statement = [];
            if ($name === null || isset($members[$name])) {
                $rest[] = $text;
                continue;
            }
            foreach ($imports as $alias => $import) {
                if (preg_match('/(?<![\w$>])' . preg_quote((string) $alias, '/') . '(?![\w])/', $text) === 1) {
                    $text .= ' ' . $import;
                }
            }
            $members[$name] = $text;
        }

        return $depth === 0 ? ['members' => $members, 'rest' => implode(' ', $rest)] : $whole;
    }

    private static function depth(PhpToken $token): int
    {
        return match (true) {
            $token->text === '{', $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) => 1,
            $token->text === '}' => -1,
            default => 0,
        };
    }

    /** @param list<PhpToken> $statement */
    private static function memberName(array $statement): ?string
    {
        $attribute = 0;
        foreach ($statement as $index => $token) {
            if ($token->is(T_ATTRIBUTE) || ($attribute > 0 && $token->text === '[')) {
                $attribute++;
                continue;
            }
            if ($attribute > 0) {
                $attribute -= $token->text === ']' ? 1 : 0;
                continue;
            }
            if ($token->is([T_USE, T_CASE])) {
                return null;
            }
            if ($token->is(T_FUNCTION)) {
                $next = $statement[$index + 1] ?? null;
                $next = $next?->text === '&' ? ($statement[$index + 2] ?? null) : $next;

                return $next?->text;
            }
            if ($token->is(T_CONST)) {
                foreach ($statement as $at => $part) {
                    if ($part->text === '=') {
                        return $statement[$at - 1]->text;
                    }
                }

                return null;
            }
            if ($token->is(T_VARIABLE)) {
                return substr($token->text, 1);
            }
        }

        return null;
    }
}
