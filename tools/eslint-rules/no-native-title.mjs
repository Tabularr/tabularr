/**
 * Flags every native `title` a script sets, whatever it says, outside app/value-title.
 *
 * The browser shows a native `title` late, in its own font, on one unstyled line, and never
 * on a keyboard focus. Help, meaning the prose that says what a control does, is a
 * `data-tooltip` or a `data-help` popover from app/tooltip. A native `title` is only for a
 * value a reader sees clipped, such as a long file name, and app/value-title is the one way
 * to set one, because it marks the element with `data-title-value` so the checks that run
 * when a page is drawn can tell a value from help. docs/STYLE_GUIDELINES.md "Help tooltip"
 * has the rule, and NativeTitleGuardTest holds the views and the presenters to it.
 *
 * The rule reads where a `title` is set, never what it says, so no message has to be known:
 *
 *  - a `title=` attribute in a string or a template literal, quoted or not. A concatenation
 *    needs no case of its own, because each of its pieces is a literal this rule reads.
 *  - a write to an element's `title` property, by dot or by bracket.
 *  - `setAttribute`, `setAttributeNS`, or `toggleAttribute` naming `title`.
 *  - an object with a `title` key that `Object.assign` copies onto an element.
 *  - `data-title-value` written by hand rather than by app/value-title.
 *
 * An object key that a builder later prints into markup, such as the column builder's sort
 * button state, is reported where the builder prints it, which is the template literal.
 *
 * With the type-aware parser, a property write or an `Object.assign` counts only when the
 * target may be an element, so the track editor's `track.title` field and the page's own
 * `document.title` pass. Without types, every target but `document` counts.
 */

/**
 * `title=` as an HTML attribute: after whitespace or at the start of the string, and followed
 * by a quote or by the end of the piece, which is where a `${…}` or a `+` takes over. A
 * selector such as `[title="x"]` has a bracket before it, and prose has no `=` after it.
 */
const TITLE_ATTRIBUTE = /(?:^|\s)title\s*=\s*(?:["'`]|$)/i;

/** The mark app/value-title writes beside a value's title. */
const VALUE_MARK = /data-title-value/i;

/** The methods that write an attribute, with the index of the argument that names it. */
const ATTRIBUTE_WRITERS = new Map([["setAttribute", 0], ["setAttributeNS", 1], ["toggleAttribute", 0]]);

/** TypeScript's `TypeFlags.Any | TypeFlags.Unknown`. */
const ANY_OR_UNKNOWN = 1 | 2;

/**
 * The TypeScript checker and node map, or null when the parser is not type-aware.
 *
 * @param {import("eslint").Rule.RuleContext} context
 * @returns {{checker: any, map: any}|null}
 */
function typeServices(context) {
    /** @type {any} */
    const services = context.sourceCode.parserServices;
    const program = services?.program;
    const map = services?.esTreeNodeToTSNodeMap;
    if (program === undefined || program === null || map === undefined || map === null) {
        return null;
    }

    return {checker: program.getTypeChecker(), map};
}

/**
 * Whether a TypeScript type may be an element: one with `setAttribute`, a union with one in
 * it, or a type nothing is known about.
 *
 * @param {any} type
 * @returns {boolean}
 */
function typeMayBeElement(type) {
    if ((type.flags & ANY_OR_UNKNOWN) !== 0) {
        return true;
    }
    if (type.isUnion()) {
        return type.types.some(typeMayBeElement);
    }

    return type.getProperty("setAttribute") !== undefined;
}

/**
 * Whether the expression a `title` is written onto may be an element.
 *
 * @param {{checker: any, map: any}|null} types
 * @param {import("estree").Node} node
 * @returns {boolean}
 */
function mayBeElement(types, node) {
    if (node.type === "ObjectExpression" || node.type === "ArrayExpression") {
        return false;
    }
    if (types === null) {
        // The page's own title, and a `data-title` attribute written through `dataset`.
        const isDocument = node.type === "Identifier" && node.name === "document";
        const isDataset = node.type === "MemberExpression" && !node.computed
            && node.property.type === "Identifier" && node.property.name === "dataset";

        return !isDocument && !isDataset;
    }

    return typeMayBeElement(types.checker.getTypeAtLocation(types.map.get(node)));
}

/**
 * Whether a member expression names the `title` property.
 *
 * @param {import("estree").MemberExpression} node
 * @returns {boolean}
 */
function namesTitle(node) {
    if (!node.computed) {
        return node.property.type === "Identifier" && node.property.name === "title";
    }

    return node.property.type === "Literal" && node.property.value === "title";
}

/**
 * Whether an object literal has a `title` key.
 *
 * @param {import("estree").Node} node
 * @returns {boolean}
 */
function hasTitleKey(node) {
    return node.type === "ObjectExpression" && node.properties.some((property) => property.type === "Property"
        && ((property.key.type === "Identifier" && !property.computed && property.key.name === "title")
            || (property.key.type === "Literal" && property.key.value === "title")));
}

/** @type {import("eslint").Rule.RuleModule} */
export default {
    meta: {
        type: "problem",
        docs: {
            description: "Forbid a native title outside app/value-title, which sets one only for a clipped value",
        },
        schema: [],
        messages: {
            nativeTitle:
                "This sets a native title, which the browser shows late and unstyled. Help goes in "
                + "a data-tooltip, or a data-help popover when it runs longer than a sentence. A "
                + "value a reader sees clipped goes through setValueTitle or valueTitleHtml from "
                + "app/value-title.",
            handMark:
                "This writes data-title-value by hand. Set a clipped value's title through "
                + "setValueTitle or valueTitleHtml from app/value-title, which writes the mark.",
        },
    },

    create(context) {
        const types = typeServices(context);

        /** @param {import("estree").Node} node @param {string} text */
        function readText(node, text) {
            if (TITLE_ATTRIBUTE.test(text)) {
                context.report({node, messageId: "nativeTitle"});
            }
            if (VALUE_MARK.test(text)) {
                context.report({node, messageId: "handMark"});
            }
        }

        return {
            Literal(node) {
                if (typeof node.value === "string") {
                    readText(node, node.value);
                }
            },

            TemplateElement(node) {
                readText(node, node.value.raw);
            },

            AssignmentExpression(node) {
                const target = node.left;
                if (target.type === "MemberExpression" && namesTitle(target) && mayBeElement(types, target.object)) {
                    context.report({node, messageId: "nativeTitle"});
                }
            },

            CallExpression(node) {
                const callee = node.callee;
                if (callee.type !== "MemberExpression" || callee.property.type !== "Identifier") {
                    return;
                }
                const method = callee.property.name;
                const index = ATTRIBUTE_WRITERS.get(method);
                if (index !== undefined) {
                    const name = node.arguments[index];
                    if (name !== undefined && name.type === "Literal" && String(name.value).toLowerCase() === "title") {
                        context.report({node, messageId: "nativeTitle"});
                    }

                    return;
                }
                const isAssign = method === "assign" && callee.object.type === "Identifier" && callee.object.name === "Object";
                const [target, ...sources] = node.arguments;
                if (isAssign && target !== undefined && target.type !== "SpreadElement"
                    && sources.some(hasTitleKey) && mayBeElement(types, target)) {
                    context.report({node, messageId: "nativeTitle"});
                }
            },
        };
    },
};
