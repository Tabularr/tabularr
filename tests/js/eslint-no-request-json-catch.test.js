/** Pins settled request catches and the shared configuration that rejects them. */
import {RuleTester, ESLint} from "eslint";
import {resolve} from "node:path";
import {beforeAll, expect, it} from "vitest";
import rule from "../../tools/eslint-rules/no-request-json-catch.mjs";

let eslint;

// The first lint loads the configuration and builds the TypeScript program for this file.
beforeAll(async () => {
    eslint = new ESLint();
    await eslint.lintText("", {filePath: resolve("web/assets/js/app/bootstrap.js")});
}, 30_000);

const tester = new RuleTester({languageOptions: {ecmaVersion: 2022, sourceType: "module"}});
const imported = 'import {requestJson, lookupJson} from "app/json-request";';
const errors = [{messageId: "settledRequest"}];

tester.run("tabularr/no-request-json-catch", rule, {
    valid: [
        `${imported} async function read() { const result = await requestJson("/read"); return result.ok; }`,
        `${imported} async function read() { try { await requestJson("/read"); } finally { cleanup(); } }`,
        `${imported} async function read() { try { const result = await requestJson("/read"); lookupJson(result); } catch {} }`,
        `${imported} async function read() { try { lookupJson(await requestJson("/read")); } catch {} }`,
        `${imported} async function read() { try { JSON.parse(text); await requestJson("/read"); } catch {} }`,
        `${imported} async function read() { try { await requestJson("/read"); callback(); } catch {} }`,
        `${imported} async function read() { try { await requestJson(makeUrl()); } catch {} }`,
        `${imported} async function read() { try { await requestJson("/read", {json: JSON.parse(text)}); } catch {} }`,
        `${imported} async function read() { try { await requestJson(node.value); } catch {} }`,
        `${imported} async function read() { try { target.value = await requestJson("/read"); } catch {} }`,
        `${imported} async function read() { try { const {data: {id}} = await requestJson("/read"); } catch {} }`,
        `${imported} async function read() { try { const {extra = callback()} = await requestJson("/read"); } catch {} }`,
        `${imported} async function read() { try { const [first] = await requestJson("/read"); } catch {} }`,
        `${imported} async function read() { try { await requestJson(url, {...options}); } catch {} }`,
        `${imported} async function read() { try { const a = await requestJson("/read"), b = callback(); } catch {} }`,
        `${imported} async function read() { try { requestJson("/read"); } catch {} }`,
        `${imported} async function read(requestJson) { try { await requestJson("/read"); } catch {} }`,
        'async function requestJson() { throw Error(); } async function read() { try { await requestJson(); } catch {} }',
        'import {requestJson} from "other-client"; async function read() { try { await requestJson(); } catch {} }',
        `${imported} async function read() { try { await lookupJson(result); } catch {} }`,
        `${imported} async function read() { try { (() => requestJson("/read"))(); } catch {} }`,
        `${imported} async function read() { try { const response = await requestJson("/read"); const x = response.data.y; if (!response.ok) { lookupJson(x); } } catch {} }`,
        `${imported} async function read() { try { const response = await lookupJson("/read"); const x = response.data.y; if (!response.ok) { return x; } } catch {} }`,
        `${imported} async function read() { try { const response = await requestJson("/read"); if (!response.ok) { throw new Error(response.message); } } catch {} }`,
        `${imported} async function read() { try { const response = await requestJson("/read"); const x = transform(response.data); } catch {} }`,
        `${imported} async function read() { try { const response = await requestJson("/read"); if (check(response.ok)) { return response.data; } } catch {} }`,
        `${imported} async function read() { try { const response = await requestJson("/read"); const x = new Model(response.data); } catch {} }`,
        `${imported} async function read() { try { const response = await requestJson("/read"); const x = response.data[lookupJson(key)]; } catch {} }`,
    ],
    invalid: [
        {code: `${imported} async function read() { try { await requestJson("/read"); } catch {} }`, errors},
        {code: `${imported} async function read() { try { const result = await requestJson("/read"); } catch {} }`, errors},
        {code: `${imported} async function read() { try { const {ok, data: payload} = await requestJson("/read"); } catch {} }`, errors},
        {code: `${imported} async function read() { let result; try { result = await requestJson(url); } catch (error) { log(error); } }`, errors},
        {code: `${imported} async function read() { try { return await requestJson("/read"); } catch { return null; } }`, errors},
        {code: `${imported} async function read() { try { /* request */ await requestJson("/read", {json: {name}, headers: {Accept: "application/json"}}); } catch {} finally { cleanup(); } }`, errors},
        {code: 'import {requestJson as send} from "app/json-request"; async function read() { try { await send("/read"); } catch {} }', errors},
        {code: `${imported} async function read() { try { await requestJson(url, options, fetchImpl); } catch {} }`, errors},
        {code: `${imported} async function read() { try { await requestJson(url, {json: [name, null]}); } catch {} }`, errors},
        {code: `${imported} async function read() { try { const result = await requestJson("/ui/tasks/" + id + "/cancel"); } catch {} }`, errors},
        {code: `${imported} async function read() { try { const response = await requestJson("/read"); const x = response.data.y; if (!response.ok) { return x; } return response.data; } catch {} }`, errors},
        {code: `${imported} async function read() { let x; try { const response = await requestJson("/read"); if (!response.ok) { x = response.message; } else { x = response.data.y; } return x; } catch {} }`, errors},
        {code: `${imported} async function read() { try { const response = await requestJson("/read"); if (!response.ok) { const message = response.message; } } catch {} }`, errors},
    ],
});

it("enables the rule on application modules and reports a planted catch", async () => {
    const [result] = await eslint.lintText(`${imported} async function read() { try { await requestJson("/read"); } catch {} }`, {
        filePath: resolve("web/assets/js/app/bootstrap.js"),
    });
    expect(result.messages.filter(message => message.ruleId === "tabularr/no-request-json-catch")).toHaveLength(1);
});
