/**
 * The edits whose file changed while the dialog was open leave the step and stay on the page to copy.
 *
 * Mirrors: web/assets/js/app/subtitle-step-lost.js
 */

import {beforeEach, describe, expect, it} from "vitest";
import {paintLostEdits, setLostEditsAside} from "app/subtitle-step-lost";
import {installActionDelegation} from "app/actions";
import {applySources, beginStep, cuesOf, hasUnsavedEdits, setCues, setEdit, setFingerprint} from "app/subtitle-step-table";

const KEY = "external:9:/tv/Show/E01.en.srt";
const REASON = "E01.en.srt changed after you edited it, so Tabularr does not save your edits to it.";

function drawn(lost = [{key: KEY, reason: REASON}]) {
    document.body.innerHTML = `<div data-step-slot="body"><div data-step-lost hidden>${lost.length === 0 ? "" : `<script type="application/json" data-lost-edits>${JSON.stringify(lost)}</script>`}</div></div>`;
    return document.body;
}

describe("edits whose file changed under them", () => {
    beforeEach(() => {
        installActionDelegation();
        beginStep("edit", [KEY]);
        setFingerprint(KEY, {size: 5, mtime: 6, text: "a".repeat(32)});
    });

    it("leave the step, so no Apply saves them, and stay above it to copy until they are discarded", () => {
        setCues(KEY, [{start: 0, end: 1000, text: "Mine", from: "0:a"}]);
        const root = drawn();
        setLostEditsAside(root, () => "0:00:00.000 --> 0:00:01.000\nMine");
        paintLostEdits(root);

        expect(cuesOf(KEY)).toBeNull();
        expect(applySources()).toEqual([{key: KEY}]);
        expect(root.querySelector("[data-step-lost]").hidden).toBe(false);
        expect(root.querySelector(".callout").textContent).toContain(REASON);
        expect(root.querySelector("textarea").value).toBe("0:00:00.000 --> 0:00:01.000\nMine");
        expect(root.querySelector('[data-action="clipboard.copy"]').dataset.copyText).toContain("Mine");
        expect(hasUnsavedEdits()).toBe(true);

        // A later answer names them no more, and they stay.
        const again = drawn([]);
        setLostEditsAside(again, null);
        paintLostEdits(again);
        expect(again.querySelector("textarea").value).toContain("Mine");

        again.querySelector('[data-action="subtitles.discard-lost"]').click();
        expect(again.querySelector("[data-step-lost]").hidden).toBe(true);
        expect(hasUnsavedEdits()).toBe(false);
    });

    it("tell the text written with the pencil under the time of each cue", () => {
        setEdit(KEY, `63500:${"b".repeat(64)}`, "Second");
        setEdit(KEY, `1500:${"c".repeat(64)}`, "First");
        const root = drawn();
        setLostEditsAside(root, null);
        paintLostEdits(root);

        const text = root.querySelector("textarea").value;
        expect(text.indexOf("First")).toBeGreaterThan(0);
        expect(text.indexOf("First")).toBeLessThan(text.indexOf("Second"));
    });
});
