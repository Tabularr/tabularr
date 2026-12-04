/**
 * Flags an `on*=` handler attribute written into a string that builds HTML.
 *
 * The enforced Content Security Policy grants `script-src` a nonce and nothing else, so the
 * browser refuses an inline handler. A refusal is reported when the handler fires rather
 * than when it parses, so the control looks right in the markup, looks right in the DOM, and
 * does nothing when it is pressed. That is why this is a lint rule and not a console pass.
 *
 * `ViewInlineHandlerScanner` holds the same count at zero for the server-rendered views. The
 * modules that build markup in the browser are the other half of the same population, and
 * nothing walked them until this rule did.
 *
 * The replacement is the `data-action` dispatcher in `app/actions`: a control names an
 * action, the module that owns it registers the behavior, and the subject rides on the
 * element as a `data-*` attribute instead of being baked into an attribute as a JavaScript
 * string literal.
 *
 * A concatenation needs no case of its own, because each of its pieces is a literal this
 * rule already reads: `' onclick="' + handler + '"'` is reported at its first piece.
 */

/**
 * `on*=` as an HTML attribute, in the spelling {@link ViewInlineHandlerScanner} uses.
 *
 * The leading whitespace and the quote are what keep it off prose: `onclick` in a sentence
 * has no `="` after it. It reports a word such as `only="…"` too, which is a false positive
 * worth having, because the answer to one is to write the attribute some other way and the
 * answer to a missed handler is a dead control.
 */
const HANDLER_PATTERN = /\son[a-z]+\s*=\s*["']/i;

/** @type {import("eslint").Rule.RuleModule} */
export default {
    meta: {
        type: "problem",
        docs: {
            description: "Forbid an inline on*= handler attribute in markup built by a module",
        },
        schema: [],
        messages: {
            inlineHandler:
                "This string writes an inline on*= handler, which the Content Security Policy "
                + "refuses when the control is pressed. Give the element a data-action and "
                + "register the behavior in the module that owns it, per app/actions.",
        },
    },

    create(context) {
        return {
            Literal(node) {
                if (typeof node.value === "string" && HANDLER_PATTERN.test(node.value)) {
                    context.report({node, messageId: "inlineHandler"});
                }
            },

            TemplateElement(node) {
                if (HANDLER_PATTERN.test(node.value.raw)) {
                    context.report({node, messageId: "inlineHandler"});
                }
            },
        };
    },
};
