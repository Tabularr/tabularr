<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Net\UrlRedactor;

/**
 * Strips credentials out of a shell command line before it is written anywhere durable.
 *
 * It is the one authority for a command about to be logged, and the sibling of
 * {@see UrlRedactor} for the other shape a secret travels in.
 *
 * A secret reaches a command line by design. A detached child starts with an empty
 * environment, so every launcher hands its credentials forward explicitly, and on POSIX
 * {@see \App\Tasks\Execution\TaskWorkerLauncher} does that with a `NAME='value' ` prefix on
 * the command it passes to `shell_exec()`. Logging that command verbatim put the Mercure
 * publisher JWT key in plaintext into the production `app.log`, `index.log` and
 * `scheduler.log`, once per worker spawn, thousands of times over the retained window, in
 * the artifact an operator pastes into a bug report without reading it.
 *
 * Redaction happens at the sink, which is the log call, and never at the source. The command
 * that reaches the shell keeps its credential or the child cannot publish, so sanitizing
 * earlier would break the spawn. `LoggedCommandMustBeRedactedRule` enforces the sink side.
 *
 * Values are masked per variable rather than by dropping the whole prefix, because the
 * non-secret half of that environment, such as `TABULARR_DATA_DIR` and `TABULARR_DB_PATH`, is
 * what a misrouted-data-root or silent-500 investigation needs to see.
 *
 * The prefix is not at the start of the line. A scan from offset 0 that stops at the first
 * non-assignment token finds all of it only while the prefix leads the string. On 2026-08-24
 * {@see \App\Core\Utils\ProcessUtils} gained the descriptor-cleanup prologue and every POSIX
 * spawn became `/usr/bin/bash -c '<prologue>; NAME='\''value'\'' ... exec <command>'`. The
 * first token is `bash`, which is not an assignment, so the scan returned on its first
 * iteration and {@see redact()} became a no-op that still looked applied at every call site.
 * The publisher key went back into `app.log` in plaintext on every worker spawn and
 * stayed there for eleven days, because `LoggedCommandMustBeRedactedRule` can see that the
 * call is present and not that it did anything, and the test guarding it pinned a hand-typed
 * pre-wrapper string rather than the composer's output.
 *
 * The redactor therefore unwraps `<program> -c '<script>'` and applies the prefix rule at
 * every simple-command start inside the script, then puts the same POSIX single quoting back
 * so the logged line is still pasteable. The wrapper text itself is never matched against,
 * because a prologue this class knows by heart stops being redacted the next time it is
 * edited. Two rules handle anything the composers emit: find the quoted script, and redact
 * each simple command's leading assignments.
 *
 * The lesson generalizes past this class and is worth reading before adding a sink. A
 * redactor pinned to a shape goes blind when the shape is wrapped, and it does so without an
 * error. A test feeds it the composer's output rather than a transcription.
 *
 * The class is static and dependency-free with no DI registration, in the shape
 * {@see UrlRedactor} has.
 */
final class CommandRedactor
{
    /** Shared with {@see UrlRedactor}, so a scrubbed log reads the same either way. */
    public const string PLACEHOLDER = UrlRedactor::PLACEHOLDER;

    /**
     * The lowercased environment-variable name fragments whose value is a credential.
     *
     * They are substring-matched, unlike {@see UrlRedactor}'s whole-name list. A query
     * parameter is named by a remote API this app does not control, so `key` stays a whole
     * word there to spare `sort_key` and `rating_key`. These names belong to this app, and
     * every one containing `key`, `token`, `secret` or `password` here is a credential, such
     * as `MERCURE_PUBLISHER_JWT_KEY`, `MERCURE_JWT` and `*_API_KEY`. Matching the fragment
     * covers a variable added later by default, and a false positive costs one masked value
     * in a debug line.
     *
     * @var list<string>
     */
    private const array SECRET_NAME_FRAGMENTS = [
        'apikey',
        'api_key',
        'auth',
        'credential',
        'jwt',
        'key',
        'passwd',
        'password',
        'pwd',
        'secret',
        'token',
    ];

    /**
     * The `-c '<script>'` flag every POSIX spawn in this app is wrapped in, and the only
     * thing about the wrapper this class recognizes.
     *
     * It is not the program name, which is `bash` today, `sh` on a host without bash through
     * {@see \App\Core\Utils\ProcessUtils::shellWithFdCleanupUnder()}, and an absolute path in
     * whichever form `command -v` answered. Matching the flag matches all of them and needs
     * no update when one changes.
     */
    private const string SCRIPT_FLAG = ' -c ';

    /**
     * The characters that end one simple command and start the next.
     *
     * `&&` and `||` are handled as two one-character separators. The second opens an empty
     * command whose redaction is a no-op, which costs nothing and spares this class a lexer
     * for two-character operators.
     */
    private const string SIMPLE_COMMAND_SEPARATORS = ";&|\n";

    /**
     * The command with the value of every credential-bearing `NAME=value` assignment
     * replaced by {@see PLACEHOLDER}, and every other assignment's value passed through
     * {@see UrlRedactor}, because `MERCURE_HUB_URL` and its neighbors are addresses and an
     * address in this app can carry a credential.
     *
     * Only the leading assignments are touched, which is the `NAME=value ` prefix form the
     * shell applies to the child's environment. Everything from the program name onward is
     * left byte for byte, for two reasons. A `NAME=value` out there is an argument rather
     * than an environment assignment, as in `mkvpropedit --set name=English`, and the
     * arguments are file paths. A path may contain `?` on Linux, so running a URL redactor
     * across the whole line would read `Movie? (2019)/a.mkv` as a query string and rewrite
     * it, destroying the property that makes logging the command worth doing, which is that
     * it matches what ran.
     */
    public static function redact(string $command): string
    {
        return self::redactEnvPrefix(self::redactWrappedScript($command));
    }

    /**
     * Redacts the environment prefixes inside a `<program> -c '<script>'` wrapper, leaving
     * the wrapper and everything around it byte for byte.
     *
     * It unquotes, redacts and re-quotes, using {@see CommandLine::quoteFor()} on the way
     * out, which is the function {@see \App\Core\Utils\ProcessUtils} used on the way in, so a
     * script nothing changed re-quotes to the byte sequence it arrived as. That is also
     * enforced directly: a script whose redaction changed nothing is not spliced back at all,
     * and the original string is returned untouched. A false positive, such as the ordinary
     * `ffmpeg -c 'copy'`, therefore cannot rewrite a line, and {@see redact()}'s contract
     * that arguments are file paths and are left alone survives the unwrapping.
     */
    private static function redactWrappedScript(string $command): string
    {
        $searchFrom = 0;

        while (true) {
            $flagAt = strpos($command, self::SCRIPT_FLAG, $searchFrom);
            if ($flagAt === false) {
                return $command;
            }

            $wordStart = $flagAt + strlen(self::SCRIPT_FLAG);
            $searchFrom = $wordStart;

            // Only a quoted script carries a quoted assignment, and only a quoted word can
            // be put back together the way it came apart.
            if (($command[$wordStart] ?? '') !== "'") {
                continue;
            }

            // A shell word ends at the first unquoted whitespace, which is the question
            // valueEnd() answers.
            $wordEnd = self::valueEnd($command, $wordStart);
            $script = self::unquotePosixWord(substr($command, $wordStart, $wordEnd - $wordStart));
            if ($script === null) {
                continue;
            }

            $redacted = self::redactScript($script);
            if ($redacted === $script) {
                continue;
            }

            return substr($command, 0, $wordStart)
                . CommandLine::quoteFor($redacted, false)
                . substr($command, $wordEnd);
        }
    }

    /**
     * {@see redactEnvPrefix()} at the start of every simple command in a script.
     *
     * An assignment prefix is one only where a command may begin, at the start of the script
     * and after `;`, `&`, `|` or a newline. Everywhere else `NAME=value` is an argument, and
     * rewriting it would corrupt the line for the reason {@see redact()} gives. The separator
     * scan skips quoted runs, so a `;` or `|` inside a media path is not mistaken for one.
     */
    private static function redactScript(string $script): string
    {
        $redacted = '';
        $offset = 0;
        $length = strlen($script);

        while (true) {
            $end = self::simpleCommandEnd($script, $offset);
            $redacted .= self::redactEnvPrefix(substr($script, $offset, $end - $offset));
            if ($end >= $length) {
                return $redacted;
            }

            $redacted .= $script[$end];
            $offset = $end + 1;
        }
    }

    /** The offset of the first unquoted simple-command separator at or after `$offset`. */
    private static function simpleCommandEnd(string $script, int $offset): int
    {
        $length = strlen($script);
        $i = $offset;

        while ($i < $length) {
            $char = $script[$i];
            if ($char === "'" || $char === '"') {
                $close = strpos($script, $char, $i + 1);
                $i = $close === false ? $length : $close + 1;
                continue;
            }
            if ($char === '\\' && $i + 1 < $length) {
                $i += 2;
                continue;
            }
            if (str_contains(self::SIMPLE_COMMAND_SEPARATORS, $char)) {
                return $i;
            }
            $i++;
        }

        return $length;
    }

    /**
     * The inverse of {@see CommandLine::quoteFor()}'s POSIX form. A single-quoted run
     * contributes its contents, a backslash escapes the character after it, and anything
     * else is itself.
     *
     * It returns null for a word whose quoting does not balance, which is a string this class
     * did not get from a composer and cannot put back together, so it is left alone rather
     * than guessed at.
     */
    private static function unquotePosixWord(string $word): ?string
    {
        $unquoted = '';
        $i = 0;
        $length = strlen($word);

        while ($i < $length) {
            $char = $word[$i];
            if ($char === "'") {
                $close = strpos($word, "'", $i + 1);
                if ($close === false) {
                    return null;
                }
                $unquoted .= substr($word, $i + 1, $close - $i - 1);
                $i = $close + 1;
                continue;
            }
            if ($char === '\\' && $i + 1 < $length) {
                $unquoted .= $word[$i + 1];
                $i += 2;
                continue;
            }

            $unquoted .= $char;
            $i++;
        }

        return $unquoted;
    }

    private static function redactEnvPrefix(string $command): string
    {
        $offset = 0;
        $length = strlen($command);

        while ($offset < $length) {
            // Leading whitespace between assignments is part of the prefix rather than a
            // value.
            $start = $offset + strspn($command, " \t", $offset);
            if ($start >= $length) {
                return $command;
            }

            $nameLength = strspn($command, 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_', $start);
            // Not a `NAME=`, so the environment prefix has ended and the program name has
            // begun.
            if ($nameLength === 0 || ($command[$start + $nameLength] ?? '') !== '=') {
                return $command;
            }

            $valueStart = $start + $nameLength + 1;
            $valueEnd = self::valueEnd($command, $valueStart);

            $value = substr($command, $valueStart, $valueEnd - $valueStart);
            $replacement = self::isSecretName(substr($command, $start, $nameLength))
                ? self::PLACEHOLDER
                : self::redactUrlInside($value);

            if ($replacement === $value) {
                $offset = $valueEnd;
                continue;
            }

            // Rebuild rather than continue scanning the mutated string, because the
            // replacement is a different length than the value and every later offset would
            // shift.
            return substr($command, 0, $valueStart)
                . $replacement
                . self::redactEnvPrefix(substr($command, $valueEnd));
        }

        return $command;
    }

    /**
     * The offset just past the value that starts at `$valueStart`.
     *
     * `escapeshellarg()` wraps every value in single quotes and writes an embedded quote as
     * `'\''`, which closes and reopens the quoting, so a value is a run of quoted sections
     * and stopping at the first closing quote leaves the rest of the secret in the line.
     *
     * That four-character sequence is matched as a unit, ahead of the quote and backslash
     * rules, because a double-wrapped value is written `'\''value'\''` and lexing it one
     * character at a time runs off the end. The leading `'` opens a run that the `'` two
     * characters later closes, which puts the scan out of phase, and the trailing `'` then
     * opens a run that ends only at the next quote in the line, swallowing the assignment
     * that follows. When the swallowed assignment is the secret and the swallowing one is
     * not, the secret sits inside a value this class decided was safe and is logged. Reading
     * the escape as one unit keeps the scan in phase in both wrappings, which is what the
     * shell does.
     */
    private static function valueEnd(string $command, int $valueStart): int
    {
        $length = strlen($command);
        $i = $valueStart;

        while ($i < $length) {
            if (substr($command, $i, 4) === "'\\''") {
                $i += 4;
                continue;
            }

            $char = $command[$i];
            if ($char === "'") {
                $close = strpos($command, "'", $i + 1);
                $i = $close === false ? $length : $close + 1;
                continue;
            }
            if ($char === '"') {
                $close = strpos($command, '"', $i + 1);
                $i = $close === false ? $length : $close + 1;
                continue;
            }
            if ($char === '\\' && $i + 1 < $length) {
                $i += 2;   // a backslash-escaped space is inside the value
                continue;
            }
            if ($char === ' ' || $char === "\t") {
                return $i;
            }
            $i++;
        }

        return $length;
    }

    /**
     * {@see UrlRedactor} on a value's contents, with the shell quoting peeled off first.
     *
     * The quotes have to come off. The redactor rewrites a query pair as everything up to
     * `=` plus the placeholder and discards the rest of the pair, and for
     * `'http://h/x?apikey=abc'` the rest of the pair includes the closing quote. Handed the
     * quoted string it returns `'http://h/x?apikey=[redacted]`, an unbalanced quote that
     * makes the logged command unpasteable.
     */
    private static function redactUrlInside(string $value): string
    {
        $quote = $value[0] ?? '';
        if (($quote === "'" || $quote === '"') && strlen($value) >= 2 && str_ends_with($value, $quote)) {
            return $quote . UrlRedactor::redact(substr($value, 1, -1)) . $quote;
        }

        return UrlRedactor::redact($value);
    }

    private static function isSecretName(string $name): bool
    {
        $lowered = strtolower($name);
        foreach (self::SECRET_NAME_FRAGMENTS as $fragment) {
            if (str_contains($lowered, $fragment)) {
                return true;
            }
        }

        return false;
    }
}
