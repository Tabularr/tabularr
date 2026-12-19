import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/subtitle-tree", () => ({
    managerRoot: () => document.getElementById("subtitle-manager"),
    showSource: vi.fn(),
    selectedRows: () => Array.from(document.querySelectorAll('.sm-row-track[aria-checked="true"]')),
}));

const {ALERT_STEP_CLASS, WALK_EVENT, followElsewhere, followRead, followWalk, labelCheckedRows, markAlertSteps, walkParams} = await import("../../web/assets/js/app/new-subtitle-walk.js");
const {showSource} = await import("app/subtitle-tree");

/**
 * Edit Subtitles opened by Review, with three subtitle rows, a walk through them, and the
 * Checked label its footer holds.
 *
 * @param {{steps: number[], sources: Record<string, string>, checked: string[]}} walk
 */
function dialog(walk) {
    document.body.innerHTML = `<div id="subtitle-manager">
        ${["a", "b", "c"].map((source) => `<div class="sm-row-track" data-source="${source}"><span data-col="status"><span class="badge">Unclear</span></span></div>`).join("")}
        <div id="new-subtitles-strip" data-walk="${walk.steps.join(" ")}"></div>
        <div hidden data-new-subtitle-walk='${JSON.stringify(walk)}'></div>
        <template data-checked-label><span class="badge badge--success">Checked</span></template>
        <button type="button" data-action="ctx.dismiss"></button>
    </div>`;
}

describe("new-subtitle-walk", () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.mocked(showSource).mockClear();
    });

    afterEach(() => {
        vi.useRealTimers();
        document.body.innerHTML = "";
    });

    it("labels each tree row whose subtitle is checked once, first in its status cell", () => {
        dialog({steps: [1, 3], sources: {1: "a", 2: "b", 3: "c"}, checked: ["b"]});

        labelCheckedRows();
        labelCheckedRows();

        const cell = document.querySelector('[data-source="b"] [data-col="status"]');
        expect(cell?.querySelectorAll("[data-walk-checked]")).toHaveLength(1);
        expect(cell?.firstElementChild?.textContent).toBe("Checked");
        expect(document.querySelector('[data-source="a"] [data-walk-checked]')).toBeNull();
    });

    it("labels the row Checked marked and shows the next subtitle that waits", () => {
        dialog({steps: [1, 2, 3], sources: {1: "a", 2: "b", 3: "c"}, checked: []});

        followWalk(new CustomEvent(WALK_EVENT, {detail: {marked: 1, checked: true, next: 2}}));
        vi.runAllTimers();

        expect(document.querySelector('[data-source="a"] [data-walk-checked]')).not.toBeNull();
        expect(showSource).toHaveBeenCalledWith("b");
    });

    it("leaves the row Ignore marked without the label and moves on", () => {
        dialog({steps: [1, 2], sources: {1: "a", 2: "b"}, checked: []});

        followWalk(new CustomEvent(WALK_EVENT, {detail: {marked: 1, checked: false, next: 2}}));
        vi.runAllTimers();

        expect(document.querySelector("[data-walk-checked]")).toBeNull();
        expect(showSource).toHaveBeenCalledWith("b");
    });

    it("closes the dialog when none is left", () => {
        dialog({steps: [3], sources: {3: "c"}, checked: ["a", "b"]});
        const close = vi.fn();
        document.querySelector('[data-action="ctx.dismiss"]')?.addEventListener("click", close);

        followWalk(new CustomEvent(WALK_EVENT, {detail: {marked: 3, checked: true, next: 0}}));
        vi.runAllTimers();

        expect(close).toHaveBeenCalledOnce();
        expect(showSource).not.toHaveBeenCalled();
    });

    it("sends the walk with a strip drawn again", () => {
        dialog({steps: [4, 7], sources: {}, checked: []});

        expect(walkParams().getAll("walk[]")).toEqual(["4", "7"]);
    });

    it("sends how many selected subtitles the dialog could not show with a strip drawn again", () => {
        dialog({steps: [4, 7], sources: {}, checked: []});
        document.getElementById("new-subtitles-strip")?.setAttribute("data-missing", "2");

        expect(walkParams().get("missing")).toBe("2");
    });

    describe("a change made elsewhere", () => {
        /** @type {ReturnType<typeof vi.fn>} */
        let ajax;

        beforeEach(() => {
            ajax = vi.fn(() => Promise.resolve());
            /** @type {any} */ (window).htmx = {ajax};
        });

        afterEach(() => {
            delete (/** @type {any} */ (window).htmx);
        });

        it("draws the strip again with its walk, so its count follows a check made in another tab", () => {
            dialog({steps: [4, 7], sources: {}, checked: []});
            document.getElementById("new-subtitles-strip")?.setAttribute("data-new-subtitle-id", "4");

            followElsewhere(new CustomEvent("new-subtitles-changed", {detail: {count: 3, checked: [7]}}));
            vi.runAllTimers();

            expect(ajax).toHaveBeenCalledOnce();
            expect(ajax.mock.calls[0][1]).toBe("/partials/new-subtitles/strip/4?walk[]=4&walk[]=7");
            expect(ajax.mock.calls[0][2]).toMatchObject({target: "#new-subtitles-strip", swap: "outerHTML"});
        });

        it("leaves the strip alone for a change of this tab's own strip, which answered with its strip already", () => {
            dialog({steps: [4, 7], sources: {}, checked: []});
            document.getElementById("new-subtitles-strip")?.setAttribute("data-new-subtitle-id", "4");

            followElsewhere(new CustomEvent("new-subtitles-changed", {detail: {checked: [4]}}));
            vi.runAllTimers();

            expect(ajax).not.toHaveBeenCalled();
        });

        it("leaves the strip alone for the hub's copy of this strip's own Checked, which names the count and may arrive before the answer", () => {
            dialog({steps: [4, 7], sources: {}, checked: []});
            const strip = /** @type {HTMLElement} */ (document.getElementById("new-subtitles-strip"));
            strip.setAttribute("data-new-subtitle-id", "4");
            strip.innerHTML = "<button type=\"button\" id=\"checked\">Checked</button>";
            const button = /** @type {HTMLElement} */ (document.getElementById("checked"));
            button.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: true, detail: {requestConfig: {path: "/ui/new-subtitles/check"}}}));

            followElsewhere(new CustomEvent("new-subtitles-changed", {detail: {count: 3, checked: [4], ignored: []}}));
            vi.runAllTimers();
            expect(ajax).not.toHaveBeenCalled();

            button.dispatchEvent(new CustomEvent("htmx:afterRequest", {bubbles: true, detail: {requestConfig: {path: "/ui/new-subtitles/check"}, successful: true}}));
            followElsewhere(new CustomEvent("new-subtitles-changed", {detail: {count: 2, checked: [7], ignored: []}}));
            vi.runAllTimers();
            expect(ajax).toHaveBeenCalledOnce();
        });

        it("draws nothing while no strip is open", () => {
            document.body.innerHTML = "<div id=\"subtitle-manager\"></div>";

            followElsewhere(new CustomEvent("new-subtitles-changed", {detail: {count: 3}}));
            vi.runAllTimers();

            expect(ajax).not.toHaveBeenCalled();
        });

        it("draws the strip again when its row is read again, as when its check against the audio ends", () => {
            dialog({steps: [4, 7], sources: {}, checked: []});
            document.getElementById("new-subtitles-strip")?.setAttribute("data-new-subtitle-id", "4");

            followRead(new CustomEvent("new-subtitles-read", {detail: {rows: [4]}}));
            vi.runAllTimers();

            expect(ajax).toHaveBeenCalledOnce();
            expect(ajax.mock.calls[0][1]).toBe("/partials/new-subtitles/strip/4?walk[]=4&walk[]=7");
        });

        it("draws the strip again when a row of its walk is read again, whose alerts mark the steps in the bar", () => {
            dialog({steps: [4, 7], sources: {}, checked: []});
            document.getElementById("new-subtitles-strip")?.setAttribute("data-new-subtitle-id", "4");

            followRead(new CustomEvent("new-subtitles-read", {detail: {rows: [7]}}));
            vi.runAllTimers();

            expect(ajax).toHaveBeenCalledOnce();
        });

        it("leaves the strip alone when the rows read again are none of its own", () => {
            dialog({steps: [4, 7], sources: {}, checked: []});
            document.getElementById("new-subtitles-strip")?.setAttribute("data-new-subtitle-id", "4");

            followRead(new CustomEvent("new-subtitles-read", {detail: {rows: [9, 12]}}));
            vi.runAllTimers();

            expect(ajax).not.toHaveBeenCalled();
        });

        it("sends one drawing for a burst of changes", () => {
            dialog({steps: [4, 7], sources: {}, checked: []});
            document.getElementById("new-subtitles-strip")?.setAttribute("data-new-subtitle-id", "4");

            followElsewhere(new CustomEvent("new-subtitles-changed", {detail: {count: 3}}));
            followElsewhere(new CustomEvent("new-subtitles-changed", {detail: {count: 2}}));
            vi.runAllTimers();

            expect(ajax).toHaveBeenCalledOnce();
        });
    });
});

describe("the steps that fix the alerts", () => {
    afterEach(() => {
        document.body.innerHTML = "";
    });

    /**
     * Edit Subtitles opened by Review, with the bar's steps, Basic Sync in its More menu, and a
     * strip that names the steps of its alerts.
     *
     * @param {string} steps
     */
    function bar(steps) {
        document.body.innerHTML = `<div id="subtitle-manager">
            <button class="btn sm-action" data-subtitle-action="name" data-tooltip="Select subtitles first">Label</button>
            <button class="btn sm-action" data-subtitle-action="clean" data-tooltip="Select subtitles first">Clean</button>
            <button class="btn sm-action" data-subtitle-action="fix" data-tooltip="Select subtitles first">Fix</button>
            <span class="sm-bar-more"><button class="btn" data-subtitle-more>More</button>
                <span class="menu"><button class="menu-item" data-subtitle-action="sync" data-tooltip="">Basic Sync</button></span></span>
            <div id="new-subtitles-strip" data-alert-steps="${steps}">
                <button type="button" class="btn alert-chip-action alert-chip-action--opens alert-chip-action--info" data-step="fix">Long lines</button>
                <button type="button" class="btn alert-chip-action alert-chip-action--opens alert-chip-action--info" data-step="fix">Text errors</button>
                <button type="button" class="btn alert-chip-action alert-chip-action--opens alert-chip-action--info" data-step="clean">Ads found</button>
            </div>
        </div>`;
    }

    const marked = () => Array.from(document.querySelectorAll(`.${ALERT_STEP_CLASS}`)).map((element) => element.textContent?.trim());

    it("marks every step the strip names, and More when it holds one, with the alerts each answers first in its tooltip", () => {
        bar("clean fix sync");

        markAlertSteps();

        expect(marked()).toEqual(["Clean", "Fix", "More", "Basic Sync"]);
        expect(document.querySelector('[data-subtitle-action="fix"]')?.getAttribute("data-tooltip")).toBe("This step answers the alerts Long lines and Text errors.\nSelect subtitles first");
        expect(document.querySelector('[data-subtitle-action="clean"]')?.getAttribute("data-tooltip")).toBe("This step answers the alert Ads found.\nSelect subtitles first");
        expect(document.querySelector('[data-subtitle-action="sync"]')?.getAttribute("data-tooltip")).toBe("This step answers an alert of this subtitle.");
        expect(document.querySelector('[data-subtitle-action="name"]')?.getAttribute("data-tooltip")).toBe("Select subtitles first");
    });

    it("takes the marks off when the next subtitle's strip names other steps, and marks nothing without a strip", () => {
        bar("clean fix sync");
        markAlertSteps();
        document.getElementById("new-subtitles-strip")?.setAttribute("data-alert-steps", "name");

        markAlertSteps();

        expect(marked()).toEqual(["Label"]);
        expect(document.querySelector('[data-subtitle-action="fix"]')?.getAttribute("data-tooltip")).toBe("Select subtitles first");
        document.getElementById("new-subtitles-strip")?.remove();
        markAlertSteps();
        expect(marked()).toEqual([]);
    });

    /**
     * The bar of a Review of a selection: three subtitles in the tree, the walk through them in the
     * footer, and a strip that previews the first and names the steps of every subtitle that waits.
     *
     * @param {string[]} selected the tree rows that are checked
     */
    function selectionBar(selected) {
        bar("fix");
        const root = /** @type {HTMLElement} */ (document.getElementById("subtitle-manager"));
        root.insertAdjacentHTML("beforeend", ["a", "b", "c"].map((source) => `<div class="sm-row-track" data-source="${source}" aria-checked="${selected.includes(source)}"></div>`).join("")
            + `<div hidden data-new-subtitle-walk='${JSON.stringify({steps: [7, 8, 9], sources: {7: "a", 8: "b", 9: "c"}, checked: []})}'></div>`);
        document.getElementById("new-subtitles-strip")?.setAttribute("data-walk-alerts", JSON.stringify([
            {id: 7, steps: {fix: ["Text errors"]}},
            {id: 8, steps: {clean: ["Ads found"], fix: ["Long lines", "Text errors"], sync: []}},
            {id: 9, steps: {name: ["No language"]}},
        ]));
    }

    it("marks the steps that fix an alert of every selected subtitle, not only of the one the preview shows", () => {
        selectionBar(["a", "b"]);

        markAlertSteps();

        expect(marked()).toEqual(["Clean", "Fix", "More", "Basic Sync"]);
        expect(document.querySelector('[data-subtitle-action="fix"]')?.getAttribute("data-tooltip")).toBe("This step answers the alerts Text errors and Long lines in 2 of the selected subtitles.\nSelect subtitles first");
        expect(document.querySelector('[data-subtitle-action="clean"]')?.getAttribute("data-tooltip")).toBe("This step answers the alert Ads found.\nSelect subtitles first");
        expect(document.querySelector('[data-subtitle-action="sync"]')?.getAttribute("data-tooltip")).toBe("This step answers an alert of the selected subtitle.");
    });

    it("follows the selection when the person changes it", () => {
        selectionBar(["a", "b"]);
        markAlertSteps();
        document.querySelector('.sm-row-track[data-source="b"]')?.setAttribute("aria-checked", "false");
        const rows = Array.from(document.querySelectorAll('.sm-row-track[aria-checked="true"]'));

        document.getElementById("subtitle-manager")?.dispatchEvent(new CustomEvent("subtitles:selection", {detail: {rows, hidden: 0}}));

        expect(marked()).toEqual(["Fix"]);
        expect(document.querySelector('[data-subtitle-action="fix"]')?.getAttribute("data-tooltip")).toBe("This step answers the alert Text errors.\nSelect subtitles first");
    });
});
