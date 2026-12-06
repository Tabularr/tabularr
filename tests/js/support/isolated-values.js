/**
 * Finds the values a script writes into a sentence of a template literal without isolating them,
 * for `names-in-sentences-are-isolated.test.js`.
 *
 * A template's text is followed as HTML, so a value inside a tag or an attribute is not in a
 * sentence, and a value inside an inline element such as `<strong>` still is. A value is a name
 * when its expression ends in a word such as name, title, folder, file, tag, library, or
 * connection, and a path when it goes through `displayPath()` or ends in path or dir. It is in a
 * sentence when words stand right before or after it in the template.
 */

/** The elements that continue the text around them. */
const INLINE = new Set(["a", "abbr", "b", "bdi", "code", "em", "i", "kbd", "mark", "q", "s", "small", "span", "strong", "sub", "sup", "time", "u"]);

/** The helpers that isolate a value, as the test asks. */
export const ISOLATING = /^(?:isolate|isolatePath|nameHtml|pathHtml)\(|(?:isolate|isolatePath|nameHtml|pathHtml)(?:\([^()]*\)|\))\)*$/;

/** An expression that ends in the name of a thing a person names. */
const NAME = /(?:^|[.\s(!?])[\w$]*?(?:name|title|folder|file|filename|tag|library|connection)s?(?:\[\d+\])?(?:\s*\|\|\s*(?:""|''))?\)*$/i;

/** An expression that shows a path, by its name or through a function that reads one, such as `pathOf(item)`. */
const PATH = /\bdisplayPath\(|(?:^|[.\s(])[\w$]*?(?:path|dir)(?:Of\([^()]*\))?\)*$/i;

/** What an escaping or conversion call wraps, which the patterns look through. */
const WRAPPERS = /^(?:escapeHtml|String)\((.*)\)$/s;

/**
 * Reads a file's template literals.
 *
 * @param {string} source
 * @returns {Array<{line: number, parts: Array<{text?: string, expression?: string, line: number}>}>}
 */
export function templatesOf(source) {
    const templates = [];
    let line = 1;
    let index = 0;
    const length = source.length;

    /** Skips a quoted string or a comment that starts at index, and says whether it did. */
    function skipOther() {
        const char = source[index];
        const next = source[index + 1];
        if (char === "/" && next === "/") {
            while (index < length && source[index] !== "\n") index++;
            return true;
        }
        if (char === "/" && next === "*") {
            index += 2;
            while (index < length && !(source[index] === "*" && source[index + 1] === "/")) {
                if (source[index] === "\n") line++;
                index++;
            }
            index += 2;
            return true;
        }
        if (char === "\"" || char === "'") {
            index++;
            while (index < length && source[index] !== char) {
                if (source[index] === "\\") index++;
                index++;
            }
            index++;
            return true;
        }
        // A regular expression literal, which a slash opens where a value starts.
        if (char === "/" && /(?:^|[(,=:[!&|?{};+\-*%<>~^]|\breturn|\btypeof)\s*$/.test(source.slice(Math.max(0, index - 12), index))) {
            index++;
            let inClass = false;
            while (index < length && source[index] !== "\n" && (inClass || source[index] !== "/")) {
                if (source[index] === "\\") index++;
                else if (source[index] === "[") inClass = true;
                else if (source[index] === "]") inClass = false;
                index++;
            }
            index++;
            return true;
        }
        return false;
    }

    /** Reads the template that starts at index, after its backtick. */
    function readTemplate() {
        const template = {line, parts: []};
        let text = "";
        index++;
        while (index < length && source[index] !== "`") {
            if (source[index] === "\\") {
                text += source.slice(index, index + 2);
                index += 2;
                continue;
            }
            if (source[index] === "$" && source[index + 1] === "{") {
                template.parts.push({text, line});
                text = "";
                index += 2;
                const start = index;
                const startLine = line;
                let depth = 1;
                while (index < length && depth > 0) {
                    if (skipOther()) continue;
                    if (source[index] === "`") {
                        templates.push(...[readTemplate()].filter(Boolean));
                        continue;
                    }
                    if (source[index] === "{") depth++;
                    if (source[index] === "}") depth--;
                    if (source[index] === "\n") line++;
                    index++;
                }
                template.parts.push({expression: source.slice(start, index - 1).trim(), line: startLine});
                continue;
            }
            if (source[index] === "\n") line++;
            text += source[index];
            index++;
        }
        index++;
        template.parts.push({text, line});
        return template;
    }

    while (index < length) {
        if (skipOther()) continue;
        if (source[index] === "`") {
            templates.push(readTemplate());
            continue;
        }
        if (source[index] === "\n") line++;
        index++;
    }
    return templates;
}

/**
 * The values each template of a file writes into a sentence or shows as a path without isolating
 * them.
 *
 * @param {string} source
 * @returns {Array<{line: number, expression: string, finding: string}>}
 */
export function unisolatedValues(source) {
    const found = [];
    for (const template of templatesOf(source)) {
        let state = "text";
        let quote = "";
        let tag = "";
        let before = "";
        /** @type {Array<{line: number, expression: string, before: string, after: string}>} */
        let waiting = [];
        // A template that writes an element is HTML, and a name it shows is checked wherever it
        // stands, alone or in a sentence. A template without one may be a request address or a
        // selector, so only a name with words beside it is read as shown.
        const isHtml = template.parts.some((part) => /<[a-zA-Z/]/.test(part.text ?? ""));
        const endBlock = () => {
            for (const name of waiting) {
                if (isHtml || /[\p{L}"“(:]\s*$/u.test(name.before) || /^\s*[\p{L}"”):]/u.test(name.after)) {
                    found.push({line: name.line, expression: name.expression, finding: "shows a name without isolate() or nameHtml()"});
                }
            }
            waiting = [];
        };
        const addText = (text) => {
            before += text;
            for (const name of waiting) name.after += text;
        };
        for (const part of template.parts) {
            if (part.text !== undefined) {
                for (const char of part.text) {
                    if (state === "text") {
                        if (char === "<") {
                            state = "tag";
                            tag = "";
                        } else {
                            addText(char);
                        }
                    } else if (state === "tag") {
                        if (char === ">") {
                            state = "text";
                            const element = /^\/?([a-zA-Z][a-zA-Z0-9]*)/.exec(tag)?.[1]?.toLowerCase() ?? "";
                            if (!INLINE.has(element)) {
                                endBlock();
                                before = "";
                            }
                        } else if (char === "\"" || char === "'") {
                            state = "attribute";
                            quote = char;
                        } else {
                            tag += char;
                        }
                    } else if (char === quote) {
                        state = "tag";
                    }
                }
                continue;
            }
            const expression = part.expression ?? "";
            // A template that opens inside a tag, or a selector such as `input[name="${name}"]`,
            // holds the value in an attribute, which the text before it shows by its `="`.
            const inAttribute = /=\s*["']?$|--$|var\($/.test(before);
            if (state === "text" && !inAttribute && !ISOLATING.test(expression)) {
                let inner = expression;
                for (let unwrapped = WRAPPERS.exec(inner); unwrapped; unwrapped = WRAPPERS.exec(inner)) inner = unwrapped[1].trim();
                if (PATH.test(inner)) {
                    found.push({line: part.line, expression, finding: "shows a path without pathHtml()"});
                } else if (NAME.test(inner)) {
                    waiting.push({line: part.line, expression, before, after: ""});
                }
            }
            addText("\u0001");
        }
        endBlock();
    }
    return found.sort((a, b) => a.line - b.line);
}
