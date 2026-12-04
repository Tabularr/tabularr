/**
 * This repository's own ESLint rules.
 *
 * They live under `tools/` beside the other guards rather than in a package, because they are
 * about this codebase's conventions and there is nobody else to publish them to. `tools/` is
 * trimmed from every shipped payload, which is where developer tooling belongs.
 */

import noResponseJson from "./no-response-json.mjs";
import noRequestJsonCatch from "./no-request-json-catch.mjs";
import noDirectCsrf from "./no-direct-csrf.mjs";
import noInlineHandlerInMarkup from "./no-inline-handler-in-markup.mjs";
import noNativeTitle from "./no-native-title.mjs";
import noUnescapedHtmlInterpolation from "./no-unescaped-html-interpolation.mjs";

export default {
    rules: {
        "no-direct-csrf": noDirectCsrf,
        "no-response-json": noResponseJson,
        "no-request-json-catch": noRequestJsonCatch,
        "no-inline-handler-in-markup": noInlineHandlerInMarkup,
        "no-native-title": noNativeTitle,
        "no-unescaped-html-interpolation": noUnescapedHtmlInterpolation,
    },
};
