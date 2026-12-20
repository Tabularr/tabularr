// The parts of tools/css-style-fingerprint.mjs that need no browser: the reading of a state
// rule's selector and the comparison of two fingerprints.

export const FORMAT_VERSION = 2;

/** The user action states a capture forces, in the order it forces them. */
export const STATES = ["hover", "active", "focus", "focus-visible", "focus-within"];

/**
 * Starts a server, waits until it answers, and then runs a step that needs what the server made,
 * such as the database of the visual fixture, which its server seeds as it starts. A server whose
 * wait or whose step fails is stopped, so a failed run leaves nothing on the port.
 *
 * @template T
 * @param {{start: () => T, answers: () => Promise<void>, then: () => void, stop: (server: T) => void}} run
 * @returns {Promise<T>} the server, which answers
 */
export async function startedServer({start, answers, then, stop}) {
    const server = start();
    try {
        await answers();
        then();
    } catch (error) {
        stop(server);
        throw error;
    }

    return server;
}

const STATE_NAMES = new Set(STATES);

function skipString(text, index) {
    const quote = text[index];
    let cursor = index + 1;
    while (cursor < text.length && text[cursor] !== quote) {
        cursor += text[cursor] === "\\" ? 2 : 1;
    }

    return cursor;
}

/** Calls `visit(character, index, depth)` for each character outside strings and escapes. */
function walk(text, from, visit) {
    let depth = 0;
    for (let index = from; index < text.length; index += 1) {
        const character = text[index];
        if (character === "\\") {
            index += 1;
            continue;
        }
        if (character === "\"" || character === "'") {
            index = skipString(text, index);
            continue;
        }
        if (character === ")" || character === "]") {
            depth -= 1;
        }
        if (visit(character, index, depth) === false) {
            return;
        }
        if (character === "(" || character === "[") {
            depth += 1;
        }
    }
}

/** Splits a selector list at its top-level commas, keeping each part's offset. */
function splitTopLevel(text) {
    const parts = [];
    let start = 0;
    walk(text, 0, (character, index, depth) => {
        if (character === "," && depth === 0) {
            parts.push({text: text.slice(start, index), start});
            start = index + 1;
        }
    });
    parts.push({text: text.slice(start), start});

    return parts;
}

/** The end of the compound selector that holds `from`, which sits at depth 0 of `text`. */
function compoundEnd(text, from) {
    let end = text.length;
    walk(text, from, (character, index, depth) => {
        if (depth === 0 && /[\s>+~]/u.test(character)) {
            end = index;
            return false;
        }

        return true;
    });

    return end;
}

/** The start of the compound selector that holds `at`, which sits at depth 0 of `text`. */
function compoundStart(text, at) {
    let start = 0;
    walk(text, 0, (character, index, depth) => {
        if (index >= at) {
            return false;
        }
        if (depth === 0 && /[\s>+~]/u.test(character)) {
            start = index + 1;
        }

        return true;
    });

    return start;
}

/** The `)` that closes the argument starting at `from`. */
function closingParen(text, from) {
    let close = text.length;
    walk(text, from, (character, index, depth) => {
        if (character === ")" && depth === -1) {
            close = index;
            return false;
        }

        return true;
    });

    return close;
}

/** Each state pseudo-class in `text`, with the functional pseudo-classes that enclose it. */
function stateOccurrences(text) {
    const found = [];
    const stack = [];
    walk(text, 0, (character, index) => {
        if (character === "(") {
            const name = /([\w-]*)$/u.exec(text.slice(0, index))[1].toLowerCase();
            stack.push({name, open: index});
        } else if (character === ")") {
            stack.pop();
        } else if (character === ":" && text[index + 1] !== ":" && text[index - 1] !== ":") {
            const name = /^[\w-]+/u.exec(text.slice(index + 1))?.[0] ?? "";
            const end = index + 1 + name.length;
            if (STATE_NAMES.has(name) && text[end] !== "(") {
                found.push({start: index, end, state: name, stack: [...stack]});
            }
        }
    });

    return found;
}

/** Rewrites every state pseudo-class so that `text` matches as if each state applied. */
function withStatesApplied(text) {
    let out = "";
    let last = 0;
    for (const occurrence of stateOccurrences(text)) {
        const negated = occurrence.stack.filter((entry) => entry.name === "not").length % 2 === 1;
        out += `${text.slice(last, occurrence.start)}${negated ? ":not(*)" : ":is(*)"}`;
        last = occurrence.end;
    }

    return out + text.slice(last);
}

/** Drops a trailing pseudo-element, which querySelectorAll cannot match. */
function withoutPseudoElement(compound) {
    return compound.replace(/(?:::[\w-]+(?:\([^)]*\))?|:(?:before|after|first-line|first-letter))$/u, "");
}

/**
 * Reads which element each state pseudo-class in a selector list applies to.
 *
 * Each result is `{anchor, relative, state}`. `anchor` is a selector for the element that takes
 * the state, or for the element whose `:has()` holds it, and then `relative` selects the element
 * that takes the state from each anchor. A state on a pseudo-element or on a sibling named in
 * `:has()` has no result.
 */
export function stateTargetsOf(selectorText) {
    const targets = new Map();
    for (const {text: complex} of splitTopLevel(selectorText)) {
        for (const occurrence of stateOccurrences(complex)) {
            const outer = occurrence.stack.length === 0 ? occurrence.start : occurrence.stack[0].open;
            if (complex.slice(compoundStart(complex, outer), occurrence.start).includes("::")) {
                continue;
            }
            const anchor = withStatesApplied(withoutPseudoElement(complex.slice(0, compoundEnd(complex, outer)).trim()));
            const hasIndex = occurrence.stack.findIndex((entry) => entry.name === "has");
            let relative = null;
            if (hasIndex !== -1) {
                const has = occurrence.stack[hasIndex];
                const argument = complex.slice(has.open + 1, closingParen(complex, has.open + 1));
                const offset = (occurrence.stack[hasIndex + 1]?.open ?? occurrence.start) - has.open - 1;
                const alternative = splitTopLevel(argument).findLast((part) => part.start <= offset);
                relative = alternative.text.slice(0, compoundEnd(alternative.text, offset - alternative.start)).trim();
                if (/^[+~]/u.test(relative)) {
                    continue;
                }
                relative = withStatesApplied(relative);
            }
            const target = {anchor, relative, state: occurrence.state};
            targets.set(JSON.stringify(target), target);
        }
    }

    return [...targets.values()];
}

export function classMatches(classList, prefixes) {
    return (classList ?? "").split(/\s+/u).some((name) => prefixes.some((prefix) => name === prefix
        || name.startsWith(`${prefix}-`) || name.startsWith(`${prefix}__`)));
}

const PSEUDO_ELEMENT = /::(?:before|after)$/u;

function elementOf(key) {
    return key.replace(PSEUDO_ELEMENT, "");
}

function changedProperties(before, beforeId, after, afterId) {
    const leftValues = new Map(before.properties.map((property, index) => [property, before.styles[beforeId][index]]));
    const rightValues = new Map(after.properties.map((property, index) => [property, after.styles[afterId][index]]));

    return [...new Set([...leftValues.keys(), ...rightValues.keys()])]
        .filter((property) => leftValues.get(property) !== rightValues.get(property))
        .map((property) => `${property}: ${leftValues.get(property)} -> ${rightValues.get(property)}`);
}

/**
 * Compares two fingerprints and returns the report lines, the counts and whether the two were
 * comparable. Under a state, an element the capture did not record kept its rest style.
 */
export function compareFingerprints(before, after, prefixes) {
    if (before.version !== FORMAT_VERSION || after.version !== FORMAT_VERSION) {
        return {lines: ["The two fingerprints have different formats. Capture both with this tool."], unexpected: 0, expected: 0, states: 0, surfaces: 0, incomparable: true};
    }

    const lines = [];
    let unexpected = 0;
    let expected = 0;
    let stateCount = 0;
    let incomparable = false;
    let targetsDiffer = false;

    const carries = (left, right, element) => prefixes.length > 0
        && (classMatches(right.classes[elementOf(element)], prefixes) || classMatches(left.classes[elementOf(element)], prefixes));
    const report = (surface, element, classes, change, isExpected, state) => {
        if (isExpected) {
            expected += 1;
        } else {
            unexpected += 1;
        }
        const label = classes === undefined ? "" : ` [${classes}]`;
        const under = state === null ? "" : ` under ${state}`;
        lines.push(`${isExpected ? "expected" : "CHANGED"} ${surface} ${element}${label}${under}: ${change}`);
    };
    const compare = (surface, element, classes, leftId, rightId, isExpected, state = null) => {
        if (leftId === undefined && rightId === undefined) {
            return;
        }
        if (leftId === undefined || rightId === undefined) {
            report(surface, element, classes, leftId === undefined ? "element added" : "element removed", isExpected, state);
            return;
        }
        const changed = changedProperties(before, leftId, after, rightId);
        if (changed.length > 0) {
            report(surface, element, classes, changed.join("; "), isExpected, state);
        }
    };

    const surfaceKeys = [...new Set([...Object.keys(before.surfaces), ...Object.keys(after.surfaces)])].sort();
    for (const surface of surfaceKeys) {
        const left = before.surfaces[surface];
        const right = after.surfaces[surface];
        if (left === undefined || right === undefined) {
            lines.push(`${surface}: captured in only one fingerprint`);
            incomparable = true;
            continue;
        }
        const paths = [...new Set([...Object.keys(left.elements), ...Object.keys(right.elements)])].sort();
        for (const element of paths) {
            compare(surface, element, right.classes[element] ?? left.classes[element], left.elements[element], right.elements[element],
                carries(left, right, element));
        }

        const leftTargets = new Set(left.targets);
        const rightTargets = new Set(right.targets);
        for (const target of [...new Set([...leftTargets, ...rightTargets])].sort()) {
            const targetElement = target.slice(0, target.lastIndexOf("|"));
            if (left.elements[targetElement] === undefined || right.elements[targetElement] === undefined) {
                continue;
            }
            if (!leftTargets.has(target) || !rightTargets.has(target)) {
                lines.push(`${surface} ${target}: state captured in only one fingerprint`);
                incomparable = true;
                targetsDiffer = true;
                continue;
            }
            stateCount += 1;
            const leftState = left.states[target] ?? {};
            const rightState = right.states[target] ?? {};
            const targetCarries = carries(left, right, targetElement);
            for (const element of [...new Set([...Object.keys(leftState), ...Object.keys(rightState)])].sort()) {
                if (left.elements[elementOf(element)] === undefined || right.elements[elementOf(element)] === undefined) {
                    continue;
                }
                compare(surface, element, right.classes[element] ?? left.classes[element],
                    leftState[element] ?? left.elements[element], rightState[element] ?? right.elements[element],
                    targetCarries || carries(left, right, element), target);
            }
        }
    }

    for (const [surface, message] of Object.entries({...before.failed, ...after.failed})) {
        lines.push(`${surface}: not captured (${message})`);
        incomparable = true;
    }
    if (targetsDiffer) {
        lines.push("The two captures forced different state targets. Capture the second with --targets-from=<first.json>.");
    }

    return {lines, unexpected, expected, states: stateCount, surfaces: surfaceKeys.length, incomparable};
}

/**
 * Runs in the page and returns every element that reaches past its container, as
 * `{element, container, axis, by}` with a readable label for each and the overflow in pixels.
 *
 * An element's container is its nearest ancestor that clips or that draws an edge: a border, a
 * fill, a shadow or a background image. Reaching past a clipping ancestor hides part of the
 * element, and reaching past a drawn edge pokes out of the box a reader sees, so both compare
 * the element's border box with the container's padding box. An ancestor that scrolls in an
 * axis ends the search in that axis, because its content may be wider than it by design.
 * Inline boxes, fixed and absolutely positioned boxes, unpainted boxes such as a closed
 * `<details>` body, anything inside an `ignore` match and anything smaller than a pixel are
 * skipped, and the search stops at a positioned ancestor,
 * whose own placement is a deliberate escape, and at a `clipsOnPurpose` match, which cuts its
 * content off by design. The document scrolling sideways is reported as `{element: "document"}`.
 *
 * It reads only `document` and `window`, so it can be handed to `page.evaluate` as it is.
 */
export function findOverflows({ignore, clipsOnPurpose = "", tolerance}) {
    const label = (element) => {
        const classes = typeof element.className === "string" ? element.className.trim().split(/\s+/u).filter(Boolean) : [];

        return element.localName + (element.id ? `#${element.id}` : "") + classes.map((name) => `.${name}`).join("");
    };
    const pathOf = (element) => {
        const parts = [];
        for (let node = element; node !== null && node.nodeType === 1; node = node.parentElement) {
            const parent = node.parentElement;
            parts.unshift(`${node.localName}:${parent === null ? 0 : Array.prototype.indexOf.call(parent.children, node)}`);
        }

        return parts.join(">");
    };
    const isClear = (color) => color === "" || color === "transparent" || /rgba\([^)]*,\s*0\)$|\/\s*0\)$/u.test(color);
    const drawsEdge = (style) => ["top", "right", "bottom", "left"].some((side) => parseFloat(style.getPropertyValue(`border-${side}-width`)) > 0
            && style.getPropertyValue(`border-${side}-style`) !== "none" && !isClear(style.getPropertyValue(`border-${side}-color`)))
        || !isClear(style.backgroundColor)
        || (style.backgroundImage !== "" && style.backgroundImage !== "none")
        || (style.boxShadow !== "" && style.boxShadow !== "none");
    const scrolls = (value) => value === "auto" || value === "scroll";
    const clips = (value) => value === "hidden" || value === "clip";
    const paddingBox = (element, style) => {
        const box = element.getBoundingClientRect();

        return {
            left: box.left + parseFloat(style.borderLeftWidth || "0"),
            right: box.right - parseFloat(style.borderRightWidth || "0"),
            top: box.top + parseFloat(style.borderTopWidth || "0"),
            bottom: box.bottom - parseFloat(style.borderBottomWidth || "0"),
        };
    };

    const findings = [];
    const root = document.documentElement;
    if (root.scrollWidth > root.clientWidth + tolerance) {
        findings.push({element: "document", path: "html:0", container: "viewport", axis: "x", by: root.scrollWidth - root.clientWidth});
    }

    for (const element of document.body.querySelectorAll("*")) {
        if ((ignore !== "" && element.closest(ignore) !== null)) {
            continue;
        }
        const style = window.getComputedStyle(element);
        if (["none", "contents", "inline"].includes(style.display) || style.visibility !== "visible"
            || ["fixed", "absolute"].includes(style.position)) {
            continue;
        }
        // The content of a closed `<details>` keeps a layout box that is never painted.
        if (typeof element.checkVisibility === "function" && !element.checkVisibility()) {
            continue;
        }
        const box = element.getBoundingClientRect();
        if (box.width < 1 || box.height < 1) {
            continue;
        }
        const open = {x: true, y: true};
        for (let ancestor = element.parentElement; ancestor !== null && ancestor !== document.body && (open.x || open.y); ancestor = ancestor.parentElement) {
            if (clipsOnPurpose !== "" && ancestor.matches(clipsOnPurpose)) {
                break;
            }
            const outer = window.getComputedStyle(ancestor);
            const edge = drawsEdge(outer);
            for (const axis of ["x", "y"]) {
                if (!open[axis]) {
                    continue;
                }
                const overflow = axis === "x" ? outer.overflowX : outer.overflowY;
                if (scrolls(overflow)) {
                    open[axis] = false;
                    continue;
                }
                if (!edge && !clips(overflow)) {
                    continue;
                }
                open[axis] = false;
                const inner = paddingBox(ancestor, outer);
                // A container drawn smaller than a pixel in this axis is a collapsed region, such
                // as a closed disclosure, whose content is hidden on purpose.
                if ((axis === "x" ? inner.right - inner.left : inner.bottom - inner.top) < 1) {
                    continue;
                }
                const by = axis === "x"
                    ? Math.max(inner.left - box.left, box.right - inner.right)
                    : Math.max(inner.top - box.top, box.bottom - inner.bottom);
                if (by > tolerance) {
                    findings.push({element: label(element), path: pathOf(element), container: label(ancestor), axis, by: Math.round(by)});
                }
            }
            if (["fixed", "absolute"].includes(outer.position)) {
                break;
            }
        }
    }

    return findings;
}
