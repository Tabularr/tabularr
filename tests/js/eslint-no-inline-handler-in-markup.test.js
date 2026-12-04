/**
 * The inline-handler ratchet's own fixtures.
 *
 * `npx eslint .` passing says nothing on its own about whether the rule looks at anything, so
 * the cases that must be reported are here beside the cases that must not.
 *
 * The eval half of the same policy is ESLint's own `no-eval`, `no-implied-eval` and
 * `no-new-func`, which the config turns on for `web/assets/js/app`. Those are not fixtured
 * here, because a fixture over a rule this repository did not write tests ESLint.
 * `ScriptsCarryNoRefusedJavaScriptTest` pins both halves at zero from the PHP side, which is
 * what proves the config is live rather than the rules.
 *
 * ESLint is a root dev dependency, so this imports the copy `npx eslint .` runs.
 */

import {RuleTester} from "eslint";
import rule from "../../tools/eslint-rules/no-inline-handler-in-markup.mjs";

const ruleTester = new RuleTester({
    languageOptions: {ecmaVersion: 2022, sourceType: "module"},
});

const inlineHandler = [{messageId: "inlineHandler"}];

// RuleTester declares its own suite for each case, so it is called at the top level. Wrapping
// it in a test is what "Calling the suite function inside test function is not allowed" means.
ruleTester.run("tabularr/no-inline-handler-in-markup", rule, {
    valid: [
        // The replacement: an action name and the subject on the element.
        'el.innerHTML = `<button data-task-key="${escapeHtml(id)}" data-action="task-picker.launch-pinned"></button>`;',

        // A handler name with no attribute position after it is prose, not markup.
        'log.error("onclick attributes are refused by the policy");',

        // A selector naming the attribute rather than writing one.
        'document.querySelectorAll("[onclick]");',

        // An event bound through the DOM, which is what a module does when it owns the node.
        'button.addEventListener("click", handler);',

        // `on` with no handler suffix at all.
        'el.innerHTML = `<input name="on" value="1">`;',
    ],
    invalid: [
        // The template-literal case, which is what task-picker.js carried.
        {
            code: 'el.innerHTML = `<li onclick="window.mediaUi.setPickerCategory(\'${cat}\')"></li>`;',
            errors: inlineHandler,
        },

        // The concatenation case, which is what templates.js carried. It is reported at the
        // piece that holds the attribute, so one report and not three.
        {
            code: 'el.innerHTML = "<button" + \' onclick="preview()">\' + name + "</button>";',
            errors: inlineHandler,
        },

        // A single-quoted attribute value is the same attribute.
        {code: "el.innerHTML = `<b onmouseover='go()'></b>`;", errors: inlineHandler},

        // Whitespace around the `=` does not hide it.
        {code: 'el.innerHTML = `<b onerror = "go()"></b>`;', errors: inlineHandler},

        // Case does not either, because HTML attribute names are case-insensitive.
        {code: 'el.innerHTML = `<b onClick="go()"></b>`;', errors: inlineHandler},

        // The sink is not what this rule reads. A string that builds markup is refused
        // wherever it is later assigned, so it is reported where it is written.
        {code: 'const row = `<td onclick="go()"></td>`;', errors: inlineHandler},
    ],
});
