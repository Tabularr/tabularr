/** Reports catches that only surround the settled JSON request helper. */
/** @type {import("eslint").Rule.RuleModule} */
export default {
    meta: {
        type: "problem",
        docs: {description: "Handle requestJson failures through its result"},
        schema: [],
        messages: {settledRequest: "requestJson() resolves failures. Inspect its result and remove this catch."},
    },
    create(context) {
        const source = context.sourceCode;

        /** Identifies the imported helper without treating a shadowed function as the helper. */
        function isRequest(node) {
            if (node.type !== "Identifier") {
                return false;
            }
            for (let scope = source.getScope(node); scope; scope = scope.upper) {
                const variable = scope.set.get(node.name);
                if (variable) {
                    return variable.defs.some(definition => definition.type === "ImportBinding"
                        && definition.parent.source.value === "app/json-request"
                        && definition.node.imported?.name === "requestJson");
                }
            }
            return false;
        }

        /** Excludes argument evaluation that can throw before the helper receives control. */
        function safeArgument(node) {
            switch (node.type) {
                case "Identifier":
                case "Literal":
                case "ArrowFunctionExpression":
                case "FunctionExpression":
                    return true;
                case "TemplateLiteral":
                    return node.expressions.every(safeArgument);
                case "BinaryExpression":
                    return node.operator === "+" && safeArgument(node.left) && safeArgument(node.right);
                case "ObjectExpression":
                    return node.properties.every(property => property.type === "Property" && !property.computed
                        && property.kind === "init" && safeArgument(property.value));
                case "ArrayExpression":
                    return node.elements.every(element => element === null || safeArgument(element));
                default:
                    return false;
            }
        }

        /** Allows binding the result without nested destructuring or default initializers that can throw. */
        function safeTarget(node) {
            return node.type === "Identifier" || (node.type === "ObjectPattern"
                && node.properties.every(property => property.type === "Property" && !property.computed
                    && property.value.type === "Identifier"));
        }

        /** Accepts result reads and awaited requests while excluding other calls. */
        function safeExpression(node, state) {
            if (!node) {
                return true;
            }
            switch (node.type) {
                case "Identifier":
                case "Literal":
                    return true;
                case "AwaitExpression": {
                    const call = node.argument;
                    if (call.type !== "CallExpression" || !isRequest(call.callee)
                        || !call.arguments.every(safeArgument)) {
                        return false;
                    }
                    state.request = true;
                    return true;
                }
                case "MemberExpression":
                    return safeExpression(node.object, state)
                        && (!node.computed || safeExpression(node.property, state));
                case "ChainExpression":
                    return safeExpression(node.expression, state);
                case "UnaryExpression":
                    return node.operator !== "delete" && safeExpression(node.argument, state);
                case "BinaryExpression":
                case "LogicalExpression":
                    return safeExpression(node.left, state) && safeExpression(node.right, state);
                case "ConditionalExpression":
                    return safeExpression(node.test, state) && safeExpression(node.consequent, state)
                        && safeExpression(node.alternate, state);
                case "AssignmentExpression":
                    return node.operator === "=" && safeTarget(node.left) && safeExpression(node.right, state);
                default:
                    return false;
            }
        }

        /** Accepts control flow that reads the settled result without calling other code. */
        function safeStatement(node, state) {
            switch (node.type) {
                case "BlockStatement":
                    return node.body.every(statement => safeStatement(statement, state));
                case "VariableDeclaration":
                    return node.declarations.every(declaration => safeTarget(declaration.id)
                        && safeExpression(declaration.init, state));
                case "ExpressionStatement":
                    return safeExpression(node.expression, state);
                case "ReturnStatement":
                    return safeExpression(node.argument, state);
                case "IfStatement":
                    return safeExpression(node.test, state) && safeStatement(node.consequent, state)
                        && (!node.alternate || safeStatement(node.alternate, state));
                case "EmptyStatement":
                    return true;
                default:
                    return false;
            }
        }

        return {
            TryStatement(node) {
                const state = {request: false};
                if (node.handler && safeStatement(node.block, state) && state.request) {
                    context.report({node: node.handler, messageId: "settledRequest"});
                }
            },
        };
    },
};
