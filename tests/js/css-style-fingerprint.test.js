import {describe, expect, it} from "vitest";
import {compareFingerprints, findOverflows, FORMAT_VERSION, startedServer, stateTargetsOf} from "../../tools/css-style-fingerprint-core.mjs";

describe("startedServer", () => {
    /** A server that makes its database only once it answers, as the visual fixture's does. */
    function fixture({answer = true, writable = true} = {}) {
        const said = [];
        let database = false;
        return {
            said,
            run: {
                start: () => {
                    said.push("start");
                    return "server";
                },
                answers: async () => {
                    await Promise.resolve();
                    if (!answer) {
                        throw new Error("no answer");
                    }
                    database = true;
                    said.push("answers");
                },
                then: () => {
                    if (!database || !writable) {
                        throw new Error("no database");
                    }
                    said.push("writes");
                },
                stop: (server) => said.push(`stop ${server}`),
            },
        };
    }

    it("writes to the database only after the server that makes it answers", async () => {
        const {said, run} = fixture();
        await expect(startedServer(run)).resolves.toBe("server");
        expect(said).toEqual(["start", "answers", "writes"]);
    });

    it("stops a server that never answers, and one whose database cannot be written", async () => {
        const silent = fixture({answer: false});
        await expect(startedServer(silent.run)).rejects.toThrow("no answer");
        expect(silent.said).toEqual(["start", "stop server"]);

        const locked = fixture({writable: false});
        await expect(startedServer(locked.run)).rejects.toThrow("no database");
        expect(locked.said).toEqual(["start", "answers", "stop server"]);
    });
});

describe("stateTargetsOf", () => {
    it("picks the compound that takes the state and applies every state in it", () => {
        expect(stateTargetsOf(".btn:hover:not(:disabled, [aria-disabled=\"true\"])")).toEqual([
            {anchor: ".btn:is(*):not(:disabled, [aria-disabled=\"true\"])", relative: null, state: "hover"},
        ]);
    });

    it("stops at the compound that holds the state when a descendant is styled", () => {
        expect(stateTargetsOf(".row:hover .btn, .a > .b:focus-within")).toEqual([
            {anchor: ".row:is(*)", relative: null, state: "hover"},
            {anchor: ".a > .b:is(*)", relative: null, state: "focus-within"},
        ]);
        expect(stateTargetsOf(".switch input[type=\"checkbox\"]:focus-visible + .switch-track")).toEqual([
            {anchor: ".switch input[type=\"checkbox\"]:is(*)", relative: null, state: "focus-visible"},
        ]);
    });

    it("reads a state inside :has() as a relative selector from the anchor", () => {
        expect(stateTargetsOf(".item:has(> input:focus-visible)")).toEqual([
            {anchor: ".item:has(> input:is(*))", relative: "> input:is(*)", state: "focus-visible"},
        ]);
        expect(stateTargetsOf(".chip:has(.clear:is(:hover, :focus-visible)) .label")).toEqual([
            {anchor: ".chip:has(.clear:is(:is(*), :is(*)))", relative: ".clear:is(:is(*), :is(*))", state: "hover"},
            {anchor: ".chip:has(.clear:is(:is(*), :is(*)))", relative: ".clear:is(:is(*), :is(*))", state: "focus-visible"},
        ]);
    });

    it("keeps a negated state matching when the state is forced", () => {
        expect(stateTargetsOf(".row:not(.is-selected, :hover) td")).toEqual([
            {anchor: ".row:not(.is-selected, :not(*))", relative: null, state: "hover"},
        ]);
    });

    it("skips a state on a pseudo-element and one reached through a sibling in :has()", () => {
        expect(stateTargetsOf("::-webkit-scrollbar-thumb:hover")).toEqual([]);
        expect(stateTargetsOf(".a:has(+ .b:hover)")).toEqual([]);
        expect(stateTargetsOf(".y:hover::before")).toEqual([{anchor: ".y:is(*)", relative: null, state: "hover"}]);
    });

    it("ignores state names inside strings and names that only start with one", () => {
        expect(stateTargetsOf("a[title=\"x:hover\"]:active")).toEqual([
            {anchor: "a[title=\"x:hover\"]:is(*)", relative: null, state: "active"},
        ]);
        expect(stateTargetsOf(".a:hovered, .b:focus-ring")).toEqual([]);
    });
});

const PROPERTIES = ["color", "background-color"];

function fingerprint(surface) {
    return {
        version: FORMAT_VERSION,
        properties: PROPERTIES,
        styles: [["black", "white"], ["black", "gray"], ["black", "blue"]],
        surfaces: {"light/1440/page": {classes: {"html:0>body:1>button:0": "btn"}, targets: [], states: {}, ...surface}},
        failed: {},
    };
}

const REST = {"html:0": 0, "html:0>body:1": 0, "html:0>body:1>button:0": 0};
const HOVER = "html:0>body:1>button:0|hover";

describe("compareFingerprints", () => {
    it("matches when both captures record the same state change", () => {
        const surface = {elements: REST, targets: [HOVER], states: {[HOVER]: {"html:0>body:1>button:0": 1}}};
        const result = compareFingerprints(fingerprint(surface), fingerprint(surface), []);

        expect(result).toMatchObject({unexpected: 0, states: 1, incomparable: false});
    });

    it("reports a hover style that changed", () => {
        const before = fingerprint({elements: REST, targets: [HOVER], states: {[HOVER]: {"html:0>body:1>button:0": 1}}});
        const after = fingerprint({elements: REST, targets: [HOVER], states: {[HOVER]: {"html:0>body:1>button:0": 2}}});
        const result = compareFingerprints(before, after, []);

        expect(result.unexpected).toBe(1);
        expect(result.lines[0]).toBe("CHANGED light/1440/page html:0>body:1>button:0 [btn] under "
            + `${HOVER}: background-color: gray -> blue`);
    });

    it("compares a state that stopped changing anything against the rest style", () => {
        const before = fingerprint({elements: REST, targets: [HOVER], states: {[HOVER]: {"html:0>body:1>button:0": 1}}});
        const after = fingerprint({elements: REST, targets: [HOVER], states: {}});

        expect(compareFingerprints(before, after, []).unexpected).toBe(1);
        expect(compareFingerprints(before, after, ["btn"])).toMatchObject({unexpected: 0, expected: 1});
    });

    it("refuses targets that only one capture forced", () => {
        const before = fingerprint({elements: REST, targets: [HOVER]});
        const after = fingerprint({elements: REST, targets: []});
        const result = compareFingerprints(before, after, []);

        expect(result.incomparable).toBe(true);
        expect(result.lines.at(-1)).toContain("--targets-from");
    });

    it("leaves a target whose element is gone to the rest comparison", () => {
        const before = fingerprint({elements: REST, targets: [HOVER], states: {[HOVER]: {"html:0>body:1>button:0": 1}}});
        const after = fingerprint({elements: {"html:0": 0, "html:0>body:1": 0}, targets: []});
        const result = compareFingerprints(before, after, []);

        expect(result).toMatchObject({unexpected: 1, incomparable: false});
        expect(result.lines[0]).toContain("element removed");
    });

    it("refuses fingerprints of another format", () => {
        expect(compareFingerprints({...fingerprint({elements: REST}), version: 1}, fingerprint({elements: REST}), []).incomparable).toBe(true);
    });
});

describe("findOverflows", () => {
    // jsdom lays nothing out and expands no overflow shorthand, so each element is given the
    // box a browser would draw and each clip is written as its longhands.
    function place(element, left, top, width, height) {
        element.getBoundingClientRect = () => ({left, top, right: left + width, bottom: top + height, width, height});

        return element;
    }

    function mount(html) {
        document.body.innerHTML = html;
        for (const element of document.body.querySelectorAll("[data-box]")) {
            const [left, top, width, height] = element.dataset.box.split(",").map(Number);
            place(element, left, top, width, height);
        }
    }

    const probe = (ignore = "") => findOverflows({ignore, tolerance: 1});

    it("reports a box that reaches past the edge its container draws", () => {
        mount(`<div class="card" style="border: 1px solid black" data-box="0,0,300,100">
            <div class="row" data-box="1,1,298,40"><input class="control" style="display: inline-block" data-box="10,5,340,30"></div>
        </div>`);

        expect(probe()).toEqual([{element: "input.control", path: "html:0>body:1>div:0>div:0>input:0", container: "div.card", axis: "x", by: 51}]);
    });

    it("compares with the container's padding box, inside its border", () => {
        mount(`<div style="border: 4px solid black" data-box="0,0,300,100"><div data-box="0,10,300,20"></div></div>`);

        expect(probe()).toEqual([expect.objectContaining({axis: "x", by: 4})]);
    });

    it("reports a box that a clipping ancestor cuts off, and not one inside a scroller", () => {
        mount(`<div style="overflow-x: hidden; overflow-y: hidden" data-box="0,0,200,50"><div class="cut" data-box="0,0,260,20"></div></div>
            <div style="overflow-x: auto" data-box="0,60,200,50"><div class="wide" data-box="0,60,600,20"></div></div>`);

        expect(probe().map((finding) => finding.element)).toEqual(["div.cut"]);
    });

    it("skips inline, positioned, hidden and ignored boxes, and passes a transparent wrapper", () => {
        mount(`<div style="background: white" data-box="0,0,200,100">
            <div data-box="0,0,200,50"><div class="ok" data-box="0,0,200,20"></div></div>
            <span class="inline" data-box="0,0,400,20"></span>
            <div class="abs" style="position: absolute" data-box="0,0,400,20"></div>
            <div class="gone" style="visibility: hidden" data-box="0,0,400,20"></div>
            <div class="menu" data-box="0,0,400,20"></div>
        </div>`);

        expect(probe(".menu")).toEqual([]);
    });

    it("leaves the content of a container that clips on purpose alone", () => {
        mount(`<div class="spec" style="overflow-x: hidden; overflow-y: hidden; background: white" data-box="0,0,100,20">
            <div data-box="0,0,180,20"></div></div>`);

        expect(findOverflows({ignore: "", clipsOnPurpose: ".spec", tolerance: 1})).toEqual([]);
        expect(probe()).toHaveLength(1);
    });

    it("leaves the content of a collapsed region alone", () => {
        mount(`<div style="overflow-x: hidden; overflow-y: hidden" data-box="0,0,200,0"><div data-box="0,0,200,80"></div></div>`);

        expect(probe()).toEqual([]);
    });
});
