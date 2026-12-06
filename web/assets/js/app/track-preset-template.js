/**
 * The Track Names templates of the Tracks Preset Builder: the setting's own and each
 * exception's.
 *
 * It builds Edit Tracks' template input into the field, keeps the hidden template field in
 * step with it, inserts a token from the buttons under it, and shows the template on an
 * example track. The hidden field fires `input` on every edit and `change` when the template
 * input loses focus with a new value, which is when the form posts it.
 *
 * The example track is the result panel's, from `data-tpb-example` on `#tpb-result-body`, a JSON
 * object of token values per track type, and otherwise a sample track of the type.
 */

import {isolate} from "app/core";
import {registerActions} from "app/actions";
import {createTitleTemplateInput} from "app/title-template-input";
import {exampleTokenContext, renderTemplate} from "app/title-template";

/** The tokens only an audio track and only a video track give a value. */
const AUDIO_ONLY = {codec_full: "", channels: "", channel_mode: "", channel_layout: "", bitrate: "", sample_rate: ""};
const VIDEO_ONLY = {resolution: "", hdr: ""};

/** Sample token values per track type, over `exampleTokenContext()`. */
const SAMPLE_OVERRIDES = {
    audio: {...VIDEO_ONLY, properties: ""},
    text: {...AUDIO_ONLY, ...VIDEO_ONLY, bit_depth: "", codec: "SRT", properties: "SDH", source_title: "English SDH"},
    video: {...AUDIO_ONLY, codec: "HEVC", bit_depth: "10-bit", properties: "", source_title: ""},
};

/** @type {WeakMap<HTMLElement, {getValue: () => string, setValue: (template: string) => void, focus: () => void, insertToken: (id: string) => void}>} */
const editors = new WeakMap();

/**
 * The token values the example renders with: the result panel's track of the type when it
 * names one, otherwise a sample.
 * @param {string} kind
 * @returns {{context: Record<string, string>, fromFile: boolean}}
 */
export function exampleContext(kind) {
    const result = document.getElementById("tpb-result-body");
    if (result instanceof HTMLElement && result.dataset.tpbExample) {
        try {
            const byKind = JSON.parse(result.dataset.tpbExample);
            if (byKind && typeof byKind[kind] === "object" && byKind[kind] !== null) {
                return {context: byKind[kind], fromFile: true};
            }
        } catch {
            // A result panel without a usable example falls back to the sample.
        }
    }
    return {context: {...exampleTokenContext(), ...(SAMPLE_OVERRIDES[kind] || {})}, fromFile: false};
}

/**
 * The example line for a template.
 * @param {string} template
 * @param {string} kind
 * @returns {string}
 */
export function exampleText(template, kind) {
    const {context, fromFile} = exampleContext(kind);
    const title = renderTemplate(template, context);
    if (title === "") {
        return template.trim() === "" ? "" : "This template gives the example track no name.";
    }
    return `${fromFile ? "From this file" : "Example"}: ${isolate(title)}`;
}

/** @param {HTMLElement} panel */
function refreshExample(panel) {
    const editor = editors.get(panel);
    const example = panel.querySelector("[data-tpb-template-example]");
    if (editor && example instanceof HTMLElement) {
        example.textContent = exampleText(editor.getValue(), panel.dataset.kind || "");
    }
}

/**
 * Builds the template input into a Track Names template panel, once.
 * @param {HTMLElement} panel the `.tpb-template` element
 */
export function mountTemplate(panel) {
    if (editors.has(panel)) {
        return;
    }
    const field = panel.querySelector("[data-tpb-template-field]");
    const hidden = panel.querySelector("[data-tpb-template-value]");
    if (!(field instanceof HTMLElement) || !(hidden instanceof HTMLInputElement)) {
        return;
    }
    let catalog = [];
    try {
        catalog = JSON.parse(panel.dataset.catalog || "[]");
    } catch {
        catalog = [];
    }
    let posted = hidden.value;
    const editor = createTitleTemplateInput(field, {
        catalog,
        exampleContext: () => exampleContext(panel.dataset.kind || "").context,
        ariaLabel: panel.dataset.label || "Track name template",
        onChange: (value) => {
            hidden.value = value;
            hidden.dispatchEvent(new Event("input", {bubbles: true}));
            refreshExample(panel);
        },
    });
    editor.setValue(hidden.value);
    field.addEventListener("focusout", () => {
        if (hidden.value !== posted) {
            posted = hidden.value;
            hidden.dispatchEvent(new Event("change", {bubbles: true}));
        }
    });
    editors.set(panel, editor);
    panel.dataset.onMounted = "1";
    refreshExample(panel);
}

/**
 * Builds the template input into every Track Names panel under a root, such as a builder
 * that arrived without an htmx swap.
 * @param {ParentNode} root
 */
export function mountTemplates(root) {
    root.querySelectorAll(".tpb-template[data-catalog]").forEach((panel) => mountTemplate(/** @type {HTMLElement} */ (panel)));
}

/** Redraws every example, after the result panel names a new example track. */
export function refreshExamples() {
    document.querySelectorAll(".tpb-template[data-catalog]").forEach((panel) => refreshExample(/** @type {HTMLElement} */ (panel)));
}

registerActions({
    "track-preset.mount-template": (element) => mountTemplate(element),
    // A press on a token button keeps the caret where it is in the template input.
    "track-preset.keep-caret": (_element, event) => event.preventDefault(),
    "track-preset.insert-token": (element) => {
        const panel = element.closest(".tpb-template");
        const editor = panel instanceof HTMLElement ? editors.get(panel) : undefined;
        editor?.insertToken(element.dataset.token || "");
    },
});

document.addEventListener("htmx:afterSettle", (event) => {
    if (event.target instanceof Element && event.target.closest("#tpb-result, #track-preset-builder")) {
        refreshExamples();
    }
});
