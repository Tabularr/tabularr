/**
 * The native title guard's own fixtures.
 *
 * `npx eslint .` passing says nothing on its own about whether the rule looks at anything, so
 * the cases that must be reported are here beside the cases that must not. The rule reads
 * where a `title` is set and never what it says, so no case here names a message the app
 * shows.
 *
 * These run the rule with the plain parser, which gives it no type information. That is the
 * degraded shape, where a `.title =` on anything but `document` is reported, and it is the
 * one worth pinning: the rule has to keep reporting when the type-aware parser is not there
 * rather than fall silent. Its type-aware half is proved in the tree instead, because the
 * track editor's modules write a track's `title` field, which only a type can clear, and
 * `npx eslint .` is green.
 *
 * ESLint is a root dev dependency, so this imports the copy `npx eslint .` runs.
 */

import {RuleTester} from "eslint";
import rule from "../../tools/eslint-rules/no-native-title.mjs";

const ruleTester = new RuleTester({
    languageOptions: {ecmaVersion: 2022, sourceType: "module"},
});

const nativeTitle = [{messageId: "nativeTitle"}];
const handMark = [{messageId: "handMark"}];

// RuleTester declares its own suite for each case, so it is called at the top level. Wrapping
// it in a test is what "Calling the suite function inside test function is not allowed" means.
ruleTester.run("tabularr/no-native-title", rule, {
    valid: [
        // The helper, in each of its three spellings.
        "setValueTitle(cell, file.name);",
        "setValueTitleWhenClipped(cell);",
        "el.innerHTML = `<span${valueTitleHtml(name)}>${escapeHtml(name)}</span>`;",

        // Help goes to the app's own tooltip.
        'el.innerHTML = `<button data-tooltip="${escapeHtml(help)}" aria-label="Pin">x</button>`;',
        'button.dataset.tooltip = "Pins this column.";',

        // The page's own title is the document's, which no hover shows.
        'document.title = "Settings - Tabularr";',

        // An SVG `<title>` is an element, not an attribute.
        'el.innerHTML = "<svg><title>Close</title></svg>";',

        // Reading, removing, and selecting a title set nothing.
        'const text = el.getAttribute("title");',
        'el.removeAttribute("title");',
        'document.querySelectorAll("[title]");',
        'document.querySelectorAll(\'[title="x"]\');',

        // Attributes whose names end in title are other attributes.
        'el.innerHTML = `<button data-help-title="${escapeHtml(heading)}"></button>`;',
        'el.setAttribute("data-title", value);',
        'el.dataset.title = value;',

        // An object with a title key is data until something writes it as an attribute, and
        // a dialog heading is the most common one.
        'confirmDialog({title: "Discard changes?", message: body});',

        // Prose that names the attribute.
        'log.debug("the title attribute is a value");',
    ],
    invalid: [
        // A template literal, quoted or not, which is what column-builder.js carried.
        {code: 'el.innerHTML = `<button title="${label}">x</button>`;', errors: nativeTitle},
        {code: "el.innerHTML = `<button title=${label}>x</button>`;", errors: nativeTitle},

        // A plain string, and a single-quoted attribute value.
        {code: "el.innerHTML = '<button title=\"Close\">x</button>';", errors: nativeTitle},
        {code: "el.innerHTML = \"<b title='Close'></b>\";", errors: nativeTitle},

        // A concatenation is reported at the piece that holds the attribute.
        {code: "el.innerHTML = '<b' + ' title=\"' + name + '\"></b>';", errors: nativeTitle},

        // A property write, by dot and by bracket.
        {code: "button.title = refusal;", errors: nativeTitle},
        {code: 'button["title"] = refusal;', errors: nativeTitle},
        {code: "button.title += more;", errors: nativeTitle},

        // An attribute write.
        {code: 'el.setAttribute("title", text);', errors: nativeTitle},
        {code: "el.setAttribute('title', text);", errors: nativeTitle},
        {code: 'el.setAttributeNS(null, "title", text);', errors: nativeTitle},
        {code: 'el.toggleAttribute("title", true);', errors: nativeTitle},

        // An object key that becomes an attribute: assigned onto an element, or built into an
        // element by a property spread.
        {code: 'Object.assign(document.createElement("span"), {title: name, className: "x"});', errors: nativeTitle},
        {code: "Object.assign(button, {title: refusal});", errors: nativeTitle},

        // An object key read back into a title attribute is reported where it is written, which
        // is the column builder's sort button: the state object carries a title and the row
        // markup prints it.
        {
            code: [
                "const state = {icon: 'sort', title: 'Sorted ascending.'};",
                'row.innerHTML = `<button title="${escapeHtml(state.title)}"></button>`;',
            ].join("\n"),
            errors: nativeTitle,
        },

        // The mark written by hand rather than through app/value-title.
        {code: 'el.innerHTML = `<span title-ish data-title-value>${x}</span>`;', errors: handMark},
        {code: 'el.setAttribute("data-title-value", "");', errors: handMark},
    ],
});
