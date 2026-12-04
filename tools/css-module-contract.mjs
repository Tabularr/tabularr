// Acceptance gate: enforce CSS module ownership — a rule that belongs to one module's family
// must not be duplicated into a sibling module. Run by `npm run lint:css`; exit 1 = violation.
//
//   node tools/css-module-contract.mjs

import fs from "node:fs";
import path from "node:path";
import {fileURLToPath} from "node:url";
import postcss from "postcss";

const CSS_DIRECTORY = "web/assets/css/app";
const SUBSTANTIAL_DECLARATION_COUNT = 8;
const FAMILY_DECLARATION_COUNT = 4;

const OWNERSHIP_FAMILIES = [
    [
        "settings.css",
        "settings-shell.css",
        "settings-connections.css",
        "settings-libraries.css",
        "settings-api.css",
        "settings-schedules.css",
        "settings-logs.css",
        "settings-events.css",
    ],
    [
        "edit-tracks.css",
        "edit-tracks-bulk.css",
        "edit-tracks-presets.css",
    ],
    ["library-stats-panel.css", "media-detail-panel.css", "media-panel.css"],
];

// These shared modules have intentionally narrow selector namespaces. Feature
// modules may compose their classes, but shared modules must not learn feature
// wrapper names in order to provide a variant.
const STRICT_MODULES = {
    "buttons.css": {
        owns: [
            /\.btn(?:\b|-)/,
            /\.segmented-control(?:\b|_)/,
            /\.button-icon(?:\b|-)/,
        ],
    },
    "combobox.css": {
        owns: [/\.combobox(?:\b|[-_])/],
        forbids: [
            /\.(?:lib-scan-combo|path-actions-combo|path-nav-scan-combo|sched-actions-combo)/,
        ],
    },
    "forms.css": {
        owns: [
            /\.(?:field|field-group|field-help)(?:\b|-)/,
            /\.control(?:\b|-)/,
            /^label small$/,
        ],
    },
    "layout.css": {
        owns: [/\.(?:app|content|topbar|brand|mem|page)(?:\b|-)/],
        forbids: [/\.(?:toolbar|combobox)(?:\b|-)/],
    },
    "modals.css": {
        owns: [/\.(?:modal|confirm)(?:\b|-)/],
    },
    "logo.css": {
        owns: [/\.logo(?:\b|-)/],
    },
    // The topbar system menu owns a control, a dropdown and the full-screen overlay
    // shown while the server restarts — the last of which is not a layout concern,
    // which is why it is its own module rather than a section of layout.css.
    "system-menu.css": {
        owns: [/\.(?:system-menu|power-overlay)(?:\b|-)/],
    },
    "shared-builder.css": {
        owns: [/\.(?:shared-builder|preset-dropdown)(?:\b|[-_])/],
    },
    "toolbar.css": {
        owns: [
            /\.(?:toolbar|filter-preset|content-header|view-toggle|detail-shell)(?:\b|-)/,
        ],
        forbids: [
            /\.(?:preset-dropdown|path-filter|ghost-button|fa-rotate-90)(?:\b|[-_])/,
        ],
    },
};

function normalizePath(filePath) {
    return filePath.replaceAll("\\", "/");
}

function atRuleContext(rule) {
    const ancestors = [];

    for (let node = rule.parent; node; node = node.parent) {
        if (node.type === "atrule") {
            ancestors.unshift(`@${node.name} ${node.params}`);
        }
    }

    return ancestors.join(" > ");
}

function isKeyframeRule(rule) {
    for (let node = rule.parent; node; node = node.parent) {
        if (node.type === "atrule" && /keyframes$/iu.test(node.name)) {
            return true;
        }
    }

    return false;
}

function declarationSignature(rule) {
    const declarations = [];

    rule.each((node) => {
        if (node.type === "decl") {
            declarations.push(
                `${node.prop}:${node.value}${node.important ? "!important" : ""}`,
            );
        }
    });

    return declarations.sort().join(";");
}

function parseSources(sourceEntries) {
    const parsed = new Map();
    const errors = [];

    for (const [filePath, source] of sourceEntries) {
        const normalizedPath = normalizePath(filePath);
        try {
            parsed.set(normalizedPath, postcss.parse(source, {from: normalizedPath}));
        } catch (error) {
            errors.push(`${normalizedPath}: ${error.reason ?? error.message}`);
        }
    }

    return {parsed, errors};
}

function recordDuplicateBlocks({
    parsed,
    files,
    minimumDeclarations,
    label,
    errors,
}) {
    const blocks = new Map();
    const fileSet = new Set(files);

    for (const [filePath, root] of parsed) {
        const file = path.posix.basename(filePath);
        if (!fileSet.has(file)) {
            continue;
        }

        root.walkRules((rule) => {
            const declarationCount = rule.nodes.filter((node) => node.type === "decl").length;
            if (declarationCount < minimumDeclarations) {
                return;
            }

            const signature = declarationSignature(rule);
            const owners = blocks.get(signature) ?? [];
            owners.push(`${file}:${rule.source.start.line}:${rule.selector}`);
            blocks.set(signature, owners);
        });
    }

    for (const owners of blocks.values()) {
        const ownerFiles = new Set(owners.map((owner) => owner.split(":", 1)[0]));
        if (ownerFiles.size > 1) {
            errors.push(`${label}: duplicate declaration block: ${owners.join(" | ")}`);
        }
    }
}

function validateModuleContract({
    sourceEntries,
    ownershipFamilies = OWNERSHIP_FAMILIES,
    strictModules = STRICT_MODULES,
    substantialDeclarationCount = SUBSTANTIAL_DECLARATION_COUNT,
    familyDeclarationCount = FAMILY_DECLARATION_COUNT,
}) {
    const {parsed, errors} = parseSources(sourceEntries);
    const selectorOwners = new Map();

    for (const [filePath, root] of parsed) {
        const file = path.posix.basename(filePath);
        const strictContract = strictModules[file];

        root.walkRules((rule) => {
            if (isKeyframeRule(rule)) {
                return;
            }

            for (const selector of rule.selectors ?? []) {
                const normalizedSelector = selector.trim();
                const selectorKey = `${atRuleContext(rule)}::${normalizedSelector}`;
                const owners = selectorOwners.get(selectorKey) ?? [];
                owners.push(`${file}:${rule.source.start.line}`);
                selectorOwners.set(selectorKey, owners);

                if (strictContract === undefined) {
                    continue;
                }

                if (!strictContract.owns.some((pattern) => pattern.test(normalizedSelector))) {
                    errors.push(
                        `${file}:${rule.source.start.line}: selector is outside the module's `
                        + `owned namespace: ${normalizedSelector}`,
                    );
                }

                for (const pattern of strictContract.forbids ?? []) {
                    if (pattern.test(normalizedSelector)) {
                        errors.push(
                            `${file}:${rule.source.start.line}: selector references a `
                            + `feature-owned hook: ${normalizedSelector}`,
                        );
                    }
                }
            }
        });
    }

    for (const [selector, owners] of selectorOwners) {
        const ownerFiles = new Set(owners.map((owner) => owner.split(":", 1)[0]));
        if (ownerFiles.size > 1) {
            errors.push(`duplicate selector context ${selector}: ${owners.join(", ")}`);
        }
    }

    const allFiles = [...parsed.keys()].map((filePath) => path.posix.basename(filePath));
    recordDuplicateBlocks({
        parsed,
        files: allFiles,
        minimumDeclarations: substantialDeclarationCount,
        label: "application CSS",
        errors,
    });

    for (const family of ownershipFamilies) {
        recordDuplicateBlocks({
            parsed,
            files: family,
            minimumDeclarations: familyDeclarationCount,
            label: family.join(", "),
            errors,
        });
    }

    return [...new Set(errors)].sort();
}

function loadRepositorySources(repositoryRoot) {
    const directory = path.join(repositoryRoot, CSS_DIRECTORY);
    return fs.readdirSync(directory, {withFileTypes: true})
        .filter((entry) => entry.isFile() && entry.name.endsWith(".css"))
        .map((entry) => {
            const absolutePath = path.join(directory, entry.name);
            return [
                normalizePath(path.relative(repositoryRoot, absolutePath)),
                fs.readFileSync(absolutePath, "utf8"),
            ];
        });
}

function validateRepository(repositoryRoot) {
    return validateModuleContract({sourceEntries: loadRepositorySources(repositoryRoot)});
}

function runCli() {
    const errors = validateRepository(process.cwd());
    if (errors.length > 0) {
        process.stderr.write(
            `CSS module contract failed:\n${errors.map((error) => `- ${error}`).join("\n")}\n`,
        );
        process.exitCode = 1;
        return;
    }

    process.stdout.write("CSS module contract passed.\n");
}

const isCli = process.argv[1] !== undefined
    && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);

if (isCli) {
    runCli();
}

export {
    FAMILY_DECLARATION_COUNT,
    OWNERSHIP_FAMILIES,
    STRICT_MODULES,
    SUBSTANTIAL_DECLARATION_COUNT,
    atRuleContext,
    declarationSignature,
    validateModuleContract,
    validateRepository,
};
