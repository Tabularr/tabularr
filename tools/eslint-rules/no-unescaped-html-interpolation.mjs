/**
 * Flags a value interpolated into built HTML without being escaped or named as HTML.
 *
 * The app renders its HTML on the server. The places that build markup in JavaScript are the
 * exceptions, and every one of them assigns a template literal to `innerHTML` or `outerHTML`
 * or hands one to `insertAdjacentHTML`. An interpolation there is parsed as markup, so a
 * value that came from a response or from the DOM and reached it unescaped is stored XSS
 * with one step.
 *
 * A value is accepted when it says what it is:
 *
 * - `escapeHtml(value)`, which is the escaper in `app/core`.
 * - a call to a function whose name ends in `Html`, which is this repository's convention for
 *   a function that returns built markup: `iconHtml`, `tagChipHtml`, `stepsHtml`.
 * - an identifier or property whose name ends in `Html`, which is the same convention for a
 *   value already built: `warningHtml`, `row.labelHtml`.
 * - a literal, or a template literal whose own interpolations are all accepted.
 * - a conditional or a logical whose every branch is accepted.
 * - one of {@link SAFE_CALLS}, each of which returns a value from a fixed catalog rather than
 *   from input.
 * - a value whose TYPE cannot carry markup: a number, a boolean, or a union of string
 *   literals none of which contains a markup character. A row index is the common one, and
 *   wrapping it in an escaper would say something untrue about where it came from.
 *
 * The naming convention is what makes the rule usable rather than a wall of suppressions, and
 * it is worth more than the rule: a reader of the interpolation can see that the value is
 * markup without following it to its source.
 *
 * The type check needs the type-aware parser the config already sets up with
 * `parserOptions.project`. Without it the rule keeps only the syntactic half, which reports
 * more rather than less, because a guard that relaxes when its information goes missing is a
 * guard that reports clean on the day it stops working.
 */

/**
 * Calls that return a value from a fixed catalog in this repository rather than from input.
 *
 * `iconClasses` throws on a key it does not know, so an interpolated result is one of the
 * catalog's own class strings. It is not named `*Html` because it returns classes rather than
 * markup, which is why it needs naming here.
 */
const SAFE_CALLS = new Set(["escapeHtml", "iconClasses", "iconGlyph"]);

/** The DOM sinks that parse what they are given as markup. */
const SINK_PROPERTIES = new Set(["innerHTML", "outerHTML"]);

/**
 * True when the name follows the convention for a value or function that is already markup.
 *
 * `html` on its own counts, and so does `bodyHtml`. `htmlFor` does not, because the
 * convention is a suffix.
 *
 * @param {string} name
 * @returns {boolean}
 */
function namedAsHtml(name) {
    return /html$/i.test(name);
}

/**
 * The name to judge an expression by, or null when it has none.
 *
 * A member expression is judged by its property, because that is where the convention lives:
 * `state.bodyHtml` is markup and `html.state` is not.
 *
 * @param {import("estree").Node} node
 * @returns {string|null}
 */
function nameOf(node) {
    if (node.type === "Identifier") {
        return node.name;
    }
    if (node.type === "MemberExpression" && !node.computed && node.property.type === "Identifier") {
        return node.property.name;
    }
    return null;
}

/** The characters that make a string able to change the shape of the markup around it. */
const MARKUP_CHARACTERS = /[<>&"']/;

/**
 * Type names that describe a value with no string in it at all.
 *
 * Read by name rather than by `ts.TypeFlags`, so this rule imports no TypeScript. The parser
 * loads its own copy of the compiler, and a second copy here would be a second set of enum
 * values to keep in step.
 */
const MARKUP_FREE_TYPES = new Set([
    "number", "boolean", "bigint", "true", "false", "undefined", "null", "never",
]);

/**
 * True when nothing of this type can contain a markup character.
 *
 * A string literal type counts when the literal itself is clean, which is what makes
 * `cond ? " checked" : ""` readable as the attribute fragment it is.
 *
 * @param {any} checker a TypeScript TypeChecker
 * @param {any} type a TypeScript Type
 * @returns {boolean}
 */
function typeCannotCarryMarkup(checker, type) {
    if (type.isUnion()) {
        return type.types.every((/** @type {any} */ member) => typeCannotCarryMarkup(checker, member));
    }
    if (type.isStringLiteral()) {
        return !MARKUP_CHARACTERS.test(type.value);
    }
    if (type.isNumberLiteral()) {
        return true;
    }

    return MARKUP_FREE_TYPES.has(checker.typeToString(type));
}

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
 * @param {import("estree").Node} node
 * @returns {boolean}
 */
function isSafe(node) {
    switch (node.type) {
    case "Literal":
        return true;

    case "TemplateLiteral":
        return node.expressions.every(isSafe);

    case "Identifier":
    case "MemberExpression": {
        const name = nameOf(node);
        return name !== null && namedAsHtml(name);
    }

    case "CallExpression": {
        const name = nameOf(node.callee);
        if (name === null) {
            return false;
        }
        return SAFE_CALLS.has(name) || namedAsHtml(name);
    }

    // `cond ? a : b` is markup only if both answers are.
    case "ConditionalExpression":
        return isSafe(node.consequent) && isSafe(node.alternate);

    // `a || b` and `a ?? b` can yield either side. `a && b` yields b, or the falsy a, which
    // is "" or null or 0 and carries no markup.
    case "LogicalExpression":
        return node.operator === "&&"
            ? isSafe(node.right)
            : isSafe(node.left) && isSafe(node.right);

    case "BinaryExpression":
        return node.operator === "+" && isSafe(node.left) && isSafe(node.right);

    case "TSNonNullExpression":
    case "TSAsExpression":
    case "ChainExpression":
        // @ts-expect-error the wrapped node is what this rule judges
        return isSafe(node.expression);

    default:
        return false;
    }
}

/** @type {import("eslint").Rule.RuleModule} */
export default {
    meta: {
        type: "problem",
        docs: {
            description:
                "Require an interpolation in built HTML to be escaped or named as HTML",
        },
        schema: [],
        messages: {
            unescaped:
                "This value is interpolated into HTML without being escaped. Wrap it in "
                + "escapeHtml(), or, if it is already markup, give it a name ending in Html "
                + "so the next reader can see that from here.",
        },
    },

    create(context) {
        const types = typeServices(context);

        /**
         * @param {import("estree").Node} node
         * @returns {boolean}
         */
        function accepted(node) {
            if (isSafe(node)) {
                return true;
            }
            if (types === null) {
                return false;
            }
            const tsNode = types.map.get(node);
            if (tsNode === undefined) {
                return false;
            }

            return typeCannotCarryMarkup(types.checker, types.checker.getTypeAtLocation(tsNode));
        }

        /**
         * @param {import("estree").TemplateLiteral} template
         */
        function check(template) {
            for (const expression of template.expressions) {
                if (!accepted(expression)) {
                    context.report({node: expression, messageId: "unescaped"});
                }
            }
        }

        return {
            AssignmentExpression(node) {
                if (node.right.type !== "TemplateLiteral") {
                    return;
                }
                const target = node.left;
                if (target.type !== "MemberExpression" || target.computed) {
                    return;
                }
                if (target.property.type !== "Identifier" || !SINK_PROPERTIES.has(target.property.name)) {
                    return;
                }
                check(node.right);
            },

            CallExpression(node) {
                if (nameOf(node.callee) !== "insertAdjacentHTML") {
                    return;
                }
                const markup = node.arguments[1];
                if (markup !== undefined && markup.type === "TemplateLiteral") {
                    check(markup);
                }
            },
        };
    },
};
