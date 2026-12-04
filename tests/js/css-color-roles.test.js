import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import {afterEach, describe, expect, it} from "vitest";
import {analyze, describe as describeViolation, loadRepository, parseRoleName} from "../../tools/css-color-roles.mjs";

// tools/css-color-roles.mjs holds every color token to the role grammar. These tests plant one
// violation per rule in a small tree, check that a clean tree passes, and run it on this tree,
// where every violation fails.

const ROOT = path.resolve(import.meta.dirname, "..", "..");
const TOKENS = "web/assets/css/app/tokens.css";
const THEME = "web/assets/css/themes/light.css";

const CLEAN = {
    [TOKENS]: `:root {
        --text-xs: 0.78rem;
        --warning-bg: color-mix(in oklch, var(--warning) 10%, transparent);
        --ctl-focus-ring: color-mix(in oklch, var(--accent) 10%, transparent);
    }`,
    [THEME]: `:root {
        --accent: oklch(0.6 0.1 185);
        --warning: oklch(0.78 0.16 62);
        --warning-text: oklch(0.545 0.122 62);
        --text: oklch(0.38 0.02 220);
        --bg-surface: oklch(0.97 0 0);
        --muted-l-sign: 1;
    }`,
    "web/assets/css/app/badge.css": `.badge {
        --badge-wash: color-mix(in oklch, var(--badge-tone) 10%, transparent);
        background: var(--warning-bg);
        color: var(--warning-text);
        border-color: var(--warning);
        font-size: var(--text-xs);
    }
    .badge--quiet { color: var(--text); background: var(--bg-surface); box-shadow: 0 0 0 2px var(--ctl-focus-ring); }`,
};

function run(sheets, references = {}) {
    return analyze({cssEntries: Object.entries({...CLEAN, ...sheets}), referenceEntries: Object.entries(references)});
}

function rulesOf(violations) {
    return violations.map((violation) => `${violation.rule} ${violation.expression}`);
}

describe("the role grammar", () => {
    it.each([
        ["--warning", {tone: "warning", role: undefined, prominence: undefined, states: []}],
        ["--warning-hover", {tone: "warning", role: undefined, prominence: undefined, states: ["hover"]}],
        ["--warning-text-muted", {tone: "warning", role: "text", prominence: "muted", states: []}],
        ["--accent2-bg-emphasis", {tone: "accent2", role: "bg", prominence: "emphasis", states: []}],
        ["--text-emphasis", {role: "text", prominence: "emphasis", states: []}],
        ["--text-disabled", {role: "text", prominence: undefined, states: ["disabled"]}],
        ["--border-muted", {role: "border", prominence: "muted", states: []}],
        ["--bg-elevated", {role: "bg", level: "elevated", states: []}],
        ["--bg-selected-hover", {role: "bg", level: undefined, states: ["selected", "hover"]}],
    ])("reads %s", (name, slots) => {
        expect(parseRoleName(name)).toEqual(slots);
    });

    it.each([
        "--warning-10", "--accent-soft-20", "--danger-strong", "--accent-alt", "--muted", "--text-primary",
        "--border-color", "--bg", "--warning-bg-surface", "--bg-hover-selected", "--text-muted-emphasis",
        "--warning-text-on-primary", "--emphasis-text",
    ])("rejects %s", (name) => {
        expect(parseRoleName(name)).toBeNull();
    });
});

describe("the color roles checker", () => {
    it("passes a clean tree", () => {
        expect(run({})).toEqual([]);
    });

    it("fails a declared name outside the grammar (CR1)", () => {
        const violations = run({[TOKENS]: `${CLEAN[TOKENS]} :root { --warning-25: color-mix(in oklch, var(--warning) 25%, transparent); }`}, {"src/View.php": "var(--warning-25)"});

        expect(rulesOf(violations)).toContain("CR1 --warning-25");
    });

    it("skips a token that holds no color, such as a type size", () => {
        expect(rulesOf(run({}))).not.toContain("CR1 --text-xs");
    });

    it("fails an amount token used in a stylesheet or a view (CR2)", () => {
        const violations = run({
            [TOKENS]: `${CLEAN[TOKENS]} :root { --accent-10: color-mix(in oklch, var(--accent) 10%, transparent); }`,
            "web/assets/css/app/menu.css": ".menu-item:hover { background: var(--accent-10); } .menu-item.is-on { background: var(--accent-10); }",
        }, {"src/Web/Services/Icon.php": "'style' => 'color: var(--accent-10)'"});

        expect(violations.filter((violation) => violation.rule === "CR2")).toEqual([
            {rule: "CR2", file: "src/Web/Services/Icon.php", expression: "--accent-10", count: 1},
            {rule: "CR2", file: "web/assets/css/app/menu.css", expression: "--accent-10", count: 2},
        ]);
    });

    it("fails a local mix of a theme color, including one in a fallback (CR3)", () => {
        const violations = run({
            "web/assets/css/app/menu.css": `.menu-item { background: color-mix(in oklch, var(--bg-surface) 88%, var(--accent) 12%); }
                .menu-tag { background: color-mix(in oklch, var(--tag-color, var(--accent)) 20%, transparent); }
                .menu-mark { color: oklch(from var(--warning) calc(l - 0.1) c h); }`,
        });

        expect(rulesOf(violations)).toEqual([
            "CR3 color-mix(in oklch, var(--bg-surface) 88%, var(--accent) 12%)",
            "CR3 color-mix(in oklch, var(--tag-color, var(--accent)) 20%, transparent)",
            "CR3 oklch(from var(--warning) calc(l - 0.1) c h)",
        ]);
    });

    it("allows a mix of a color known only at run time", () => {
        expect(run({"web/assets/css/app/tag.css": ".tag { background: color-mix(in oklch, var(--tag-color) 20%, transparent); }"})).toEqual([]);
    });

    it("fails a local mix of a component token or a primitive outside the grammar (CR3)", () => {
        const tokens = `${CLEAN[TOKENS]} :root { --header-text: var(--text); --shadow: oklch(0 0 none / 35%); }`;
        const violations = run({
            [TOKENS]: tokens,
            "web/assets/css/app/chip.css": `.chip { border-color: color-mix(in oklch, var(--header-text) 18%, transparent); }
                .chip--lift { box-shadow: 0 1px 2px color-mix(in oklch, var(--shadow) 30%, transparent); }`,
        });

        expect(rulesOf(violations)).toEqual([
            "CR3 color-mix(in oklch, var(--header-text) 18%, transparent)",
            "CR3 color-mix(in oklch, var(--shadow) 30%, transparent)",
        ]);
    });

    it("fails a mix of a custom property a stylesheet sets to a theme color (CR3)", () => {
        const violations = run({
            "web/assets/css/app/chip.css": `.chip--tone { background: color-mix(in oklch, var(--chip-tone) 12%, transparent); }
                .run--failed { --chip-tone: var(--run-color); }
                .run { --run-color: var(--warning); }`,
        });

        expect(rulesOf(violations)).toEqual(["CR3 color-mix(in oklch, var(--chip-tone) 12%, transparent)"]);
    });

    it("allows a color a view sets at run time, mixed over a theme color", () => {
        const sheets = {
            "web/assets/css/app/tag.css": `.tag { --tag-color: var(--accent);
                background: color-mix(in oklab, var(--bg-surface) 88%, var(--tag-color) 12%); }`,
        };

        expect(rulesOf(run(sheets))).toEqual(["CR3 color-mix(in oklab, var(--bg-surface) 88%, var(--tag-color) 12%)"]);
        expect(run(sheets, {"src/Web/Presenters/Tag.php": "$html .= ' style=\"--tag-color:' . $color . '\"';"})).toEqual([]);
    });

    it("allows a mix of the style decoration palette and the file type colors", () => {
        const tokens = `${CLEAN[TOKENS]} :root { --style-blue: oklch(0.58 0.13 254); --file-audio: oklch(0.7 0.19 48); }`;

        expect(run({
            [TOKENS]: tokens,
            "web/assets/css/app/tile.css": `.tile { background: color-mix(in oklch, var(--file-audio) 16%, transparent); }
                .lane { --lane: var(--style-blue); border-color: color-mix(in oklch, var(--lane) 55%, transparent); }`,
        })).toEqual([]);
    });

    it("fails a role nothing references, and counts a view or a script as a reference (CR4)", () => {
        const tokens = `${CLEAN[TOKENS]} :root { --warning-icon: var(--warning); --warning-border: var(--warning); }`;

        expect(rulesOf(run({[TOKENS]: tokens}))).toEqual(["CR4 --warning-border", "CR4 --warning-icon"]);
        expect(rulesOf(run({[TOKENS]: tokens}, {"web/assets/js/app/x.js": "read(\"--warning-icon\")"}))).toEqual(["CR4 --warning-border"]);
    });
});

describe("a tree on disk", () => {
    it("reads the stylesheets and the views of a temporary tree", () => {
        const directory = fs.mkdtempSync(path.join(os.tmpdir(), "css-color-roles-"));
        temporary.push(directory);
        // The view is the only reference to --warning-icon, so a view left unread fails CR4.
        const files = {
            ...CLEAN,
            [TOKENS]: `${CLEAN[TOKENS]} :root { --warning-icon: var(--warning); }`,
            "web/assets/css/app/menu.css": ".menu-item { background: color-mix(in oklch, var(--accent) 10%, transparent); }",
            "src/Web/Views/menu.php": "<i style=\"color: var(--warning-icon)\"></i>",
        };
        for (const [file, source] of Object.entries(files)) {
            fs.mkdirSync(path.dirname(path.join(directory, file)), {recursive: true});
            fs.writeFileSync(path.join(directory, file), source);
        }

        expect(rulesOf(analyze(loadRepository(directory)))).toEqual([
            "CR3 color-mix(in oklch, var(--accent) 10%, transparent)",
        ]);
    });

    it("tells the author which role to use", () => {
        const [violation] = run({"web/assets/css/app/menu.css": ".menu-item { color: color-mix(in oklch, var(--text) 80%, transparent); }"});

        expect(describeViolation(violation)).toContain("Use a role token.");
    });
});

const temporary = [];
afterEach(() => {
    for (const directory of temporary.splice(0)) {
        fs.rmSync(directory, {recursive: true, force: true});
    }
});

describe("this tree", () => {
    it("has no violation", () => {
        expect(analyze(loadRepository(ROOT)).map(describeViolation)).toEqual([]);
    });
});
