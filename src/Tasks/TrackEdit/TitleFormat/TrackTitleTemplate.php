<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\TitleFormat;

/**
 * The pure title-template renderer. It substitutes tokens and then cleans the result. It is
 * kept byte-for-byte in step with `web/assets/js/app/title-template.js`, and the shared
 * parity fixture tests/Fixtures/title-format-parity.json runs the same cases through both.
 * {@see \App\Tasks\TrackEdit\Compiler\TrackTitleTransformer} reuses {@see clean()}, so the
 * recipe path and the modal share one cleanup.
 *
 * `{a|b|c}` takes the first non-empty alternative, meaning the first whose trimmed value is
 * not empty. `{a}|{b}` is a literal separator rather than an or-chain.
 */
final class TrackTitleTemplate
{
    /**
     * One `{token}` or one `{a|b|c}` or-chain. Whitespace around each `|` is accepted, and
     * the chip editor serializes without it.
     */
    public const string TOKEN_PATTERN = '/\{([a-z_]+(?:\s*\|\s*[a-z_]+)*)\}/';

    /**
     * Substitute `{token}` occurrences from the resolved context, rendering a missing key
     * as empty, then clean. `{a|b}` picks the first non-empty alternative. Rendering is
     * idempotent.
     *
     * @param array<string, string> $context token id => resolved value
     */
    public static function render(string $template, array $context): string
    {
        return self::clean(self::substitute($template, $context));
    }

    /**
     * Substitute `{token}` occurrences as {@see self::render()} does, and leave the text
     * around them as it is.
     *
     * @param array<string, string> $context token id => resolved value
     */
    public static function substitute(string $template, array $context): string
    {
        return preg_replace_callback(
            self::TOKEN_PATTERN,
            static fn(array $match): string => self::firstNonEmpty($match[1], $context),
            $template,
        ) ?? $template;
    }

    /**
     * Token ids in a template, flattening `{a|b}` chains. The recipe parser uses it so
     * `{properties|language_name}` reads as two known ids rather than one unknown one.
     *
     * @return list<string>
     */
    public static function tokenIds(string $template): array
    {
        preg_match_all(self::TOKEN_PATTERN, $template, $matches);
        $ids = [];
        foreach ($matches[1] as $expr) {
            foreach (self::splitExpr($expr) as $id) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param array<string, string> $context
     */
    private static function firstNonEmpty(string $expr, array $context): string
    {
        foreach (self::splitExpr($expr) as $id) {
            $value = (string) ($context[$id] ?? '');
            if (trim($value) !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private static function splitExpr(string $expr): array
    {
        $parts = preg_split('/\s*\|\s*/', $expr);
        if (!is_array($parts)) {
            return [];
        }
        $ids = [];
        foreach ($parts as $part) {
            if ($part !== '') {
                $ids[] = $part;
            }
        }

        return $ids;
    }

    /**
     * Cleanup, in order: drop empty bracket pairs, collapse whitespace and trim, then strip
     * dangling separators at either end. Text that is not valid UTF-8 fails a `/u` match and
     * is trimmed alone.
     */
    public static function clean(string $value): string
    {
        $value = preg_replace('/[(\[]\s*[)\]]/u', '', $value) ?? $value;
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        return preg_replace('/^[\s\-\x{2013}|\x{00B7},]+|[\s\-\x{2013}|\x{00B7},]+$/u', '', $value) ?? $value;
    }
}
