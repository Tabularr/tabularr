import {describe, expect, it} from "vitest";
import {toggleSwitchHtml} from "app/toggle-switch";

const TRACK = '<span class="switch-track" aria-hidden="true"><span class="switch-thumb"></span></span>';

describe("toggle switch", () => {
    it("draws the default switch as a label around a checkbox with the switch role", () => {
        expect(toggleSwitchHtml({checked: true, attributes: {id: "a"}}))
            .toBe(`<label class="switch"><input type="checkbox" role="switch" id="a" checked>${TRACK}</label>`);
    });

    it("draws the small switch with its caption after the track", () => {
        expect(toggleSwitchHtml({caption: "Times", small: true}))
            .toBe(`<label class="switch switch--sm"><input type="checkbox" role="switch">${TRACK}<span class="switch-label">Times</span></label>`);
    });

    it("writes a bare attribute and the label's own attributes, escaping every value", () => {
        expect(toggleSwitchHtml({attributes: {"data-pop": true, "aria-label": "a \"b\""}, label: {"data-tooltip": "<x>"}}))
            .toBe(`<label class="switch" data-tooltip="&lt;x&gt;"><input type="checkbox" role="switch" data-pop aria-label="a &quot;b&quot;">${TRACK}</label>`);
    });

    it("matches the markup the server draws for a view's switch", () => {
        const input = document.createElement("div");
        input.innerHTML = toggleSwitchHtml({checked: true, small: true});
        const box = /** @type {HTMLInputElement} */ (input.querySelector('label.switch.switch--sm > input[type="checkbox"][role="switch"]'));
        expect(box.checked).toBe(true);
        expect(box.nextElementSibling?.className).toBe("switch-track");
    });
});
