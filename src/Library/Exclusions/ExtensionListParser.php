<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

/**
 * Turns what a user typed into an exclusion field into a list of bare lowercase extensions.
 *
 * It accepts commas, newlines and spaces as separators, tolerates a leading dot, and expands
 * an `@group` reference against the extension groups from the Scanning settings page.
 * `@image, nfo, .txt` is 14 extensions. The `@` reference is what connects the
 * extension-groups table to something that acts on it.
 *
 * An unknown group name resolves to nothing and is reported through {@see parse()}'s
 * `$unknownGroups` out-parameter, so the caller can warn rather than excluding zero files
 * without saying so. Nothing here throws, because a scan must not die on a settings value.
 *
 * Both lists de-duplicate through an array key and both cast back to string. PHP turns an
 * all-digit array key into an int, so `123` typed into either field comes back as `int(123)`
 * in a declared `list<string>`. Neither list survives that: an extension reaches
 * {@see ScanExclusionPolicy::toSet()}, which calls `trim()` on it under `strict_types`, and a
 * pattern reaches {@see GlobPattern::compile()}, whose parameter is typed `string`. Both are
 * an uncaught `TypeError` out of a settings value. `.123` is a split-archive part and a bare
 * `123` is a legal glob, so both are things a user can type.
 */
final class ExtensionListParser
{
    /**
     * @param array<string, list<string>> $groups   Merged extension groups (built-in + overrides).
     * @param list<string>                $unknownGroups Filled with any `@name` that matched no group.
     * @return list<string> Lowercase, dot-less, de-duplicated, in first-seen order.
     */
    public static function parse(string $raw, array $groups, array &$unknownGroups = []): array
    {
        $unknownGroups = [];
        $tokens = preg_split('/[\s,;]+/', strtolower(trim($raw)));
        if ($tokens === false) {
            return [];
        }

        $resolved = [];
        foreach ($tokens as $token) {
            $token = ltrim(trim($token), '.');
            if ($token === '') {
                continue;
            }

            if ($token[0] !== '@') {
                $resolved[$token] = true;
                continue;
            }

            $groupName = substr($token, 1);
            if (!isset($groups[$groupName])) {
                $unknownGroups[] = $groupName;
                continue;
            }

            foreach ($groups[$groupName] as $extension) {
                $extension = ltrim(strtolower(trim($extension)), '.');
                if ($extension !== '') {
                    $resolved[$extension] = true;
                }
            }
        }

        return array_map(static fn(int|string $extension): string => (string) $extension, array_keys($resolved));
    }

    /**
     * Splits a patterns field into individual globs.
     *
     * Newlines are the only separator, because a comma is legal in a filename and a path rule
     * is more likely to contain one than to want it as a separator, which is the opposite of
     * the extension field's trade-off.
     *
     * @return list<string>
     */
    public static function parsePatterns(string $raw): array
    {
        $lines = preg_split('/\R/', trim($raw));
        if ($lines === false) {
            return [];
        }

        $patterns = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $patterns[$line] = true;
            }
        }

        return array_map(static fn(int|string $pattern): string => (string) $pattern, array_keys($patterns));
    }
}
