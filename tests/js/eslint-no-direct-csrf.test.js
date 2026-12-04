/** What tabularr/no-direct-csrf reports, and that the shared config turns it on. */
import {RuleTester, ESLint} from "eslint";
import {resolve} from "node:path";
import {beforeAll, expect, it} from "vitest";
import rule from "../../tools/eslint-rules/no-direct-csrf.mjs";

const owner = resolve("web/assets/js/app/csrf.js");
let eslint;

// The first lint loads the configuration and builds the TypeScript program for this file.
beforeAll(async () => {
    eslint = new ESLint();
    await eslint.lintText("", {filePath: resolve("web/assets/js/app/bootstrap.js")});
}, 30_000);

const tester = new RuleTester({languageOptions: {ecmaVersion: 2022, sourceType: "module"}});
const errors = [{messageId: "directCsrf"}];

tester.run("tabularr/no-direct-csrf", rule, {
    valid: [
        'const token = csrfToken();',
        'postForm("/save", {name: "New"});',
        'fetch("/save", {headers: csrfHeaders()});',
        'document.querySelector(\'meta[name="description"]\');',
        'const text = "The csrf-token meta tag carries the session token";',
        'const headers = {"X-Upload-Checksum": checksum};',
        {filename: owner, code: 'document.querySelector(\'meta[name="csrf-token"]\');'},
        {filename: owner, code: 'const headers = {"X-CSRF-Token": token};'},
        {filename: owner.replaceAll("\\", "/"), code: 'const header = `X-CSRF-Token`;'},
    ],
    invalid: [
        {code: 'document.querySelector(\'meta[name="csrf-token"]\');', errors},
        {code: 'document.querySelector("meta[name=\\"csrf-token\\"]");', errors},
        {code: 'document.querySelector("meta[name=csrf-token]");', errors},
        {code: 'document.querySelector("META[ name = \'csrf-token\' ]");', errors},
        {code: 'document.querySelector(\'meta[name="csrf-token" i]\');', errors},
        {code: 'document.querySelector(`[name="csrf-token"]`);', errors},
        {code: 'const selector = `head meta[name="csrf-token"] ${suffix}`;', errors},
        {code: 'const headers = {"X-CSRF-Token": token};', errors},
        {code: 'headers["X-CSRF-Token"] = token;', errors},
        {code: 'headers.set("x-csrf-token", token);', errors},
        {code: 'const header = `X-CSRF-Token`;', errors},
        {filename: resolve("web/assets/js/other/csrf.js"), code: 'const header = "X-CSRF-Token";', errors},
        {filename: owner + ".other.js", code: 'const header = "X-CSRF-Token";', errors},
    ],
});

it("enables the rule on application modules and reports a planted header", async () => {
    const [result] = await eslint.lintText('const headers = {"X-CSRF-Token": "token"};', {
        filePath: resolve("web/assets/js/app/bootstrap.js"),
    });
    expect(result.messages.filter(message => message.ruleId === "tabularr/no-direct-csrf")).toHaveLength(1);
});
