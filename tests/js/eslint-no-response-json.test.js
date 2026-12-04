/** Pins fetch Response parsing and the raw response exceptions. */
import {RuleTester, ESLint} from "eslint";
import {resolve} from "node:path";
import {beforeAll, expect, it} from "vitest";
import rule, {RAW_RESPONSE_READERS} from "../../tools/eslint-rules/no-response-json.mjs";

let eslint;

// The first lint loads the configuration and builds the TypeScript program for this file.
beforeAll(async () => {
    eslint = new ESLint();
    await eslint.lintText("", {filePath: resolve("web/assets/js/app/bootstrap.js")});
}, 30_000);

const tester = new RuleTester({languageOptions: {ecmaVersion: 2022, sourceType: "module"}});
const errors = [{messageId: "responseJson"}];
const read = 'const response = await fetch("/read"); await response.json();';
const owner = resolve("web/assets/js/app/json-request.js");

tester.run("tabularr/no-response-json", rule, {
    valid: [
        'const result = await requestJson("/read");',
        'const reader = {json() { return {}; }}; reader.json();',
        'JSON.parse(text);',
        'const fetch = () => ({json() {}}); const value = fetch(); value.json();',
        'const client = {fetch: () => ({json() {}})}; client.fetch().json();',
        'const response = await fetch("/stream"); response.text();',
        'const response = await fetch("/image"); response.blob();',
        // Both spellings of that path, which are one where the separator is already `/`.
        ...[...new Set([owner, owner.replaceAll("\\", "/")])].map(filename => ({filename, code: read})),
        ...Object.entries(RAW_RESPONSE_READERS).flatMap(([path, names]) => names.map(name => ({
            filename: resolve(path), code: `async function ${name}() { ${read} }`,
        }))),
    ],
    invalid: [
        {code: read, errors},
        {code: 'const response = await postForm("/save", {}); response.json();', errors},
        {code: 'const response = await postJson("/save", {}); response.json();', errors},
        {code: '(await fetch("/read")).json();', errors},
        {code: 'const send = fetch; const response = await send("/read"); response.json();', errors},
        {code: 'import {postForm as send} from "app/csrf"; const response = await send("/save", {}); response.json();', errors},
        {code: 'fetch("/read").then(response => response.json());', errors},
        {code: 'fetch("/read").then(function (response) { return response.json(); });', errors},
        {code: 'const response = await fetch("/read"); const alias = response; alias.json();', errors},
        {code: 'let response; response = await fetch("/read"); response.json();', errors},
        {code: 'const response = await fetch("/read"); response.clone().json();', errors},
        {code: 'const response = await window.fetch("/read"); response["json"]();', errors},
        {code: 'const response = await fetch("/read"); response?.json();', errors},
        {filename: owner + ".other.js", code: read, errors},
        {filename: resolve("web/assets/js/app/system-menu.js"), code: `async function other() { ${read} }`, errors},
        {filename: resolve("web/assets/js/app/other.js"), code: `async function pollHealth() { ${read} }`, errors},
    ],
});

it("enables the rule and detects a planted fetch parser in an application module", async () => {
    const [result] = await eslint.lintText(read, {filePath: resolve("web/assets/js/app/bootstrap.js")});
    expect(result.messages.filter(message => message.ruleId === "tabularr/no-response-json")).toHaveLength(1);
});

it("reports a Response parameter through the configured type checker", async () => {
    const code = '/** @param {Response} response */ function read(response) { return response.json(); }';
    const [result] = await eslint.lintText(code, {filePath: resolve("web/assets/js/app/bootstrap.js")});
    expect(result.messages.filter(message => message.ruleId === "tabularr/no-response-json")).toHaveLength(1);
});
