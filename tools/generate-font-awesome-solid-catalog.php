<?php

declare(strict_types=1);

/**
 * Generates the browser-searchable Font Awesome Free solid catalog.
 *
 * The application ships Font Awesome as one minified stylesheet. Its solid icon
 * declarations are the block between the first solid glyph and the brands font
 * marker. CSS declaration order does not identify canonical names, so alias
 * metadata from the matching Font Awesome release resolves each shared glyph.
 * Each entry also carries the search terms Font Awesome publishes for the icon,
 * which the icon picker searches by after the names.
 *
 *     php tools/generate-font-awesome-solid-catalog.php
 *
 * The search terms come from `metadata/icons.json` in the Font Awesome Free release
 * package of the same version, which is licensed MIT because it is neither a font nor
 * an icon. Pass that file to read the terms again into the terms file the generator
 * reads, before it writes the catalog:
 *
 *     php tools/generate-font-awesome-solid-catalog.php --terms-from=<release>/metadata/icons.json
 */

/** The Font Awesome Free release both metadata files come from. */
const FONT_AWESOME_METADATA_VERSION = '6.5.1';

/** The terms file the generator reads, beside the alias file. */
const FONT_AWESOME_TERMS_PATH = __DIR__ . '/font-awesome-free-6.5.1-search-terms.json';

/**
 * Reads the search terms of every free solid icon from a release's `metadata/icons.json`.
 *
 * The file is read as data and nothing in it runs. A term is lowercased and trimmed, and
 * a term an icon lists twice is kept once, in the order Font Awesome gives them.
 *
 * @return array<string, list<string>> The terms, keyed by the icon's class.
 */
function font_awesome_search_terms_from_metadata(string $iconsJsonPath): array
{
    $json = file_get_contents($iconsJsonPath);
    if ($json === false) {
        throw new RuntimeException('Could not read the Font Awesome icon metadata: ' . $iconsJsonPath);
    }
    $icons = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($icons)) {
        throw new RuntimeException('The Font Awesome icon metadata is not an object of icons.');
    }

    $terms = [];
    // json_decode() makes the digit icons' keys, "0" to "9", integers, so the key is cast.
    foreach ($icons as $key => $icon) {
        $name = (string) $key;
        if (!is_array($icon) || !in_array('solid', (array) ($icon['free'] ?? []), true)) {
            continue;
        }
        $published = $icon['search']['terms'] ?? [];
        if (!is_array($published)) {
            throw new RuntimeException('The Font Awesome icon metadata has no list of terms for: ' . $name);
        }
        $words = [];
        foreach ($published as $term) {
            $term = is_string($term) ? mb_strtolower(trim($term)) : '';
            if ($term !== '' && !in_array($term, $words, true)) {
                $words[] = $term;
            }
        }
        $terms['fa-' . $name] = $words;
    }
    ksort($terms, SORT_STRING);

    return $terms;
}

/**
 * Renders the terms file the generator reads, one icon to a line.
 *
 * @param array<string, list<string>> $terms
 */
function font_awesome_search_terms_file(array $terms): string
{
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
    $source = 'https://github.com/FortAwesome/Font-Awesome/releases/download/'
        . FONT_AWESOME_METADATA_VERSION . '/fontawesome-free-' . FONT_AWESOME_METADATA_VERSION
        . '-web.zip, metadata/icons.json';
    $lines = [];
    foreach ($terms as $name => $words) {
        $lines[] = '    ' . json_encode((string) $name, $flags) . ': ' . json_encode($words, $flags);
    }

    return "{
  \"version\": " . json_encode(FONT_AWESOME_METADATA_VERSION, $flags) . ",
"
        . '  "source": ' . json_encode($source, $flags) . ",
"
        . "  \"license\": \"MIT\",
"
        . "  \"terms\": {
" . implode(",
", $lines) . "
  }
}
";
}

/**
 * Reads the terms file the generator takes the search terms from.
 *
 * @return array<string, list<string>>
 */
function font_awesome_search_terms(): array
{
    $json = file_get_contents(FONT_AWESOME_TERMS_PATH);
    if ($json === false) {
        throw new RuntimeException('Could not read the Font Awesome search terms.');
    }
    $file = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($file) || ($file['version'] ?? null) !== FONT_AWESOME_METADATA_VERSION
        || !is_array($file['terms'] ?? null)) {
        throw new RuntimeException('The Font Awesome search terms have an unexpected format or version.');
    }

    return $file['terms'];
}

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
    $termMap = font_awesome_search_terms();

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
        if (!isset($termMap[$canonical])) {
            throw new RuntimeException('The Font Awesome search terms have no entry for: ' . $canonical);
        }
        $entries[] = [
            'name' => $canonical,
            'aliases' => array_values(array_diff($tokens, [$canonical])),
            'terms' => $termMap[$canonical],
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
        $terms = json_encode($entry['terms'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $catalogLines[] = '    {';
        $catalogLines[] = "        \"name\": {$name},";
        $catalogLines[] = "        \"aliases\": {$aliases},";
        $catalogLines[] = "        \"terms\": {$terms},";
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
         * byte-compares this module with the stylesheet. The terms are the search
         * terms Font Awesome publishes for each icon.
         *
         * @type {ReadonlyArray<Readonly<{name: string, aliases: readonly string[], terms: readonly string[]}>>}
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
    foreach (array_slice($arguments, 1) as $argument) {
        if (is_string($argument) && str_starts_with($argument, '--terms-from=')) {
            $termsFile = font_awesome_search_terms_file(
                font_awesome_search_terms_from_metadata(substr($argument, strlen('--terms-from='))),
            );
            if (file_put_contents(FONT_AWESOME_TERMS_PATH, $termsFile) === false) {
                fwrite(STDERR, 'Failed to write ' . FONT_AWESOME_TERMS_PATH . "\n");
                exit(1);
            }
        }
    }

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
