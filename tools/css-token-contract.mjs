// Acceptance gate: enforce the CSS theme-token contract. Every theme defines the primitives it
// owes, tokens.css derives the role tokens and never defines a primitive, and no token
// reference is cyclic. Run by
// `npm run lint:css`; exit 1 = violation.
//
//   node tools/css-token-contract.mjs

import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";
import postcss from "postcss";
import valueParser from "postcss-value-parser";
import {TONES} from "./css-color-roles.mjs";

const CSS_ROOT = "web/assets";
const TOKENS_FILE = "web/assets/css/app/tokens.css";
const THEMES_DIRECTORY = "web/assets/css/themes";

const PRIMITIVE_TOKENS = [
    "--accent",
    "--accent-content",
    "--accent-highlight",
    "--accent2",
    "--bg-deeper",
    "--bg-elevated",
    "--bg-main",
    "--bg-surface",
    "--frame",
    "--black",
    "--border",
    "--border-hover",
    "--border-muted",
    "--canceled",
    "--changed",
    "--contrast",
    "--danger",
    "--emphasis-l-sign",
    "--gradient-progress-end",
    "--gradient-progress-start",
    "--info",
    "--logo-dark-display",
    "--logo-ink",
    "--logo-light-display",
    "--muted-l-sign",
    "--neutral",
    "--queued",
    "--running",
    "--selected-ground",
    "--shadow-text",
    "--style-amber",
    "--style-amber-fill",
    "--style-black",
    "--style-black-fill",
    "--style-blue",
    "--style-blue-fill",
    "--style-brown",
    "--style-brown-fill",
    "--style-coral",
    "--style-coral-fill",
    "--style-cyan",
    "--style-cyan-fill",
    "--style-gray",
    "--style-gray-fill",
    "--style-green",
    "--style-green-fill",
    "--style-indigo",
    "--style-indigo-fill",
    "--style-lime",
    "--style-lime-fill",
    "--style-orange",
    "--style-orange-fill",
    "--style-pink",
    "--style-pink-fill",
    "--style-purple",
    "--style-purple-fill",
    "--style-red",
    "--style-red-fill",
    "--style-rose",
    "--style-rose-fill",
    "--style-slate",
    "--style-slate-fill",
    "--style-soft-fill-c",
    "--style-soft-fill-l",
    "--style-teal",
    "--style-teal-fill",
    "--style-violet",
    "--style-violet-fill",
    "--style-white",
    "--style-white-fill",
    "--style-yellow",
    "--style-yellow-fill",
    "--success",
    "--task-system",
    "--task-user",
    "--text",
    "--text-disabled",
    "--text-emphasis",
    "--text-muted",
    "--theme-bg-target",
    "--theme-fg-target",
    "--title-tag-amber-fill",
    "--title-tag-band-c-scale",
    "--title-tag-band-l-step",
    "--title-tag-black-fill",
    "--title-tag-blue-fill",
    "--title-tag-brown-fill",
    "--title-tag-coral-fill",
    "--title-tag-cyan-fill",
    "--title-tag-fill-c",
    "--title-tag-fill-l",
    "--title-tag-gray-fill",
    "--title-tag-green-fill",
    "--title-tag-icon-c-scale",
    "--title-tag-icon-l",
    "--title-tag-indigo-fill",
    "--title-tag-lime-fill",
    "--title-tag-neutral-fill",
    "--title-tag-orange-fill",
    "--title-tag-pink-fill",
    "--title-tag-purple-fill",
    "--title-tag-quiet-fill",
    "--title-tag-red-fill",
    "--title-tag-rose-fill",
    "--title-tag-slate-fill",
    "--title-tag-teal-fill",
    "--title-tag-violet-fill",
    "--title-tag-white-fill",
    "--title-tag-yellow-c-step",
    "--title-tag-yellow-fill",
    "--title-tag-yellow-l-step",
    "--warning",
    "--white",
];

// The style palette's color names, each with a solid fill and a text color of its own.
const STYLE_COLORS = PRIMITIVE_TOKENS
    .filter((token) => token.startsWith("--style-") && token.endsWith("-fill"))
    .map((token) => token.slice("--style-".length, -"-fill".length));

// Themes may intentionally override shared role defaults when a palette needs
// tuned component states. These are optional because auto.css inherits the
// light fallback and overrides only the values needed for OS dark mode. Every tone's solid
// hover, its icon and its text at each prominence are among them, because a theme tunes those
// by hand where the derivation in tokens.css falls short.
const THEME_TUNED_ROLES = ["hover", "icon", "icon-selected", "text", "text-emphasis", "text-muted"];
const THEME_OVERRIDE_TOKENS = [
    "--scrollbar-thumb",
    "--ctl-secondary-bg",
    "--ctl-secondary-bg-hover",
    "--ctl-secondary-text",
    "--ctl-secondary-border",
    "--ctl-secondary-border-hover",
    ...TONES.flatMap((tone) => THEME_TUNED_ROLES.map((role) => `--${tone}-${role}`)),
    "--ctl-active-bg",
    "--ctl-active-bg-hover",
    "--ctl-active-border",
    "--ctl-active-border-hover",
    "--ctl-active-text",
    "--ctl-active-text-hover",
    "--ctl-bg",
    "--ctl-bg-hover",
    "--ctl-border",
    "--ctl-border-hover",
    "--ctl-danger-bg",
    "--ctl-danger-bg-hover",
    "--ctl-danger-border",
    "--ctl-danger-border-hover",
    "--ctl-danger-text",
    "--ctl-danger-text-hover",
    "--ctl-ghost-bg",
    "--ctl-ghost-bg-hover",
    "--ctl-ghost-border",
    "--ctl-ghost-border-hover",
    "--ctl-ghost-text",
    "--ctl-ghost-text-hover",
    "--ctl-primary-bg",
    "--ctl-primary-bg-hover",
    "--ctl-primary-border",
    "--ctl-primary-border-hover",
    "--ctl-primary-danger-bg",
    "--ctl-primary-danger-bg-hover",
    "--ctl-primary-danger-border",
    "--ctl-primary-danger-border-hover",
    "--ctl-primary-danger-text",
    "--ctl-primary-danger-text-hover",
    "--ctl-primary-text",
    "--ctl-primary-text-hover",
    "--ctl-primary-warning-bg",
    "--ctl-primary-warning-bg-hover",
    "--ctl-primary-warning-border",
    "--ctl-primary-warning-border-hover",
    "--ctl-primary-warning-text",
    "--ctl-primary-warning-text-hover",
    "--ctl-text",
    "--ctl-text-hover",
    "--ctl-faded-text",
    "--ctl-faded-border",
    "--header-band-ground",
    "--header-glow",
    "--header-chip-bg",
    "--header-chip-bg-hover",
    "--header-overlay",
    "--header-text",
    "--header-tab-bg",
    "--sheet-tab-ground",
    ...STYLE_COLORS.flatMap((name) => [`--style-${name}-content`, `--style-${name}-solid`,
        `--style-${name}-icon-selected`,
        ...["", "-hover", "-selected", "-selected-hover"].flatMap((state) => [`--style-${name}-text${state}`, `--style-${name}-text-highlight${state}`])]),
    "--style-black-on-fill",
    "--style-white-on-fill",
    "--table-bg",
    "--table-bg-hover",
    "--table-bg-selected",
    "--table-bg-selected-hover",
    "--table-divider",
    "--table-folder",
    "--table-folder-bg-shaded",
    "--table-folder-text-dim",
    "--table-text",
    "--text-selected",
    "--bg-selected",
    "--bg-selected-hover",
    "--badge-row-ground",
    // The edge of a control, a chip, or a separator, which a dark theme sets a step stronger
    // than its faint --border, and the Run Task dialog's Recently Used rows, which a dark theme
    // tints.
    "--edge",
    "--task-picker-recent-bg",
    "--task-picker-recent-border",
    // The NFO Files icon's slate blue, which a light theme deepens so the icon stands out on a card.
    "--file-nfo",
    // What a bar behind its number mixes over, which a dark theme makes the row at rest.
    "--shape-behind-ground",
    "--topbar-bg",
    "--topbar-border",
    // The current page's wash in the top bar, which a dark theme mixes in oklab so it reads teal.
    "--topbar-btn-bg-active",
    "--topbar-btn-border-hover",
    "--topbar-btn-text-hover",
    "--topbar-logo",
    "--topbar-search-text",
    "--topbar-text",
    "--warning-content",
];

// These values are supplied by server-rendered inline styles rather than a CSS file.
const RUNTIME_TOKENS = [
    "--media-detail-rating-ground",
    "--style-builder-pill-border",
    "--style-deco-fill-color",
    "--style-deco-fill-ink",
    "--table-row-height",
];

function normalizePath(filePath) {
    return filePath.replaceAll("\\", "/");
}

function isThirdPartyPath(filePath) {
    const normalized = `/${normalizePath(filePath)}`;
    return normalized.includes("/vendor/") || normalized.endsWith(".min.css");
}

function findCssFiles(directory) {
    if (!fs.existsSync(directory)) {
        return [];
    }

    return fs.readdirSync(directory, {withFileTypes: true}).flatMap((entry) => {
        const entryPath = path.join(directory, entry.name);
        if (entry.isDirectory()) {
            return findCssFiles(entryPath);
        }

        return entry.name.endsWith(".css") ? [entryPath] : [];
    });
}

function extractVarReferences(value) {
    const references = [];
    valueParser(value).walk((node) => {
        if (node.type !== "function" || node.value.toLowerCase() !== "var") {
            return;
        }

        const tokenNode = node.nodes.find(
            (child) => child.type === "word" && child.value.startsWith("--"),
        );
        if (tokenNode === undefined) {
            return;
        }

        references.push({
            name: tokenNode.value,
            hasFallback: node.nodes.some(
                (child) => child.type === "div" && child.value === ",",
            ),
        });
    });

    return references;
}

function parseSources(sourceEntries) {
    const parsed = new Map();
    const errors = [];

    for (const [filePath, css] of sourceEntries) {
        if (isThirdPartyPath(filePath)) {
            continue;
        }

        try {
            parsed.set(normalizePath(filePath), postcss.parse(css, {from: filePath}));
        } catch (error) {
            errors.push(`${normalizePath(filePath)}: ${error.reason ?? error.message}`);
        }
    }

    return {parsed, errors};
}

function detectCycles(graph, filePath) {
    const errors = [];
    const visited = new Set();
    const active = new Set();
    const stack = [];

    function visit(token) {
        if (active.has(token)) {
            const cycleStart = stack.indexOf(token);
            const cycle = [...stack.slice(cycleStart), token];
            errors.push(`${filePath}: cyclic token reference: ${cycle.join(" -> ")}`);
            return;
        }
        if (visited.has(token)) {
            return;
        }

        active.add(token);
        stack.push(token);
        for (const dependency of graph.get(token) ?? []) {
            if (graph.has(dependency)) {
                visit(dependency);
            }
        }
        stack.pop();
        active.delete(token);
        visited.add(token);
    }

    for (const token of graph.keys()) {
        visit(token);
    }

    return [...new Set(errors)];
}

function validateTokenContract({
    sourceEntries,
    tokensFile = TOKENS_FILE,
    themeFiles,
    primitiveTokens = PRIMITIVE_TOKENS,
    themeOverrideTokens = THEME_OVERRIDE_TOKENS,
    runtimeTokens = RUNTIME_TOKENS,
}) {
    const normalizedTokensFile = normalizePath(tokensFile);
    const normalizedThemeFiles = themeFiles.map(normalizePath);
    const primitiveSet = new Set(primitiveTokens);
    const themeTokenSet = new Set([...primitiveTokens, ...themeOverrideTokens]);
    const runtimeSet = new Set(runtimeTokens);
    const {parsed, errors} = parseSources(sourceEntries);
    const definitions = new Set(runtimeSet);

    for (const root of parsed.values()) {
        root.walkDecls(/^--/, (declaration) => definitions.add(declaration.prop));
    }

    for (const [filePath, root] of parsed) {
        root.walkDecls((declaration) => {
            for (const reference of extractVarReferences(declaration.value)) {
                if (!definitions.has(reference.name) && !reference.hasFallback) {
                    errors.push(
                        `${filePath}:${declaration.source.start.line}: `
                        + `${reference.name} is referenced without a definition or fallback`,
                    );
                }
            }
        });
    }

    const tokensRoot = parsed.get(normalizedTokensFile);
    if (tokensRoot === undefined) {
        errors.push(`${normalizedTokensFile}: token source is missing`);
    } else {
        const graph = new Map();
        tokensRoot.walkDecls(/^--/, (declaration) => {
            if (primitiveSet.has(declaration.prop)) {
                errors.push(
                    `${normalizedTokensFile}:${declaration.source.start.line}: `
                    + `${declaration.prop} is a theme primitive and must not be defined in tokens.css`,
                );
            }

            // A browser without a feature takes the second definition, and it reads the same tokens.
            const standIn = declaration.parent?.parent?.type === "atrule" && declaration.parent.parent.name === "supports";
            if (standIn && graph.has(declaration.prop)) {
                return;
            }

            if (graph.has(declaration.prop)) {
                errors.push(
                    `${normalizedTokensFile}:${declaration.source.start.line}: `
                    + `${declaration.prop} is defined more than once in tokens.css`,
                );
            }
            graph.set(
                declaration.prop,
                extractVarReferences(declaration.value).map((reference) => reference.name),
            );
        });
        errors.push(...detectCycles(graph, normalizedTokensFile));
    }

    for (const themeFile of normalizedThemeFiles) {
        const themeRoot = parsed.get(themeFile);
        if (themeRoot === undefined) {
            errors.push(`${themeFile}: theme source is missing`);
            continue;
        }

        const themeDefinitions = new Set();
        const graph = new Map();
        themeRoot.walkDecls(/^--/, (declaration) => {
            themeDefinitions.add(declaration.prop);
            if (!themeTokenSet.has(declaration.prop)) {
                errors.push(
                    `${themeFile}:${declaration.source.start.line}: ${declaration.prop} is not `
                    + "an allowed theme token",
                );
            }

            const references = extractVarReferences(declaration.value);
            if (primitiveSet.has(declaration.prop)) {
                for (const reference of references) {
                    if (primitiveSet.has(reference.name)) {
                        continue;
                    }
                    errors.push(
                        `${themeFile}:${declaration.source.start.line}: primitive `
                        + `${declaration.prop} depends on non-primitive ${reference.name}`,
                    );
                }
            }
            graph.set(declaration.prop, references.map((reference) => reference.name));
        });

        const missing = primitiveTokens.filter((token) => !themeDefinitions.has(token));
        if (missing.length > 0) {
            errors.push(`${themeFile}: missing theme primitives: ${missing.join(", ")}`);
        }
        errors.push(...detectCycles(graph, themeFile));
    }

    return [...new Set(errors)].sort();
}

function loadRepositorySources(repositoryRoot) {
    const cssDirectory = path.join(repositoryRoot, CSS_ROOT);
    return findCssFiles(cssDirectory).map((absolutePath) => [
        normalizePath(path.relative(repositoryRoot, absolutePath)),
        fs.readFileSync(absolutePath, "utf8"),
    ]);
}

function validateRepository(repositoryRoot) {
    const themeDirectory = path.join(repositoryRoot, THEMES_DIRECTORY);
    const themeFiles = findCssFiles(themeDirectory).map((absolutePath) =>
        normalizePath(path.relative(repositoryRoot, absolutePath)),
    );
    return {
        errors: validateTokenContract({
            sourceEntries: loadRepositorySources(repositoryRoot),
            themeFiles,
        }),
        themeFiles,
    };
}

function runCli() {
    const {errors, themeFiles} = validateRepository(process.cwd());

    if (errors.length > 0) {
        process.stderr.write(`CSS token contract failed:\n${errors.map((error) => `- ${error}`).join("\n")}\n`);
        process.exitCode = 1;
        return;
    }

    process.stdout.write(
        `CSS token contract passed (${themeFiles.length} themes, ${PRIMITIVE_TOKENS.length} required primitives).\n`,
    );
}

const isCli = process.argv[1] !== undefined
    && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);

if (isCli) {
    runCli();
}

export {
    PRIMITIVE_TOKENS,
    THEME_OVERRIDE_TOKENS,
    extractVarReferences,
    isThirdPartyPath,
    validateRepository,
    validateTokenContract,
};
