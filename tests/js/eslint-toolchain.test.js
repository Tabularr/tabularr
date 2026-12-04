/**
 * The lint toolchain resolves from this repository, and its type-aware rules read types.
 *
 * `npx eslint .` exits 0 both on a clean tree and when type information never loaded, so this
 * lints a planted floating promise through the real config and expects the type-aware rule to
 * report it. The parser has to load the TypeScript `tools/lint` pins, because the root package's
 * TypeScript 7 is outside typescript-eslint's peer range.
 */

import {readFileSync} from "node:fs";
import {createRequire} from "node:module";
import path from "node:path";
import {ESLint} from "eslint";
import {beforeAll} from "vitest";

const root = path.resolve(__dirname, "../..");
const lintPackage = path.join(root, "tools", "lint", "package.json");
let eslint;

// The first lint loads the configuration and builds the TypeScript program for this file.
beforeAll(async () => {
    eslint = new ESLint({cwd: root});
    await eslint.lintText("", {filePath: path.join(root, "web", "assets", "js", "app", "badge.js")});
}, 30_000);

/**
 * Resolves `request` the way Node does from the package whose `package.json` is `from`.
 */
function resolveFrom(from, request) {
    return createRequire(from).resolve(request);
}

/**
 * Reads the `version` of the package whose `package.json` is at `file`.
 */
function versionOf(file) {
    return JSON.parse(readFileSync(file, "utf8")).version;
}

/**
 * The pinned version `package.json` at `file` declares for `name`.
 */
function pinOf(file, name) {
    const manifest = JSON.parse(readFileSync(file, "utf8"));
    return {...manifest.dependencies, ...manifest.devDependencies}[name];
}

describe("the lint toolchain", () => {
    it("parses with the TypeScript tools/lint pins", () => {
        const plugin = resolveFrom(lintPackage, "typescript-eslint/package.json");
        const parser = resolveFrom(plugin, "@typescript-eslint/parser/package.json");
        const estree = resolveFrom(parser, "@typescript-eslint/typescript-estree/package.json");
        const typescript = resolveFrom(estree, "typescript/package.json");

        expect(typescript.startsWith(path.join(root, "tools", "lint", "node_modules"))).toBe(true);
        expect(versionOf(typescript)).toBe(pinOf(lintPackage, "typescript"));
    });

    it("runs the eslint the root pins, at the release tools/lint pins", () => {
        const rootPackage = path.join(root, "package.json");
        const runner = resolveFrom(rootPackage, "eslint/package.json");
        const peer = resolveFrom(lintPackage, "eslint/package.json");

        expect(runner.startsWith(path.join(root, "node_modules"))).toBe(true);
        expect(versionOf(runner)).toBe(pinOf(rootPackage, "eslint"));
        expect(pinOf(lintPackage, "eslint")).toBe(pinOf(rootPackage, "eslint"));
        expect(versionOf(peer)).toBe(versionOf(runner));
    });

    it("reports a floating promise, which only a type-aware rule can see", async () => {
        const [result] = await eslint.lintText("export function probe() {\n    Promise.resolve(1);\n}\n", {
            filePath: path.join(root, "web", "assets", "js", "app", "badge.js"),
        });

        expect(result.messages.map((message) => message.ruleId)).toContain("@typescript-eslint/no-floating-promises");
    });

    it.each(["app/badge.js"])("requires block declarations and constants in %s", async (file) => {
        const filePath = path.join(root, "web", "assets", "js", file);
        const [invalid] = await eslint.lintText("export function probe() { var first = 1; let second = 2; return first + second; }\n", {filePath});

        expect(invalid.messages.map((message) => message.ruleId)).toEqual(expect.arrayContaining(["no-var", "prefer-const"]));

        const [valid] = await eslint.lintText("export function probe() { const first = 1; let second = 2; second++; return first + second; }\n", {filePath});

        expect(valid.messages.filter((message) => ["no-var", "prefer-const"].includes(message.ruleId))).toEqual([]);
    });
});


describe('native browser dialogs', () => {
    it.each(['alert', 'confirm', 'prompt'])('reports a native %s through the app config', async (method) => {
        const filePath = path.join(root, 'web', 'assets', 'js', 'app', 'badge.js');
        const [result] = await eslint.lintText(`export function probe() { window.${method}("Message"); }
`, {filePath});

        expect(result.messages.map((message) => message.ruleId)).toContain('no-alert');
    });
});
