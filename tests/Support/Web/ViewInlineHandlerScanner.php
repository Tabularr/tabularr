<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Utils\PathNormalizer;

/**
 * Walks the server-rendered views and reports everything a nonce-based Content Security
 * Policy would refuse.
 *
 * Four things, and each is refused for its own reason:
 *
 *  - an inline `on*=` attribute, which `script-src` blocks without `'unsafe-inline'`, and
 *    which is the reason `'unsafe-inline'` cannot be granted at all: granting it for the
 *    handlers grants it for an injected `<script>` too, which is the attack the policy
 *    exists to stop.
 *  - an `hx-on` attribute, which htmx compiles through `new Function`, refused without
 *    `'unsafe-eval'`.
 *  - an inline `<script>` with no `src` and no nonce.
 *  - an executable inline `<script>` inside a partial, whatever nonce it carries. A nonce is
 *    minted per request and the document's policy names the one the page was served with, so
 *    a script inside a partial fetched later carries a nonce the policy does not name.
 *  - a `<style>` element with no nonce.
 *
 * It is a source scan rather than a render, for the reason {@see ViewSecretScanner} is:
 * rendering every view means booting the container and opening the library database, and a
 * view that is only reached from one page would be scanned only if somebody wrote the case.
 * The file on disk is the whole population.
 *
 * A violation of the first two kinds is invisible to a report-only policy until somebody
 * clicks the control, because a browser reports an inline handler when it fires and not
 * when it parses. That is what makes a static scan the instrument here rather than the
 * console.
 */
final class ViewInlineHandlerScanner
{
    public const string INLINE_HANDLER = 'inline-handler';
    public const string HX_ON = 'hx-on';
    public const string SCRIPT_WITHOUT_NONCE = 'script-without-nonce';
    public const string SCRIPT_IN_PARTIAL = 'script-in-partial';
    public const string STYLE_WITHOUT_NONCE = 'style-without-nonce';

    /**
     * `on*=` as an HTML attribute.
     *
     * The leading `\s` and the `=` are what keep it off prose and off PHP: `onclick` in a
     * sentence has no `=` after it, and `$only = …` is not preceded by a `<`-bearing
     * attribute position. `onerror=` inside a JS string is caught too, which is a false
     * positive worth having, since that string is building markup.
     */
    public const string HANDLER_PATTERN = '/\s(on[a-z]+)\s*=\s*["\']/i';

    /** htmx's own inline-handler spelling, `hx-on:click` and the legacy `hx-on`. */
    private const string HX_ON_PATTERN = '/\shx-on[:a-z-]*\s*=\s*["\']/i';

    /**
     * A `<script>` that is neither a `src` reference nor nonce-bearing.
     *
     * `[^>]*` crosses newlines, which is the point: layout.php writes the module script's
     * `src` on the line below its `<script`, and a line-at-a-time scan reports that tag
     * forever.
     */
    private const string BARE_SCRIPT_PATTERN = '/<script(?![^>]*\bsrc=)(?![^>]*\bnonce=)[\s>]/i';

    /** A `<style>` element with no nonce, in markup or echoed from PHP. */
    private const string BARE_STYLE_PATTERN = '/<style(?![^>]*\bnonce=)[\s>]/i';

    /**
     * A `<script>` with no `src`, which {@see isDataScript} then sorts into code or data.
     *
     * The `type` cannot be tested in this pattern. `[^>]*` stops at the first `>`, and the
     * `?>` closing the PHP that echoes the nonce is one, so a lookahead never reaches the
     * attribute it is looking for.
     */
    private const string EXECUTABLE_SCRIPT_PATTERN = '/<script(?![^>]*\bsrc=)[\s>]/i';

    /**
     * Everything in `$viewRoot` a nonce policy would refuse.
     *
     * @return list<array{file: string, line: int, kind: string, text: string}>
     */
    public static function scan(string $viewRoot): array
    {
        $findings = [];
        foreach (self::viewFiles($viewRoot) as $file) {
            $relative = self::relativePath($viewRoot, $file);
            $contents = (string) file_get_contents($file);
            $lines = explode(chr(10), $contents);

            foreach (
                [
                    self::HX_ON => self::HX_ON_PATTERN,
                    self::INLINE_HANDLER => self::HANDLER_PATTERN,
                    self::SCRIPT_WITHOUT_NONCE => self::BARE_SCRIPT_PATTERN,
                    self::SCRIPT_IN_PARTIAL => self::EXECUTABLE_SCRIPT_PATTERN,
                    self::STYLE_WITHOUT_NONCE => self::BARE_STYLE_PATTERN,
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

                    // hx-on also satisfies the `on*=` shape, and one attribute is one
                    // finding. The hx-on pass runs first and claims it.
                    if ($kind === self::INLINE_HANDLER && self::matches(self::HX_ON_PATTERN, $text)) {
                        continue;
                    }

                    // A page and a layout are rendered as one document, so a script in either
                    // carries that document's own nonce. Only a partial is fetched on its own,
                    // and a data block is never executed wherever it sits.
                    if (
                        $kind === self::SCRIPT_IN_PARTIAL
                        && (!str_starts_with($relative, 'partials/') || self::isDataScript($contents, (int) $match[1]))
                    ) {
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
     * Whether the line is a comment rather than markup.
     *
     * A docblock that quotes `<script>` while explaining the policy is prose, and a `//`
     * line inside a PHP block is too. Both would otherwise be reported forever, and the
     * fix a reader would reach for is to stop writing the explanation.
     */
    private static function isComment(string $line): bool
    {
        $trimmed = ltrim($line);

        return str_starts_with($trimmed, '//')
            || str_starts_with($trimmed, '*')
            || str_starts_with($trimmed, '/*')
            || str_starts_with($trimmed, '<?php //');
    }

    private static function matches(string $pattern, string $line): bool
    {
        return preg_match($pattern, $line) === 1;
    }

    /**
     * Whether the `<script>` starting at `$offset` holds data rather than code.
     *
     * `type="application/json"` is a data block. The browser never runs it, `script-src`
     * never applies to it, and a partial may carry as many as it likes. A module reads one
     * with `JSON.parse(element.textContent)`. So is `type="text/plain"`, in which a long list
     * of cues waits as text until `app/subtitle-step-rows` draws the rows near the screen.
     *
     * The tag is read out rather than matched, because a `?>` inside it is a `>` and every
     * pattern that stops at one stops early. The tag ends at the first `>` that is not the
     * second character of a `?>`.
     */
    private static function isDataScript(string $contents, int $offset): bool
    {
        $length = strlen($contents);
        $from = $offset;

        while ($from < $length) {
            $end = strpos($contents, '>', $from);
            if ($end === false) {
                return false;
            }
            if ($end > 0 && $contents[$end - 1] === '?') {
                $from = $end + 1;
                continue;
            }

            $tag = substr($contents, $offset, $end - $offset);

            return str_contains($tag, 'type="application/json"') || str_contains($tag, 'type="text/plain"');
        }

        return false;
    }

    /** @return list<string> */
    private static function viewFiles(string $viewRoot): array
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($viewRoot, \FilesystemIterator::SKIP_DOTS),
        );

        $files = [];
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    private static function relativePath(string $viewRoot, string $file): string
    {
        $root = PathNormalizer::normalize($viewRoot);
        $normalized = PathNormalizer::normalize($file);

        return str_starts_with($normalized, $root . '/')
            ? substr($normalized, strlen($root) + 1)
            : $normalized;
    }
}
