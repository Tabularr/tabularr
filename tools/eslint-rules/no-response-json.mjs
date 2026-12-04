/** Requires JSON responses to settle through app/json-request. */
import {resolve} from "node:path";

const OWNER = "web/assets/js/app/json-request.js";
export const RAW_RESPONSE_READERS = {
    // Quit reads busy task metadata and accepts a successful response without a JSON body.
    "web/assets/js/app/desktop-shell.js": ["requestQuit"],
    // Chunk transfers use response status and received offsets to retry or resynchronize.
    "web/assets/js/app/file-upload.js": ["sendChunk"],
    // Icon search reads X-Icon-Catalog to distinguish an unreachable catalog from no matches.
    "web/assets/js/app/icon-picker-iconify.js": ["searchIconify"],
    // Launch feedback accepts an existing Response or an HTMX XMLHttpRequest.
    "web/assets/js/app/media-table-scan.js": ["reportScanLaunch"],
    // Stream probes read JSON errors and leave the successful stream body unread.
    "web/assets/js/app/player-mount.js": ["probeStream"],
    // A setup step's save accepts any success, such as the General page's HTML, and reads a JSON refusal.
    "web/assets/js/app/setup.js": ["refusalOf"],
    // Restart recovery accepts any HTTP success, or the app's own 503, as evidence that the server answers.
    "web/assets/js/app/system-menu.js": ["pollHealth"],
    // Preset import reads JSON errors and swaps the successful HTML response.
    "web/assets/js/app/track-preset-builder.js": ["readJsonBody"],
};

/** @type {import("eslint").Rule.RuleModule} */
export default {
    meta: {
        type: "problem",
        docs: {description: "Settle JSON response failures through the shared request helper"},
        schema: [],
        messages: {responseJson: "Use requestJson() from app/json-request to read a fetch Response."},
    },
    create(context) {
        const source = context.sourceCode;
        const filename = context.filename.replaceAll("\\", "/");
        const absolute = path => resolve(context.cwd, path).replaceAll("\\", "/");
        if (filename === absolute(OWNER)) {
            return {};
        }
        const readers = Object.entries(RAW_RESPONSE_READERS).find(([path]) => filename === absolute(path))?.[1] || [];

        /** Resolves a binding in the expression's lexical scope. */
        function binding(node) {
            for (let scope = source.getScope(node); scope; scope = scope.upper) {
                const variable = scope.set.get(node.name);
                if (variable) {
                    return variable;
                }
            }
            return null;
        }

        /** Resolves fetch and CSRF transport aliases without treating a shadowed function as fetch. */
        function transportOf(node, seen = new Set()) {
            if (!node || seen.has(node)) {
                return false;
            }
            seen.add(node);
            if (node.type === "MemberExpression") {
                return ["window", "globalThis"].includes(node.object.name) && (node.property.name || node.property.value) === "fetch";
            }
            if (node.type !== "Identifier") {
                return false;
            }
            const variable = binding(node);
            if (!variable || variable.defs.length === 0) {
                return ["fetch", "postForm", "postJson"].includes(node.name);
            }
            return variable.defs.some(definition => {
                if (definition.type === "ImportBinding") {
                    return definition.parent.source.value === "app/csrf" && ["postForm", "postJson"].includes(definition.node.imported?.name);
                }
                return definition.node.type === "VariableDeclarator" && transportOf(definition.node.init, seen);
            });
        }

        /** Recognizes response origins, aliases, clones and promise callback parameters. */
        function responseOf(node, seen = new Set()) {
            if (!node || seen.has(node)) {
                return false;
            }
            seen.add(node);
            if (node.type === "AwaitExpression" || node.type === "ChainExpression") {
                return responseOf(node.argument || node.expression, seen);
            }
            if (node.type === "CallExpression") {
                const callee = node.callee;
                if (transportOf(callee)) {
                    return true;
                }
                if (callee.type === "MemberExpression" && (callee.property.name || callee.property.value) === "clone") {
                    return responseOf(callee.object, seen);
                }
            }
            if (node.type !== "Identifier") {
                return false;
            }
            const variable = binding(node);
            if (!variable) {
                return false;
            }
            for (const definition of variable.defs) {
                if (definition.node.type === "VariableDeclarator" && responseOf(definition.node.init, seen)) {
                    return true;
                }
                if (definition.type === "Parameter") {
                    const fn = definition.node;
                    const call = fn.parent;
                    if (call?.type === "CallExpression" && call.callee.type === "MemberExpression"
                        && call.callee.property.name === "then" && fn.params[0] === definition.name
                        && responseOf(call.callee.object, seen)) {
                        return true;
                    }
                }
            }
            return variable.references.some(reference => reference.writeExpr && responseOf(reference.writeExpr, seen));
        }

        /** Reads Response annotations when the configured TypeScript program is available. */
        function typedResponse(node) {
            const services = source.parserServices;
            if (!services.program || !services.esTreeNodeToTSNodeMap) {
                return false;
            }
            const type = services.program.getTypeChecker().getTypeAtLocation(services.esTreeNodeToTSNodeMap.get(node));
            const types = type.types || [type];
            return types.some(part => part.getSymbol()?.getName() === "Response");
        }

        return {
            CallExpression(node) {
                const callee = node.callee;
                if (callee.type !== "MemberExpression" || (callee.property.name || callee.property.value) !== "json") {
                    return;
                }
                let parent = node.parent;
                while (parent) {
                    if (parent.type === "FunctionDeclaration" && readers.includes(parent.id?.name)) {
                        return;
                    }
                    parent = parent.parent;
                }
                if (responseOf(callee.object) || typedResponse(callee.object)) {
                    context.report({node, messageId: "responseJson"});
                }
            },
        };
    },
};
