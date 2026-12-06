/**
 * Mirrors: web/assets/js/app/track-preset-template.js
 */
import {afterEach, beforeAll, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import {exampleContext, exampleText, mountTemplate, mountTemplates} from "app/track-preset-template";

const CATALOG = [
    {id: "language_name", label: "Language name", description: "", kinds: ["audio", "text", "video"]},
    {id: "channels", label: "Channels", description: "", kinds: ["audio"]},
    {id: "codec", label: "Codec", description: "", kinds: ["audio", "text", "video"]},
];

function mountPanel(template = "", kind = "audio") {
    document.body.innerHTML = `
        <form id="track-preset-form">
            <div class="tpb-template" data-kind="${kind}" data-catalog='${JSON.stringify(CATALOG)}' data-on-mount="track-preset.mount-template">
                <input type="hidden" id="tpl" name="${kind}[names][template]" value="${template}" data-tpb-template-value>
                <div data-tpb-template-field></div>
                <button type="button" id="channels-btn" data-token="channels" data-action="track-preset.insert-token" data-action-mousedown="track-preset.keep-caret">Channels</button>
                <span data-tpb-template-example></span>
            </div>
        </form>`;
    const panel = /** @type {HTMLElement} */ (document.querySelector(".tpb-template"));
    return {
        panel,
        hidden: /** @type {HTMLInputElement} */ (document.getElementById("tpl")),
        example: /** @type {HTMLElement} */ (document.querySelector("[data-tpb-template-example]")),
    };
}

beforeAll(() => {
    installActionDelegation();
});

afterEach(() => {
    document.body.innerHTML = "";
});

describe("the example line", () => {
    it("renders the template on a sample track of the type", () => {
        expect(exampleText("{language_name} {channels}", "audio")).toBe("Example: \u2068English 5.1\u2069");
        expect(exampleText("{language_name} {codec}", "text")).toBe("Example: \u2068English SRT\u2069");
        expect(exampleText("{codec}", "video")).toBe("Example: \u2068HEVC\u2069");
    });

    it("says when the template gives the track no name, and says nothing for an empty template", () => {
        expect(exampleText("{hdr}", "audio")).toBe("This template gives the example track no name.");
        expect(exampleText("  ", "audio")).toBe("");
    });

    it("uses the result panel's track when it names one", () => {
        document.body.innerHTML = `<div id="tpb-result-body" data-tpb-example='{"audio":{"language_name":"Tagalog","channels":"2.0"}}'></div>`;
        expect(exampleContext("audio").fromFile).toBe(true);
        expect(exampleText("{language_name} {channels}", "audio")).toBe("From this file: \u2068Tagalog 2.0\u2069");
        expect(exampleContext("text").fromFile).toBe(false);

        document.getElementById("tpb-result-body").dataset.tpbExample = "{not json";
        expect(exampleContext("audio").fromFile).toBe(false);
    });
});

describe("the template input", () => {
    it("builds the template input from the hidden field, once", () => {
        const {panel, example} = mountPanel("{language_name} {channels}");
        mountTemplates(document);
        mountTemplate(panel);

        expect(panel.querySelectorAll(".template-input-editor")).toHaveLength(1);
        expect([...panel.querySelectorAll(".template-input-chip")].map((chip) => chip.getAttribute("data-token"))).toEqual(["language_name", "channels"]);
        expect(panel.dataset.onMounted).toBe("1");
        expect(example.textContent).toBe("Example: \u2068English 5.1\u2069");
    });

    it("keeps the hidden field in step, firing input on each edit and change when focus leaves", () => {
        const {panel, hidden, example} = mountPanel("");
        mountTemplate(panel);
        const inputs = vi.fn();
        const changes = vi.fn();
        hidden.addEventListener("input", inputs);
        document.getElementById("track-preset-form").addEventListener("change", changes);

        const editor = /** @type {HTMLElement} */ (panel.querySelector(".template-input-editor"));
        editor.textContent = "{codec} dub";
        editor.dispatchEvent(new Event("input", {bubbles: true}));
        expect(hidden.value).toBe("{codec} dub");
        expect(inputs).toHaveBeenCalledTimes(1);
        expect(example.textContent).toBe("Example: \u2068AC-3 dub\u2069");

        editor.dispatchEvent(new FocusEvent("focusout", {bubbles: true}));
        editor.dispatchEvent(new FocusEvent("focusout", {bubbles: true}));
        expect(changes).toHaveBeenCalledTimes(1);
    });

    it("inserts a token from a button and keeps the caret on the press", () => {
        const {panel, hidden} = mountPanel("{language_name}");
        mountTemplate(panel);
        const button = document.getElementById("channels-btn");

        const down = new MouseEvent("mousedown", {bubbles: true, cancelable: true});
        button.dispatchEvent(down);
        button.click();

        expect(down.defaultPrevented).toBe(true);
        expect(hidden.value).toBe("{language_name}{channels}");
    });
});
