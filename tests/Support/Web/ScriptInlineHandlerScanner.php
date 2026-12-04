<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Utils\PathNormalizer;

/**
 * Walks the app's own JavaScript and reports everything a nonce-based Content Security
 * Policy would refuse.
 *
 * {@see ViewInlineHandlerScanner} does this for the server-rendered views, and the modules
 * that build markup in the browser are the other half of the same population. Nine `on*=`
 * attributes lived in template strings there while the views' count stood at zero, and each
 * one reached the DOM and was refused when its control was pressed.
 *
 * Two kinds, and each is refused for its own reason:
 *
 *  - an inline `on*=` attribute written into a string, which `script-src` blocks without
 *    `'unsafe-inline'`, and which cannot be permitted, because granting `'unsafe-inline'`
 *    for the handlers grants it for an injected `<script>` too.
 *  - `eval()` or `new Function()`, refused without `'unsafe-eval'`. The compile throws, so a
 *    caller that wrapped it in a catch swallows the refusal and the control does nothing.
 *
 * The pattern for the first kind is {@see ViewInlineHandlerScanner::HANDLER_PATTERN}, so
 * there is one spelling and not two.
 *
 * ESLint reports both kinds too, through this rule set and its own `no-eval` family. The
 * count is pinned here as well because lint and the PHP gate run on different occasions, and
 * a policy this load-bearing should fail whichever one somebody runs.
 */
final class ScriptInlineHandlerScanner
{
    public const string INLINE_HANDLER = 'inline-handler';
    public const string RUNTIME_COMPILE = 'runtime-compile';

    /** `eval(…)` and `new Function(…)`, the two ways a string becomes code. */
    private const string RUNTIME_COMPILE_PATTERN = '/(?<![\w.])eval\s*\(|\bnew\s+Function\s*\(/';

    /**
     * Third-party JavaScript this repository ships but did not write.
     *
     * Two entries, and they are narrower than `eslint.config.mjs`'s ignore list on purpose.
     * The linter also skips `libbitsub.js` and `libpgs-js.js`, and both of those are this
     * repository's own shims around the vendored module rather than anything upstream wrote,
     * so this scanner reads them. What is genuinely not ours is the JASSUB bundle and the
     * libbitsub build under `libbitsub/`, where an edit is undone by the next version.
     *
     * @var list<string>
     */
    private const array VENDORED = [
        'jassub',
        'libbitsub/',
    ];

    /**
     * Everything in `$scriptRoot` a nonce policy would refuse.
     *
     * @return list<array{file: string, line: int, kind: string, text: string}>
     */
    public static function scan(string $scriptRoot): array
    {
        $findings = [];
        foreach (self::scriptFiles($scriptRoot) as $file) {
            $relative = self::relativePath($scriptRoot, $file);
            $contents = (string) file_get_contents($file);
            $lines = explode(chr(10), $contents);

            foreach (
                [
                    self::INLINE_HANDLER => ViewInlineHandlerScanner::HANDLER_PATTERN,
                    self::RUNTIME_COMPILE => self::RUNTIME_COMPILE_PATTERN,
                ] as $kind => $pattern
            ) {
                if (preg_match_all($pattern, $contents, $matches, PREG_OFFSET_CAPTURE) === 0) {
                    continue;
                }

                foreach ($matches[0] as $match) {
                    $line = substr_count($contents, chr(10), 0, (int) $match[1]) + 1;
                    $text = $lines[$line - 1] ?? '';

                    if (self::isComment($text)) {
                        continue;
                    }

                    $findings[] = [
                        'file' => $relative,
                        'line' => $line,
                        'kind' => $kind,
                        'text' => trim(substr(trim($text), 0, 120)),
                    ];
                }
            }
        }

        usort($findings, static fn(array $a, array $b): int
            => [$a['file'], $a['line'], $a['kind']] <=> [$b['file'], $b['line'], $b['kind']]);

        return $findings;
    }

    /**
     * The findings of one kind.
     *
     * @param list<array{file: string, line: int, kind: string, text: string}> $findings
     * @return list<array{file: string, line: int, kind: string, text: string}>
     */
    public static function ofKind(array $findings, string $kind): array
    {
        return array_values(array_filter($findings, static fn(array $f): bool => $f['kind'] === $kind));
    }

    /**
     * One finding per line, for a failure message somebody has to act on.
     *
     * @param list<array{file: string, line: int, kind: string, text: string}> $findings
     */
    public static function describe(array $findings): string
    {
        return implode("\n  ", array_map(
            static fn(array $f): string => $f['file'] . ':' . $f['line'] . '  ' . $f['text'],
            $findings,
        ));
    }

    /**
     * Whether the line is a comment rather than code.
     *
     * A docblock that names `onclick` or `new Function` while explaining why neither is
     * allowed is prose, and this file is one of the places that does it.
     */
    private static function isComment(string $line): bool
    {
        $trimmed = ltrim($line);

        return str_starts_with($trimmed, '//')
            || str_starts_with($trimmed, '*')
            || str_starts_with($trimmed, '/*');
    }

    /**
     * The app's own `.js` files under `$scriptRoot`, vendored bundles excluded.
     *
     * @return list<string>
     */
    public static function scriptFiles(string $scriptRoot): array
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($scriptRoot, \FilesystemIterator::SKIP_DOTS),
        );

        $files = [];
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo || !$entry->isFile() || $entry->getExtension() !== 'js') {
                continue;
            }
            if (self::isVendored(self::relativePath($scriptRoot, $entry->getPathname()))) {
                continue;
            }
            $files[] = $entry->getPathname();
        }
        sort($files);

        return $files;
    }

    private static function isVendored(string $relative): bool
    {
        if (str_ends_with($relative, '.min.js')) {
            return true;
        }

        foreach (self::VENDORED as $marker) {
            if (str_contains($relative, $marker)) {
                return true;
            }
        }

        return false;
    }

    private static function relativePath(string $scriptRoot, string $file): string
    {
        $root = PathNormalizer::normalize($scriptRoot);
        $normalized = PathNormalizer::normalize($file);

        return str_starts_with($normalized, $root . '/')
            ? substr($normalized, strlen($root) + 1)
            : $normalized;
    }
}
