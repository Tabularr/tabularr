/**
 * The escaping ratchet's own fixtures.
 *
 * `npx eslint .` passing says nothing on its own about whether the rule looks at anything, so
 * the cases that must be reported are here beside the cases that must not.
 *
 * These run the rule with the plain parser, which gives it no type information. That is the
 * degraded shape, and it is the one worth pinning: the rule has to keep reporting when the
 * type-aware parser is not there rather than fall silent. Its type-aware half is proved in
 * the tree instead, because `column-builder.js` interpolates a row index that only a type can
 * clear, and `npx eslint .` is green.
 *
 * ESLint is a root dev dependency, so this imports the copy `npx eslint .` runs.
 */

import {RuleTester} from "eslint";
import rule from "../../tools/eslint-rules/no-unescaped-html-interpolation.mjs";

const ruleTester = new RuleTester({
    languageOptions: {ecmaVersion: 2022, sourceType: "module"},
});

const unescaped = [{messageId: "unescaped"}];

// RuleTester declares its own suite for each case, so it is called at the top level. Wrapping
// it in a test is what "Calling the suite function inside test function is not allowed" means.
ruleTester.run("tabularr/no-unescaped-html-interpolation", rule, {
    valid: [
        // The escaper.
        'el.innerHTML = `<p>${escapeHtml(name)}</p>`;',

        // The naming convention, on a call and on a value.
        'el.innerHTML = `<div>${iconHtml("close")}</div>`;',
        'el.innerHTML = `<div>${warningHtml}</div>`;',
        'el.innerHTML = `<div>${state.bodyHtml}</div>`;',

        // A catalog lookup that throws on a key it does not know.
        'el.innerHTML = `<i class="${iconClasses("copy-action")}"></i>`;',

        // Literals, and a nested template whose own interpolations are clean.
        "el.innerHTML = `<p>plain</p>`;",
        'el.innerHTML = `<p>${"literal"}</p>`;',
        "el.innerHTML = `<p>${`${escapeHtml(v)}`}</p>`;",

        // Every branch has to be clean, and here every branch is.
        "el.innerHTML = `<p>${flag ? escapeHtml(a) : bodyHtml}</p>`;",
        "el.innerHTML = `<p>${flag && escapeHtml(a)}</p>`;",
        "el.innerHTML = `<p>${bodyHtml || fallbackHtml}</p>`;",

        // A sink this rule does not own. `textContent` is not parsed as markup.
        "el.textContent = `${name}`;",

        // A template literal that reaches no sink.
        "const greeting = `<p>${name}</p>`;",

        // insertAdjacentHTML handed something that is not a template literal is
        // outside what this rule can read, and is not reported as if it were.
        'el.insertAdjacentHTML("beforeend", buildRow(name));',
    ],
    invalid: [
        // The plain case.
        {code: "el.innerHTML = `<p>${name}</p>`;", errors: unescaped},

        // outerHTML parses markup too.
        {code: "el.outerHTML = `<p>${name}</p>`;", errors: unescaped},

        // So does insertAdjacentHTML's second argument.
        {
            code: 'el.insertAdjacentHTML("beforeend", `<p>${name}</p>`);',
            errors: unescaped,
        },

        // A function that is not named for markup and is not in the catalog.
        {code: "el.innerHTML = `<p>${format(value)}</p>`;", errors: unescaped},

        // `htmlFor` is not the convention: the convention is a suffix.
        {code: "el.innerHTML = `<p>${htmlFor}</p>`;", errors: unescaped},

        // A member expression is judged by its property, so a property that is not
        // named for markup is reported even when the object is.
        {code: "el.innerHTML = `<p>${html.state}</p>`;", errors: unescaped},

        // One clean branch does not clear the other.
        {
            code: "el.innerHTML = `<p>${flag ? escapeHtml(a) : b}</p>`;",
            errors: unescaped,
        },

        // A nested template literal is read, not stepped over.
        {code: "el.innerHTML = `<p>${`${name}`}</p>`;", errors: unescaped},

        // Two values, two reports. One fixed interpolation must not clear the rest.
        {
            code: "el.innerHTML = `<p>${escapeHtml(a)}${b}${c}</p>`;",
            errors: [{messageId: "unescaped"}, {messageId: "unescaped"}],
        },

        // Without type information a row index cannot be cleared, and the rule keeps
        // reporting rather than falling silent. This is what the tree's green run
        // shows is not happening there.
        {code: "el.innerHTML = `<p>${index}</p>`;", errors: unescaped},
    ],
});
