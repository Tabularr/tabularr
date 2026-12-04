/**
 * Flags a `csrf-token` meta selector or an `X-CSRF-Token` header literal outside app/csrf.
 *
 * The token has three sources, appState, `window.mediaUiBootstrap` and the meta tag, and
 * about twenty modules once read them by hand, each in its own order. Some read only the
 * meta tag, some never read appState, and two read a `data-csrf` copy of their own, so a
 * module whose preferred source was empty could send no token while another source held
 * one. `csrfToken()` is the one reader, and `csrfHeaders()` and `postForm()` are the one
 * place the header is spelled, so a module that spells either itself is reported.
 *
 * A concatenation needs no case of its own, because each of its pieces is a literal this
 * rule already reads.
 */
import {resolve} from "node:path";

// The one module allowed to read the sources and spell the header, because it is the reader.
const OWNER = "web/assets/js/app/csrf.js";
const META_SELECTOR = /(?:\bmeta)?\[\s*name\s*=\s*["']?csrf-token["']?(?:\s+[is])?\s*\]/i;

/** @type {import("eslint").Rule.RuleModule} */
export default {
    meta: {
        type: "problem",
        docs: {description: "Require the shared CSRF reader and request helpers"},
        schema: [],
        messages: {
            directCsrf: "Use app/csrf to read the token and build CSRF headers or form posts.",
        },
    },
    create(context) {
        if (context.filename.replaceAll("\\", "/") === resolve(context.cwd, OWNER).replaceAll("\\", "/")) {
            return {};
        }

        /** Reports a selector or header spelling at its literal. */
        function check(node, value) {
            if (typeof value === "string" && (value.toLowerCase() === "x-csrf-token" || META_SELECTOR.test(value))) {
                context.report({node, messageId: "directCsrf"});
            }
        }

        return {
            Literal(node) {
                check(node, node.value);
            },
            TemplateElement(node) {
                check(node, node.value.cooked ?? node.value.raw);
            },
        };
    },
};
