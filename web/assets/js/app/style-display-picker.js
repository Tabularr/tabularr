/**
 * The Show As popover of the Style Preset Builder: what a style shows a number as, the range it
 * runs over, and its color or color scale.
 *
 * One picker serves every row. It holds no value of its own: each control writes the style's
 * display through `onChange`, and the popover is drawn again from it.
 */

import {colorLabel, isCompleteColor, mixSpace, normalizeColor, renderColorSwatches} from "app/color-picker";
import {escapeHtml} from "app/core";
import {formatCount} from "app/count-formatter";
import {requestJson} from "app/json-request";
import {openMenu} from "app/menu-controller";
import {pinPopoverToAnchor} from "app/popover-anchor";
import {collectFilterParams} from "app/presets";
import {BAR_FORMS, DEFAULT_SCALE, MAX_SCALE_COLORS, SHAPES, SHAPE_COLORS, normalizeDisplay, paintCssValue, paintShade, rangeProblem} from "app/style-display";

/** @typedef {import("app/style-display").StyleDisplay} StyleDisplay */

const RANGE_URL = "/ui/media/style-range";

/** @type {{element: HTMLElement, close: (restoreFocus: boolean) => void}|null} */
let open = null;

/**
 * Opens the popover at a row's Show As button.
 *
 * @param {{
 *   anchor: HTMLElement,
 *   display: StyleDisplay|null,
 *   columns: string[],
 *   number: {unit: string, range: [string, string]|null},
 *   onChange: (display: StyleDisplay|null) => void,
 *   onClose: (restoreFocus: boolean) => void,
 * }} config `columns` are the style's column keys, which Suggest reads.
 */
export function openStyleDisplayPicker({anchor, display, columns, number, onChange, onClose}) {
    closeStyleDisplayPicker();
    /** @type {StyleDisplay|null} */
    let current = display;
    /** The color being chosen: a place in the scale, or 0 for the one color. @type {number|null} */
    let stop = null;
    let status = "";
    let suggesting = false;
    /** Raised by a typed end, so an answer asked for before it is dropped. */
    let typed = 0;

    const element = document.createElement("div");
    element.className = "popover popover--sm popover--fixed style-display";
    element.setAttribute("role", "dialog");
    element.setAttribute("aria-label", "Show As");
    document.body.appendChild(element);

    const [knownFrom, knownTo] = number.range || ["", ""];
    let range = {from: display?.from ?? knownFrom, to: display?.to ?? knownTo};

    /** @param {Partial<StyleDisplay>} changes */
    const change = (changes) => {
        const base = current || {as: "value", ...range};
        current = normalizeDisplay({...base, ...changes});
        // A plain value stores no range, so the last one comes back with the next shape.
        range = current === null ? range : {from: current.from, to: current.to};
        onChange(current);
    };

    /** @param {StyleDisplay["as"]} as */
    const showAs = (as) => {
        stop = null;
        const scaled = (current?.scale || []).length > 0;
        // A shape brings its own color and its own choice about the number. A scale stays.
        change({as, number: undefined, color: scaled ? undefined : SHAPE_COLORS[as]});
        draw();
    };

    /** @param {boolean} scale */
    const colorBy = (scale) => {
        stop = null;
        change(scale
            ? {scale: current?.scale || [...DEFAULT_SCALE], color: undefined}
            : {scale: undefined, color: SHAPE_COLORS[current?.as || "value"]});
        draw();
    };

    /** @param {string} name @param {string} label @param {Array<{value: string, label: string}>} choices @param {string} value */
    const segmented = (name, label, choices, value, extraClass = "") => `<div class="segmented-control segmented-control--sm segmented-control--fill${extraClass}" role="group" aria-label="${label}">`
        + choices.map((choice) => `<button type="button" class="segmented-control__item" data-display-${name}="${choice.value}"`
            + (choice.description ? ` data-tooltip="${escapeHtml(choice.description)}"` : "")
            + ` aria-pressed="${choice.value === value}">${choice.label}</button>`).join("") + "</div>";

    /** The Bar Form choice, and a line under it that says what the chosen form draws. */
    const formsHtml = () => {
        const chosen = BAR_FORMS.find((form) => form.value === current?.form) || BAR_FORMS[0];
        return '<div class="style-display-label">Bar Form</div>'
            + segmented("form", "Bar form", BAR_FORMS, chosen.value, " style-display-forms")
            + `<div class="style-display-form-note">${escapeHtml(chosen.description)}</div>`;
    };

    /** @param {string} color @param {number} index @param {string} label */
    const stopHtml = (color, index, label) => `<button type="button" class="style-display-stop" data-display-stop="${index}"`
        + ` aria-expanded="${stop === index}" aria-label="${escapeHtml(label)}: ${escapeHtml(colorLabel(color))}" data-tooltip="${escapeHtml(colorLabel(color))}"`
        + ` style="background:${escapeHtml(paintCssValue(current, color))}"></button>`;

    const colorsHtml = () => {
        const scale = current?.scale;
        if (!scale) {
            return `<div class="style-display-stops">${stopHtml(current?.color || "", 0, "Color")}</div>`;
        }
        const names = scale.length === 2 ? ["From color", "To color"] : ["From color", "Middle color", "To color"];
        const ramps = scale.map((color, index) => (index === 0 ? "" : rampHtml(current, scale[index - 1], color)) + stopHtml(color, index, names[index])).join("");
        return `<div class="style-display-stops">${ramps}`
            + (scale.length < MAX_SCALE_COLORS
                ? '<button type="button" class="btn btn--sm btn--icon" data-display-add data-tooltip="Add a middle color" aria-label="Add a middle color">+</button>'
                : '<button type="button" class="btn btn--sm btn--icon" data-display-remove data-tooltip="Remove the middle color" aria-label="Remove the middle color">&minus;</button>')
            + "</div>";
    };

    const rangeHtml = () => {
        const input = (/** @type {"from"|"to"} */ end, /** @type {string} */ label, /** @type {string} */ known) =>
            `<label class="style-display-end">${label}<input type="text" class="control control--sm" data-display-end="${end}"`
            + ` value="${escapeHtml(current?.[end] || "")}" placeholder="${escapeHtml(known)}" autocomplete="off" spellcheck="false"></label>`;
        return `<div class="style-display-range">${input("from", "From", knownFrom)}${input("to", "To", knownTo)}`
            + `<button type="button" class="btn btn--sm" data-display-suggest${number.unit === "" ? " disabled" : ""}>Suggest</button></div>`;
    };

    const hint = () => {
        if (status !== "") {
            return status;
        }
        const problem = current === null ? "" : rangeProblem(current, number).message;
        if (problem !== "") {
            return problem;
        }
        if (number.range !== null) {
            return `${columns.length > 1 ? "These columns run" : "This column runs"} from ${knownFrom} to ${knownTo}.`;
        }
        return number.unit === ""
            ? "Enter the range these columns share."
            : "Suggest reads the libraries the table shows once and takes the range of the middle 90% of their values.";
    };

    const draw = () => {
        const shape = current?.as || "value";
        const scaled = Boolean(current?.scale);
        const focused = document.activeElement instanceof HTMLElement && element.contains(document.activeElement)
            ? selectorOf(document.activeElement) : "";
        element.innerHTML = segmented("as", "Show As", SHAPES, shape)
            + (shape === "bar" ? formsHtml() : "")
            + '<div class="style-display-label">Color</div>'
            + segmented("color", "Color", [{value: "one", label: shape === "value" ? "Style" : "One"}, {value: "scale", label: "Scale"}], scaled ? "scale" : "one")
            + (shape === "value" && !scaled ? "" : colorsHtml())
            + (stop === null ? "" : paletteHtml())
            + (shape === "value" && scaled
                ? '<div class="style-display-label">Colors The</div>' + segmented("on", "What the scale colors", [{value: "text", label: "Text"}, {value: "pill", label: "Pill"}], current?.on || "text")
                : "")
            + (current === null ? "" : rangeHtml()
                + (shape === "value" ? "" : `<label class="style-display-check"><input type="checkbox" data-display-number${current.number ? " checked" : ""}><span>Show the Number</span></label>`)
                + `<div class="style-display-hint" role="status">${escapeHtml(hint())}</div>`);
        if (focused !== "") {
            /** @type {HTMLElement|null} */ (element.querySelector(focused))?.focus({preventScroll: true});
        }
        refresh();
        position();
    };

    /** Brings what an edit changes in step without redrawing the field it is made in. */
    const refresh = () => {
        const problem = current === null ? null : rangeProblem(current, number);
        element.querySelectorAll("[data-display-end]").forEach((input) => {
            input.setAttribute("aria-invalid", String(problem !== null && problem[/** @type {"from"|"to"} */ (input.getAttribute("data-display-end"))]));
        });
        const suggestButton = element.querySelector("[data-display-suggest]");
        suggestButton?.setAttribute("aria-disabled", String(suggesting));
        const hintLine = element.querySelector(".style-display-hint");
        if (hintLine) {
            hintLine.textContent = hint();
        }
        const stops = element.querySelector(".style-display-stops");
        if (stops && !stops.contains(document.activeElement)) {
            stops.outerHTML = colorsHtml();
        }
    };

    const stopColor = () => current?.scale ? current.scale[stop ?? 0] : current?.color || "";

    const paletteHtml = () => '<div class="style-display-palette">' + renderColorSwatches(stopColor(), {}, paintShade(current))
        + '<div class="color-hex-row"><input class="color-hex-input" type="text" placeholder="Color" aria-label="Color name or hex value"'
        + ` autocomplete="off" spellcheck="false" value="${escapeHtml(colorLabel(stopColor()))}"></div></div>`;

    /** @param {string} color */
    const pickColor = (color) => {
        if (current?.scale) {
            change({scale: current.scale.map((known, index) => index === stop ? color : known)});
        } else {
            change({color});
        }
    };

    const suggest = async () => {
        if (suggesting) {
            return;
        }
        const asked = typed;
        suggesting = true;
        status = "Reading the library…";
        draw();
        const params = collectFilterParams();
        params.delete("page");
        params.set("columns", columns.join(","));
        const response = await requestJson(RANGE_URL + "?" + params.toString());
        if (open?.element !== element) {
            return;
        }
        suggesting = false;
        if (asked !== typed) {
            status = "";
            refresh();
            return;
        }
        const data = response.ok && response.data?.ok ? response.data.data : null;
        if (data === null) {
            status = String(response.data?.error?.message || response.data?.error || response.message || "The range could not be read.");
        } else {
            status = `The middle 90% of ${formatCount(Number(data.files) || 0)} values.`;
            change({from: String(data.from), to: String(data.to)});
        }
        draw();
    };

    /** @param {boolean} restoreFocus */
    const close = (restoreFocus) => {
        if (open?.element !== element) {
            return;
        }
        open = null;
        menu.release();
        window.removeEventListener("resize", position);
        window.removeEventListener("scroll", position, true);
        element.remove();
        onClose(restoreFocus);
    };

    const position = () => pinPopoverToAnchor(anchor, element, {zIndex: "9100", maxHeight: 520});

    element.addEventListener("click", (event) => {
        const button = event.target instanceof Element ? event.target.closest("button") : null;
        if (!(button instanceof HTMLElement)) {
            return;
        }
        const data = button.dataset;
        if (data.displayAs !== undefined) {
            showAs(/** @type {StyleDisplay["as"]} */ (data.displayAs));
        } else if (data.displayForm !== undefined) {
            change({form: /** @type {StyleDisplay["form"]} */ (data.displayForm)});
            draw();
        } else if (data.displayColor !== undefined) {
            colorBy(data.displayColor === "scale");
        } else if (data.displayOn !== undefined) {
            change({on: data.displayOn === "pill" ? "pill" : "text"});
            draw();
        } else if (data.displayStop !== undefined) {
            const index = Number(data.displayStop);
            stop = stop === index ? null : index;
            draw();
        } else if (data.displayAdd !== undefined && current?.scale) {
            change({scale: [current.scale[0], DEFAULT_SCALE[1], current.scale[1]]});
            draw();
            /** @type {HTMLElement|null} */ (element.querySelector("[data-display-remove]"))?.focus({preventScroll: true});
        } else if (data.displayRemove !== undefined && current?.scale) {
            stop = null;
            change({scale: [current.scale[0], current.scale[2]]});
            draw();
            /** @type {HTMLElement|null} */ (element.querySelector("[data-display-add]"))?.focus({preventScroll: true});
        } else if (data.displaySuggest !== undefined) {
            void suggest();
        } else if (button.classList.contains("color-swatch")) {
            pickColor(String(data.color || ""));
            draw();
        }
    });

    element.addEventListener("input", (event) => {
        const input = event.target instanceof HTMLInputElement ? event.target : null;
        if (input?.dataset.displayEnd !== undefined) {
            status = "";
            typed += 1;
            change({[input.dataset.displayEnd]: input.value});
            refresh();
        } else if (input?.classList.contains("color-hex-input")) {
            const color = normalizeColor(input.value);
            if (isCompleteColor(color)) {
                pickColor(color);
                refresh();
            }
        }
    });

    element.addEventListener("change", (event) => {
        const input = event.target instanceof HTMLInputElement ? event.target : null;
        if (input?.dataset.displayNumber !== undefined) {
            change({number: input.checked});
        }
    });

    open = {element, close};
    draw();
    const menu = openMenu({element, anchor, dismiss: () => close(true), close: () => close(false)});
    window.addEventListener("resize", position);
    window.addEventListener("scroll", position, true);
    /** @type {HTMLElement|null} */ (element.querySelector('[aria-pressed="true"]'))?.focus({preventScroll: true});
}

/** A ramp between two colors of a scale. @param {StyleDisplay} display @param {string} lower @param {string} upper */
function rampHtml(display, lower, upper) {
    const from = paintCssValue(display, lower);
    const to = paintCssValue(display, upper);
    return `<span class="style-display-ramp" style="background:linear-gradient(90deg,${escapeHtml(`${from},color-mix(in ${mixSpace(lower, upper)},${from},${to}),${to}`)})"></span>`;
}

/** A selector that finds a control again after the popover is drawn. @param {HTMLElement} control */
function selectorOf(control) {
    const attribute = [...control.attributes].find((entry) => entry.name.startsWith("data-display-"));
    return attribute ? `[${attribute.name}="${CSS.escape(attribute.value)}"]`
        : control.classList.contains("color-swatch") ? `.color-swatch[data-color="${CSS.escape(String(control.dataset.color))}"]`
            : control.classList.contains("color-hex-input") ? ".color-hex-input" : "";
}

/** Closes the popover, as the builder's close and a row's redraw do. */
export function closeStyleDisplayPicker() {
    open?.close(false);
}
