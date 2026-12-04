<?php

declare(strict_types=1);

/**
 * Generates the browser-searchable Font Awesome Free solid catalog.
 *
 * The application ships Font Awesome as one minified stylesheet. Its solid icon
 * declarations are the block between the first solid glyph and the brands font
 * marker. CSS declaration order does not identify canonical names, so alias
 * metadata from the matching Font Awesome release resolves each shared glyph.
 *
 *     php tools/generate-font-awesome-solid-catalog.php
 */

/**
 * Render the generated ES module from the bundled Font Awesome stylesheet.
 */
function font_awesome_solid_catalog_source(): string
{
    $stylesheetPath = __DIR__ . '/../web/assets/fontawesome/css/all.min.css';
    $stylesheet = file_get_contents($stylesheetPath);
    if ($stylesheet === false) {
        throw new RuntimeException('Could not read the bundled Font Awesome stylesheet.');
    }

    $metadataPath = __DIR__ . '/font-awesome-free-6.5.1-aliases.json';
    $metadataJson = file_get_contents($metadataPath);
    if ($metadataJson === false) {
        throw new RuntimeException('Could not read the Font Awesome alias metadata.');
    }
    $metadata = json_decode($metadataJson, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($metadata) || ($metadata['version'] ?? null) !== '6.5.1'
        || !is_array($metadata['aliases'] ?? null)) {
        throw new RuntimeException('Font Awesome alias metadata has an unexpected format or version.');
    }
    /** @var array<string, list<string>> $aliasMap */
    $aliasMap = $metadata['aliases'];

    $solidStart = strpos($stylesheet, '.fa-0:before');
    $brandsStart = strpos($stylesheet, '--fa-font-brands');
    if ($solidStart === false || $brandsStart === false || $brandsStart <= $solidStart) {
        throw new RuntimeException('Could not locate the Font Awesome solid declaration block.');
    }

    $solidCss = substr($stylesheet, $solidStart, $brandsStart - $solidStart);
    preg_match_all(
        '~((?:\\.fa-[a-z0-9-]+:before,?)+)\\{content:"\\\\([0-9a-f]+)"\\}~',
        $solidCss,
        $declarations,
        PREG_SET_ORDER,
    );

    $entries = [];
    foreach ($declarations as $declaration) {
        preg_match_all('~\\.fa-([a-z0-9-]+):before~', $declaration[1], $names);
        $tokens = array_values(array_unique(array_map(
            static fn(string $name): string => 'fa-' . $name,
            $names[1],
        )));
        if ($tokens === []) {
            continue;
        }

        $canonicalMatches = array_values(array_filter(
            $tokens,
            static function (string $candidate) use ($tokens, $aliasMap): bool {
                $knownAliases = $aliasMap[$candidate] ?? [];
                return count(array_diff($tokens, [$candidate], $knownAliases)) === 0;
            },
        ));
        if (count($tokens) > 1 && count($canonicalMatches) !== 1) {
            throw new RuntimeException(
                'Could not resolve one canonical Font Awesome name for: ' . implode(', ', $tokens),
            );
        }
        $canonical = $canonicalMatches[0] ?? $tokens[0];
        $entries[] = [
            'name' => $canonical,
            'aliases' => array_values(array_diff($tokens, [$canonical])),
        ];
    }

    usort(
        $entries,
        static fn(array $left, array $right): int => $left['name'] <=> $right['name'],
    );

    $catalogLines = ['['];
    foreach ($entries as $entry) {
        $name = json_encode($entry['name'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $aliases = json_encode($entry['aliases'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $catalogLines[] = '    {';
        $catalogLines[] = "        \"name\": {$name},";
        $catalogLines[] = "        \"aliases\": {$aliases},";
        $catalogLines[] = '    },';
    }
    $catalogLines[] = ']';
    $catalog = implode("\n", $catalogLines);

    return <<<JS
        /**
         * Generated file. Do not edit by hand.
         *
         * Regenerate with `php tools/generate-font-awesome-solid-catalog.php` after
         * replacing the bundled Font Awesome assets. The PHPUnit consistency gate
         * byte-compares this module with the stylesheet.
         *
         * @type {ReadonlyArray<Readonly<{name: string, aliases: readonly string[]}>>}
         */
        export const FONT_AWESOME_SOLID_CATALOG = Object.freeze({$catalog});

        JS;
}

$arguments = $_SERVER['argv'] ?? [];
$directRun = PHP_SAPI === 'cli'
    && is_array($arguments)
    && isset($arguments[0])
    && is_string($arguments[0])
    && realpath($arguments[0]) === realpath(__FILE__);

if ($directRun) {
    $target = __DIR__ . '/../web/assets/js/app/font-awesome-solid-catalog.js';
    $source = font_awesome_solid_catalog_source();
    $bytes = file_put_contents($target, $source);
    if ($bytes === false) {
        fwrite(STDERR, "Failed to write {$target}\n");
        exit(1);
    }

    preg_match_all('/"name":/', $source, $matches);
    echo 'Wrote ' . count($matches[0])
        . " Font Awesome solid icons to web/assets/js/app/font-awesome-solid-catalog.js ({$bytes} bytes)\n";
}
