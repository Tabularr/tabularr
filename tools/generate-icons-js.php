<?php

declare(strict_types=1);

/**
 * Regenerates web/assets/js/app/icons.js from App\Web\Config\Icon.
 *
 * There is no bundler and no build step, so the JS side of the icon catalog is a checked-in
 * generated module, the same arrangement as tests/Unit/Kernel/fixtures/definition-keys.txt.
 * Run this after adding or changing an Icon case and commit the result; the gate
 * (IconCatalogConsistencyTest) regenerates the file in memory and byte-compares, so a stale
 * copy fails the build rather than drifting quietly.
 *
 *     php tools/generate-icons-js.php
 *
 * The file is written with LF endings and no BOM. That is load-bearing: the gate compares
 * bytes, so a CRLF rewrite is a red build, not a silent difference.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Web\Config\Icon;

/**
 * Renders the full source of web/assets/js/app/icons.js.
 *
 * Shared with the gate so the check runs against this exact renderer rather than a second
 * copy of the format that could itself drift.
 */
function icons_js_source(): string
{
    $classes = [];
    $glyphs  = [];
    foreach (Icon::cases() as $case) {
        $key = json_encode($case->value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $classes[] = '    ' . $key . ': ' . json_encode($case->classes(), JSON_THROW_ON_ERROR) . ',';
        $glyphs[]  = '    ' . $key . ': ' . json_encode($case->glyph(), JSON_THROW_ON_ERROR) . ',';
    }

    $classBlock = implode("\n", $classes);
    $glyphBlock = implode("\n", $glyphs);

    return <<<JS
        /**
         * Generated file. Do not edit by hand.
         *
         * Regenerate with `php tools/generate-icons-js.php` after changing App\\Web\\Config\\Icon,
         * and commit the result in the same commit. IconCatalogConsistencyTest byte-compares this
         * file against the enum, so an edit here is reverted by the next regeneration and a stale
         * copy fails the build.
         *
         * The PHP enum is the authority; this is its delivery to the browser. Keys are meanings
         * rather than glyphs, and several keys deliberately share a glyph.
         */

        /**
         * Every cataloged icon as a ready-to-use class string.
         *
         * @type {Readonly<Record<string, string>>}
         */
        export const ICONS = Object.freeze({
        {$classBlock}
        });

        /**
         * The same icons as bare glyph tokens, with no style prefix. It serves the few call sites
         * that store or compare a glyph rather than render one.
         *
         * @type {Readonly<Record<string, string>>}
         */
        export const ICON_GLYPHS = Object.freeze({
        {$glyphBlock}
        });

        /**
         * @param {string} key A key of {@link ICONS}.
         * @returns {string} The full class string, e.g. "fa-solid fa-list-check".
         * @throws {Error} If the key is not in the catalog. A typo must not render a blank icon.
         */
        export function iconClasses(key) {
            const classes = ICONS[key];
            if (classes === undefined) {
                throw new Error(`Unknown icon key: \${key}`);
            }
            return classes;
        }

        /**
         * @param {string} key A key of {@link ICON_GLYPHS}.
         * @returns {string} The bare glyph token, e.g. "fa-list-check".
         * @throws {Error} If the key is not in the catalog.
         */
        export function iconGlyph(key) {
            const glyph = ICON_GLYPHS[key];
            if (glyph === undefined) {
                throw new Error(`Unknown icon key: \${key}`);
            }
            return glyph;
        }

        /**
         * Markup for a decorative icon, matching the PHP enum's html() byte for byte.
         *
         * @param {string} key A key of {@link ICONS}.
         * @param {string} [extra] Additional classes for the `<i>` element.
         * @returns {string}
         */
        export function iconHtml(key, extra = "") {
            const classes = iconClasses(key) + (extra === "" ? "" : " " + extra);
            return `<i class="\${classes}" aria-hidden="true"></i>`;
        }

        JS;
}

$invokedAs = $_SERVER['argv'] ?? [];
$isDirectRun = PHP_SAPI === 'cli'
    && is_array($invokedAs)
    && isset($invokedAs[0])
    && is_string($invokedAs[0])
    && realpath($invokedAs[0]) === realpath(__FILE__);

if ($isDirectRun) {
    $target = __DIR__ . '/../web/assets/js/app/icons.js';
    $bytes  = file_put_contents($target, icons_js_source());

    if ($bytes === false) {
        fwrite(STDERR, "Failed to write {$target}\n");
        exit(1);
    }

    echo 'Wrote ' . count(Icon::cases()) . " icons to web/assets/js/app/icons.js ({$bytes} bytes)\n";
}
