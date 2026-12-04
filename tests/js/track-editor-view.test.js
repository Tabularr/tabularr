/**
 * Edit Tracks draws only the files near the screen. These tests mount a long series and check
 * which files the list draws, what the spacers stand in for, that a file keeps the focus drawn
 * while it is near, and that an edit to a file the list does not draw shows once it is drawn.
 *
 * Mirrors: web/assets/js/app/track-editor-view.js
 */
import {afterEach, beforeEach, describe, expect, it} from "vitest";
import {fileById, writeTitle} from "app/track-editor-model";
import {drawnFileElement, drawnFileElements, drawnRow, renderList, scrollToFile, topFile} from "app/track-editor-view";
import {fileView, mountDialog, trackView} from "./support/edit-tracks-dialog.js";

/** The height the list guesses for a file of three tracks before it has measured one. */
const GUESSED = 96 + 44 * 3;

/** A series of `count` files, each with a video, an audio, and a subtitle track. */
function series(count) {
    return Array.from({length: count}, (_, index) => fileView({id: index + 1, tracks: [
        trackView({id: 0, uid: `v${index + 1}`, type: "video", codec: "HEVC", spec: ["1080p", "HDR10"]}),
        trackView({id: 1, uid: `a${index + 1}`, type: "audio", title: "Japanese"}),
        trackView({id: 2, uid: `s${index + 1}`, type: "text", title: "English"}),
    ]}));
}

/**
 * Mounts the series and gives the scroll host the scroll position jsdom leaves out: the top
 * spacer sits as far above the host's top as the host is scrolled.
 */
function mountSeries(count) {
    document.body.innerHTML = "";
    const root = mountDialog(series(count));
    let scrolled = 0;
    Object.defineProperty(root, "scrollTop", {configurable: true, get: () => scrolled, set: (value) => { scrolled = Math.max(0, value); }});
    const top = /** @type {HTMLElement} */ (root.querySelector(".et-spacer--top"));
    top.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: -scrolled});
    renderList();
    return {root, top, bottom: /** @type {HTMLElement} */ (root.querySelector(".et-spacer--bottom")), scrollTo: (value) => {
        scrolled = value;
        renderList();
    }};
}

const drawnIds = () => drawnFileElements().map((el) => el.dataset.mediaFileId);

beforeEach(() => {
    document.body.innerHTML = "";
});

afterEach(() => {
    document.body.innerHTML = "";
});

describe("the drawn range", () => {
    it("draws the files on the screen and a few around them, and spacers stand in for the rest", () => {
        const {top, bottom} = mountSeries(2000);

        // The screen is 1,200 pixels high while jsdom lays nothing out, and 900 pixels are drawn below it.
        const shown = Math.ceil((1200 + 900) / GUESSED);
        expect(drawnIds()).toEqual(Array.from({length: shown}, (_, index) => String(index + 1)));
        expect(document.querySelectorAll(".et-track")).toHaveLength(shown * 3);
        expect(top.style.height).toBe("0px");
        expect(bottom.style.height).toBe(`${(2000 - shown) * GUESSED}px`);
    });

    it("draws the files in the middle of a long series when it is scrolled there, and lets go of the first ones", () => {
        const {top, scrollTo} = mountSeries(2000);

        scrollTo(1000 * GUESSED);

        const ids = drawnIds().map(Number);
        expect(ids).toContain(1001);
        expect(ids).not.toContain(1);
        expect(ids[0]).toBe(1001 - Math.ceil(900 / GUESSED));
        expect(top.style.height).toBe(`${(ids[0] - 1) * GUESSED}px`);
        expect(topFile()?.id).toBe("1001");
    });

    it("draws the last file at the end of the series", () => {
        const {scrollTo} = mountSeries(2000);

        scrollTo(2000 * GUESSED);

        expect(drawnIds().at(-1)).toBe("2000");
    });

    it("scrolls a file into view by its record", () => {
        mountSeries(2000);

        scrollToFile(fileById("1500"));

        expect(drawnFileElement(fileById("1500"))).not.toBeNull();
        expect(topFile()?.id).toBe("1500");
    });
});

describe("a list with a layout", () => {
    /**
     * The height a drawn file takes here, taller than the list's first guess, and taller again
     * past the middle of the series, as later seasons carry more tracks.
     */
    const realHeight = (el) => (Number(el.dataset.mediaFileId) > 1000 ? 450 : 300);
    /** @type {Array<() => void>} */
    let restore = [];

    /** Gives a property of a prototype a getter for this test alone. */
    function stub(proto, name, get) {
        const before = Object.getOwnPropertyDescriptor(proto, name);
        Object.defineProperty(proto, name, {configurable: true, get});
        restore.push(() => (before ? Object.defineProperty(proto, name, before) : delete proto[name]));
    }

    /** The height an element of the list takes in this stand-in layout. */
    function heightOf(el) {
        if (el.classList.contains("et-spacer")) {
            return parseFloat(el.style.height) || 0;
        }
        if (el.classList.contains("et-file")) {
            return realHeight(el);
        }
        if (el.classList.contains("et-tracks")) {
            return 44 * el.querySelectorAll(".et-track").length;
        }
        return 0;
    }

    /**
     * Lays the list out as a browser would: its children stand one below the other with no gap,
     * a drawn file is as high as realHeight() says, and the scroll host shows 1,000 pixels of them.
     */
    function mountWithLayout(count) {
        restore = [];
        document.body.innerHTML = "";
        const root = mountDialog(series(count));
        let scrolled = 0;
        const max = () => Math.max(0, [...root.children].reduce((sum, child) => sum + heightOf(child), 0) - 1000);
        Object.defineProperty(root, "scrollTop", {configurable: true, get: () => scrolled, set: (value) => { scrolled = Math.min(max(), Math.max(0, value)); }});
        Object.defineProperty(root, "clientHeight", {configurable: true, get: () => 1000});
        Object.defineProperty(root, "scrollHeight", {configurable: true, get: () => max() + 1000});
        stub(HTMLElement.prototype, "offsetHeight", function () { return heightOf(this); });
        stub(HTMLElement.prototype, "offsetTop", function () {
            let top = 0;
            for (let node = this.previousElementSibling; node; node = node.previousElementSibling) {
                top += heightOf(node);
            }
            return this.parentElement === root ? top : 0;
        });
        const top = /** @type {HTMLElement} */ (root.querySelector(".et-spacer--top"));
        top.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: top.offsetTop - scrolled});
        root.getBoundingClientRect = () => /** @type {DOMRect} */ ({top: 0});
        renderList();
        return root;
    }

    afterEach(() => {
        restore.reverse().forEach((undo) => undo());
    });

    it("stays at the end when the files drawn there turn out taller than guessed", () => {
        const root = mountWithLayout(2000);

        root.scrollTop = root.scrollHeight - root.clientHeight;
        renderList();

        expect(root.scrollTop).toBe(root.scrollHeight - root.clientHeight);
        expect(drawnIds().at(-1)).toBe("2000");
    });

    it("learns a file's height once, so drawing the same files again leaves the length alone", () => {
        const root = mountWithLayout(2000);
        // The drawn files here are of both heights, so an average that took them in again and
        // again would move toward theirs with every drawing.
        root.scrollTop = 998 * 300;
        renderList();
        const length = root.scrollHeight;

        renderList();
        renderList();

        expect(root.scrollHeight).toBe(length);
    });
});

describe("a file that holds the focus", () => {
    it("stays drawn while it is near the drawn files, and is let go once it is far", () => {
        const {scrollTo} = mountSeries(2000);
        const title = drawnRow(fileById("1").tracks[1])?.querySelector('[data-field="title"]');
        if (!(title instanceof HTMLInputElement)) {
            throw new Error("The first file is not drawn.");
        }
        title.focus();

        scrollTo(30 * GUESSED);
        expect(drawnIds()).toContain("1");
        expect(document.activeElement).toBe(title);

        scrollTo(200 * GUESSED);
        expect(drawnIds()).not.toContain("1");
    });
});

describe("files the list does not draw", () => {
    it("take an edit in their records and show it once they are drawn", () => {
        const {scrollTo} = mountSeries(2000);
        const track = fileById("1800").tracks[1];
        expect(drawnRow(track)).toBeNull();

        writeTitle(track, "Commentary", "change");
        scrollTo(1799 * GUESSED);

        const title = drawnRow(track)?.querySelector('[data-field="title"]');
        expect(title instanceof HTMLInputElement ? title.value : null).toBe("Commentary");
    });
});

describe("the facts of a row", () => {
    it("draws each fact as a pill that fits its room, with MediaInfo's whole text as its title", () => {
        mountSeries(3);

        const pills = [...(drawnRow(fileById("1").tracks[0])?.querySelectorAll(".et-spec .badge") ?? [])];

        expect(pills.map((pill) => pill.textContent)).toEqual(["1080p", "HDR10"]);
        expect(pills.every((pill) => pill.classList.contains("badge--fit") && pill.classList.contains("badge--mono"))).toBe(true);
        expect(pills.map((pill) => pill.getAttribute("title"))).toEqual(["1080p", "HDR10"]);
    });
});
