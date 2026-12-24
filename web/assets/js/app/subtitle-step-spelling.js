/**
 * The Spelling step of Edit Subtitles: a page to read, where each line of a cue's image stands as plain ink
 * over the same line of its text, so a person sees what Tesseract misread and corrects it where they click.
 *
 * The step shows the list of cues it shares with Edit, `app/subtitle-step-table`, in the subtitle's own order.
 * Each text is its own editor without a box, so the browser sets the caret where the person clicked. What is
 * typed is in the list at once, and one visit to a text is one undo, in this step and in Edit alike. Esc puts
 * the text back as it was when the person came to it, and Ctrl+Enter keeps it.
 *
 * Only the rows near the screen are in the page, which `app/subtitle-step-rows` sees to, and only their
 * images are asked for, which `app/subtitle-cue-images` does. The step corrects nothing by itself, and says
 * nowhere that a subtitle is checked, because only the person can know.
 */
import {registerActions} from "app/actions";
import {calloutHtml} from "app/callout";
import {pushLayer} from "app/escape-layers";
import {requestJson} from "app/json-request";
import {cueDirection} from "app/subtitle-diff";
import {fittingSize, imageLoader, lineScale, pairImages} from "app/subtitle-cue-images";
import {showRow} from "app/subtitle-step-cue-list";
import {afterHold, drawCues, reachRow, settleRows, WHOLE} from "app/subtitle-step-rows";
import {endTyping, listOf, readCueList, readySave, renameKeysOf, requestStepRender, stepAction, stepBack, takeArrival, takeCues, typeInCue, whenRenamed} from "app/subtitle-step-table";

/** The size of the text and of its image, in pixels, the smallest a long line is drawn at, and that of the larger image. */
const SIZE = 16;
const LEAST = 8;
const LARGER = 27;

/** How high a line of a cue is, its image and its text, and how far below its top the letters of the image stand. */
const LINE = 43;
const BASE = 14.4;

/** The widest column of the texts, and what stands beside it: the number, the time, and the space around the text. */
const WIDEST = 640;
const BESIDE = 60 + 90 + 20;

/** The least room the larger image takes. A narrower window shows the pairs alone. */
const LARGER_ROOM = 180;

/** What stands between the texts and the end of the list, and around the larger image. */
const INSET = 20;
const LARGER_INSET = 28;

/**
 * @typedef {import("app/subtitle-step-table").EditedCue} EditedCue
 * @typedef {import("app/subtitle-cue-images").ImageTrack} ImageTrack
 * @typedef {import("app/subtitle-cue-images").ImageLine} ImageLine
 * @typedef {{list: import("app/subtitle-step-table").CueList, track: ImageTrack, source: string, loader: ReturnType<typeof imageLoader>,
 *   shown: EditedCue[], pairs: number[][], rows: WeakMap<EditedCue, {lines: number, own: number}>, current: number,
 *   at: import("app/subtitle-step-rows").Place | null, room: number, side: number,
 *   visit: {box: HTMLElement, text: string} | null, caret: {box: HTMLElement, from: number, to: number} | null}} View `source` names the
 *   images the step was drawn with, `rows` how high each cue is, `current` the cue the person is in, and `visit` the text a
 *   person came to, as it was then
 */

/** @type {Map<string, View>} by the subtitle's key */
const views = new Map();
whenRenamed((renamed) => renameKeysOf(views, renamed));

/** Forgets the place of every subtitle, when step 2 opens. */
export function resetSpelling() {
    views.forEach((view) => view.loader.stop());
    views.clear();
}

/** @param {string} key @returns {number | null} the cue the person is in */
export function currentSpellingCue(key) {
    return views.get(key)?.current ?? null;
}

/** @param {ParentNode} root @returns {string} */
function currentKey(root) {
    const script = root.querySelector("[data-edit-cues]");
    return script instanceof HTMLElement && root.querySelector("[data-spelling-list]") !== null ? String(script.dataset.key || "") : "";
}

/**
 * Draws the Spelling panel: the person's list where the page holds one, else the file's own.
 *
 * @param {HTMLElement} root the modal
 * @param {number} [scrolled] where the list was scrolled before the step was drawn again
 */
export function paintSpelling(root, scrolled = 0) {
    const host = root.querySelector("[data-spelling-list]");
    const read = host instanceof HTMLElement ? readCueList(root) : null;
    if (read === null || !(host instanceof HTMLElement)) {
        return;
    }
    const {key, list} = read;
    const script = /** @type {HTMLElement} */ (root.querySelector("[data-spelling-images]"));
    const source = `${script?.dataset.videoId}:${script?.dataset.track}:${script?.textContent?.length ?? 0}`;
    let view = views.get(key);
    if (!view || view.list !== list || view.source !== source) {
        view?.loader.stop();
        const track = trackOf(script);
        /** @type {View} */
        const made = {
            list, track, source, loader: loaderOf(root, key, Number(script?.dataset.videoId || 0), track), shown: [], pairs: [], rows: new WeakMap(),
            current: view?.current ?? 0, at: view?.at ?? null, room: 0, side: 0, visit: null, caret: null,
        };
        views.set(key, made);
        view = made;
        // Rows of other images are drawn anew.
        host.querySelector(":scope > .sm-pairs-body")?.remove();
    }
    const arrived = takeArrival(key);
    if (arrived !== null) {
        view.current = arrived;
    }
    draw(root, host, key, scrolled);
    if (arrived !== null) {
        const row = reachRow(host, arrived);
        if (row) {
            showRow(host, row, "center");
            settleRows(host);
        }
    }
    watchRoom(root, host);
}

/** @param {HTMLElement | null} script @returns {ImageTrack} */
function trackOf(script) {
    /** @type {[number, number, number, number, ImageLine[]][]} */
    let cues = [];
    try {
        cues = JSON.parse(script?.textContent || "[]");
    } catch {
        cues = [];
    }
    return {
        track: Number(script?.dataset.track ?? -1),
        letter: Number(script?.dataset.letter ?? 0),
        images: cues.map(([start, end, width, height, lines]) => ({start, end, width, height, lines})),
    };
}

/**
 * @param {HTMLElement} root
 * @param {string} key
 * @param {number} videoId
 * @param {ImageTrack} track
 */
function loaderOf(root, key, videoId, track) {
    return imageLoader({
        load: async (numbers) => {
            const query = new URLSearchParams({media_file_id: String(videoId), track: String(track.track), cues: numbers.join(",")});
            const response = await requestJson(`/ui/subtitles/cue-images?${query}`, {cache: "no-store"});
            if (!response.ok) {
                throw new Error(String(response.data?.error?.code ?? "unanswered"));
            }
            return new Map(Object.entries(response.data?.data?.images ?? {}).map(([number, image]) => [Number(number), {url: `data:image/png;base64,${image.png}`, own: image.own === true}]));
        },
        wanted: () => imagesInPage(root, key),
        shown: () => {
            paintNote(root, false);
            rowsIn(root).forEach((row) => paintImages(row, key));
        },
        failed: (error) => {
            if (error instanceof Error && error.message === "images_not_ready") {
                // The copy of the track was cleared away, or the video changed, so the step reads it again.
                requestStepRender();
                return;
            }
            paintNote(root, true);
        },
    });
}

/** @param {ParentNode} root @returns {HTMLElement[]} */
function rowsIn(root) {
    return /** @type {HTMLElement[]} */ (Array.from(root.querySelectorAll("[data-spelling-list] [data-pair]")));
}

/**
 * @param {HTMLElement} root
 * @param {string} key
 * @returns {number[]} the images of the rows in the page, those on the screen first
 */
function imagesInPage(root, key) {
    const view = views.get(key);
    const host = root.querySelector("[data-spelling-list]");
    if (!view || !(host instanceof HTMLElement) || currentKey(root) !== key) {
        return [];
    }
    const seen = host.getBoundingClientRect();
    /** @type {number[]} */
    const [near, rest] = [[], []];
    rowsIn(root).forEach((row) => {
        const box = row.getBoundingClientRect();
        (box.bottom > seen.top && box.top < seen.bottom ? near : rest).push(...view.pairs[Number(row.dataset.pair)] ?? []);
    });
    return [...new Set([...near, ...rest])];
}

/**
 * @param {HTMLElement} root
 * @param {boolean} hasFailed
 */
function paintNote(root, hasFailed) {
    const note = root.querySelector("[data-spelling-note]");
    if (!(note instanceof HTMLElement) || hasFailed === (note.childElementCount > 0)) {
        return;
    }
    note.innerHTML = hasFailed
        ? calloutHtml('<span>Some images could not be loaded.</span> <button type="button" class="btn btn--sm" data-recheck="spelling-images" data-action="subtitles.spelling-images"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Try Again</button>', {tone: "warning", small: true, extra: "sm-note", markup: true, bodyTag: ""})
        : "";
}

// The rows.

/**
 * Draws the list as the person left it. A row whose cue did not change stays, and so does the row the
 * person types in.
 *
 * @param {HTMLElement} root
 * @param {HTMLElement} host
 * @param {string} key
 * @param {number} [scrolled]
 */
function draw(root, host, key, scrolled = 0) {
    const view = /** @type {View} */ (views.get(key));
    const cues = listOf(key);
    const isSameLength = cues.length === view.shown.length;
    view.shown = cues;
    view.pairs = pairImages(cues, view.list.original, view.track.images);
    view.current = Math.max(0, Math.min(view.current, cues.length - 1));
    measureRoom(host, view);
    cues.forEach((cue, index) => view.rows.set(cue, rowSize(view, cue, index)));
    let body = host.querySelector(":scope > .sm-pairs-body");
    if (!(body instanceof HTMLElement)) {
        body = document.createElement("div");
        body.className = "sm-pairs-body";
        body.setAttribute("role", "list");
        host.replaceChildren(body);
    }
    view.at = drawCues(host, /** @type {HTMLElement} */ (body), cues, makerOf(root, key, view, isSameLength), view.at ?? {index: 0, within: scrolled});
    rowsIn(root).forEach((row) => fill(row, view, Number(row.dataset.pair)));
    markCurrent(root, view);
    paintHistory(root, view);
    void view.loader.ask();
}

/**
 * How many lines a cue takes, and how high its images are that are shown whole.
 *
 * @param {View} view
 * @param {EditedCue} cue
 * @param {number} index
 * @returns {{lines: number, own: number}}
 */
function rowSize(view, cue, index) {
    const images = view.pairs[index].map((number) => view.track.images[number]);
    const inked = images.reduce((sum, image) => sum + image.lines.length, 0);
    const own = images.filter((image) => image.lines.length === 0).reduce((sum, image) => sum + ownSize(view, image).height + 4, 0);
    return {lines: Math.max(inked, cue.text.split("\n").length), own: Math.round(own)};
}

/**
 * The size of an image that is shown whole: its letters as high as the text's, and no wider than the column.
 *
 * @param {View} view
 * @param {{width: number, height: number}} image
 */
function ownSize(view, image) {
    const letter = view.track.letter > 0 ? view.track.letter : image.height / 2.6;
    const scale = Math.min((SIZE * 0.698) / letter, view.room / Math.max(1, image.width), 160 / Math.max(1, image.height));
    return {width: image.width * scale, height: image.height * scale};
}

/**
 * @param {HTMLElement} root
 * @param {string} key
 * @param {View} view
 * @param {boolean} isSameLength
 * @returns {import("app/subtitle-step-rows").Maker}
 */
function makerOf(root, key, view, isSameLength) {
    const make = (/** @type {number} */ index) => fill(newRow(), view, index);
    return {
        whole: WHOLE,
        make,
        gap: () => document.createElement("div"),
        text: () => null,
        lines: (cue) => view.rows.get(cue)?.lines ?? 1,
        sort: (cue) => {
            const own = view.rows.get(cue)?.own ?? 0;
            return own > 0 ? `own ${own}` : "";
        },
        keep: (rows) => {
            const kept = [view.current];
            rows.forEach((row, index) => row.contains(document.activeElement) && kept.push(index));
            return kept.flatMap((index) => [index - 1, index, index + 1]);
        },
        match: (indexes, rows) => {
            const byCue = new Map(rows.map((row) => [cueOf.get(row), row]));
            const byIndex = new Map(isSameLength ? rows.map((row) => [Number(row.dataset.pair), row]) : []);
            const used = new Set();
            const take = (/** @type {HTMLElement | undefined} */ row) => {
                if (!row || used.has(row)) {
                    return null;
                }
                used.add(row);
                return row;
            };
            const own = indexes.map((index) => take(byCue.get(view.shown[index])));
            return indexes.map((index, place) => {
                const row = own[place] ?? take(byIndex.get(index));
                return row ? fill(row, view, index) : make(index);
            });
        },
        drawn: () => {
            if (views.get(key) === view) {
                markCurrent(root, view);
                void view.loader.ask();
            }
        },
    };
}

/** @type {WeakMap<HTMLElement, EditedCue>} the cue each row shows */
const cueOf = new WeakMap();
/** @type {WeakMap<HTMLElement, string>} the images and the size each row was drawn with */
const drawnWith = new WeakMap();

/** Whether the browser edits a text without ever putting markup of its own in it. */
const PLAIN = (() => {
    const probe = document.createElement("div");
    try {
        probe.contentEditable = "plaintext-only";
    } catch {
        return false;
    }
    return probe.contentEditable === "plaintext-only";
})();

/** @returns {HTMLElement} */
function newRow() {
    const row = document.createElement("div");
    row.className = "sm-pair";
    row.setAttribute("role", "listitem");
    row.innerHTML = '<span class="sm-pair-n"></span><span class="sm-pair-t"></span><div class="sm-pair-two"><div class="sm-pair-whole"></div><div class="sm-pair-inks" role="img"></div>'
        + '<div class="sm-pair-text" role="textbox" aria-multiline="true" spellcheck="false" autocorrect="off" autocapitalize="off" translate="no"></div></div><div class="sm-pair-side" aria-hidden="true"></div>';
    part(row, "text").setAttribute("contenteditable", PLAIN ? "plaintext-only" : "true");
    return row;
}

/** @param {HTMLElement} row @param {"n" | "t" | "two" | "whole" | "inks" | "text" | "side"} name @returns {HTMLElement} */
function part(row, name) {
    return /** @type {HTMLElement} */ (row.querySelector(`.sm-pair-${name}`));
}

/**
 * Shows a cue on a row, writing only what the row does not show already. The text a person types in is
 * theirs, and is written over only when the list holds another one, as after an undo.
 *
 * @param {HTMLElement} row
 * @param {View} view
 * @param {number} index
 * @returns {HTMLElement}
 */
function fill(row, view, index) {
    const cue = view.shown[index];
    if (!cue) {
        return row;
    }
    if (row.dataset.pair !== String(index)) {
        row.dataset.pair = String(index);
        part(row, "n").textContent = String(index + 1);
        part(row, "text").setAttribute("aria-label", `Text of cue ${index + 1}`);
        part(row, "inks").setAttribute("aria-label", `Image of cue ${index + 1}`);
    }
    const text = part(row, "text");
    if (cueOf.get(row) !== cue) {
        cueOf.set(row, cue);
        part(row, "t").textContent = clock(cue.start);
        if (document.activeElement !== text || readText(text) !== cue.text) {
            // A tag the person typed shows as what it does once they have left the text.
            text.innerHTML = textHtml(cue.text);
        }
    }
    size(row, view, cue.text);
    return row;
}

/**
 * Sizes the text of a row and places the lines of its image over it, both smaller where the longest does not
 * fit the column.
 *
 * @param {HTMLElement} row
 * @param {View} view
 * @param {string} text
 */
function size(row, view, text) {
    const numbers = view.pairs[Number(row.dataset.pair)] ?? [];
    const drawn = `${numbers.join()} ${view.room} ${view.source} ${text}`;
    if (drawnWith.get(row) === drawn) {
        return;
    }
    drawnWith.set(row, drawn);
    const box = part(row, "text");
    box.dir = cueDirection(text);
    const widths = lineWidths(text, SIZE);
    const inked = numbers.flatMap((number) => view.track.images[number].lines.map((line) => ({number, line})));
    const plain = inked.map(({line}, at) => lineScale(line, view.track.letter, SIZE, widths[at] ?? 0).width);
    const em = fittingSize([...widths, ...plain], view.room, SIZE, LEAST);
    box.style.fontSize = em === SIZE ? "" : `${em}px`;
    row.classList.toggle("is-plain", inked.length === 0);
    const lines = Math.max(inked.length, text.split("\n").length);
    box.style.minHeight = inked.length === 0 ? "" : `${lines * LINE}px`;
    const inks = part(row, "inks");
    inks.hidden = inked.length === 0;
    inks.replaceChildren(...inked.map(({number, line}, at) => inkOf(view, number, line, em, (widths[at] ?? 0) * (em / SIZE), at * LINE + BASE)));
    const whole = numbers.filter((number) => view.track.images[number].lines.length === 0);
    part(row, "whole").hidden = whole.length === 0;
    part(row, "whole").replaceChildren(...whole.map((number) => {
        const {width, height} = ownSize(view, view.track.images[number]);
        const image = document.createElement("div");
        image.className = "sm-pair-own";
        image.dataset.image = String(number);
        image.setAttribute("role", "img");
        image.setAttribute("aria-label", `Image of cue ${Number(row.dataset.pair) + 1}`);
        Object.assign(image.style, {width: `${width.toFixed(1)}px`, height: `${height.toFixed(1)}px`});
        return image;
    }));
    paintImagesOf(row, view);
}

/**
 * One line of an image, drawn so its letters stand at `base` pixels from the top.
 *
 * @param {View} view
 * @param {number} number
 * @param {ImageLine} line
 * @param {number} em
 * @param {number} textWidth
 * @param {number} base
 * @returns {HTMLElement}
 */
function inkOf(view, number, line, em, textWidth, base) {
    const {across, down} = lineScale(line, view.track.letter, em, textWidth);
    const [top, bottom, left, right, foot] = line;
    const {width, height} = view.track.images[number];
    const ink = document.createElement("div");
    ink.className = "sm-pair-ink";
    ink.dataset.image = String(number);
    const px = (/** @type {number} */ value) => `${value.toFixed(2)}px`;
    // One pixel of the track around the line, or its smooth edge would be cut off.
    Object.assign(ink.style, {
        top: px(base - (foot - top + 1) * down), width: px((right - left + 2) * across), height: px((bottom - top + 2) * down), left: px(-across),
        maskSize: `${px(width * across)} ${px(height * down)}`, maskPosition: `${px((1 - left) * across)} ${px((1 - top) * down)}`,
    });
    return ink;
}

/** @param {HTMLElement} row @param {string} key */
function paintImages(row, key) {
    const view = views.get(key);
    if (view) {
        paintImagesOf(row, view);
    }
}

/**
 * Puts the images that have come into a row, each as a mask the text's color shows through, or as it is.
 *
 * @param {HTMLElement} row
 * @param {View} view
 */
function paintImagesOf(row, view) {
    row.querySelectorAll("[data-image]:not([data-came])").forEach((node) => {
        const place = /** @type {HTMLElement} */ (node);
        const image = view.loader.get(Number(place.dataset.image));
        if (image === undefined) {
            return;
        }
        place.dataset.came = "";
        if (image === null) {
            return;
        }
        if (place.classList.contains("sm-pair-own")) {
            place.style.backgroundImage = `url(${image.url})`;
        } else {
            place.style.maskImage = `url(${image.url})`;
            place.classList.add("is-inked");
        }
    });
}

/**
 * Marks the cue the person is in, and shows its image larger beside it.
 *
 * @param {HTMLElement} root
 * @param {View} view
 */
function markCurrent(root, view) {
    rowsIn(root).forEach((row) => {
        const isCurrent = Number(row.dataset.pair) === view.current;
        row.classList.toggle("is-current", isCurrent);
        const side = part(row, "side");
        const numbers = view.pairs[view.current] ?? [];
        const drawn = isCurrent ? `${numbers.join()} ${view.side} ${view.source}` : "";
        if ((side.dataset.shows ?? "") === drawn) {
            return;
        }
        side.dataset.shows = drawn;
        side.replaceChildren();
        const inked = numbers.flatMap((number) => view.track.images[number].lines.map((line) => ({number, line})));
        if (!isCurrent || view.side < LARGER_ROOM || inked.length === 0) {
            return;
        }
        const em = fittingSize(inked.map(({line}) => lineScale(line, view.track.letter, LARGER).width), view.side, LARGER, LEAST);
        const large = document.createElement("div");
        large.className = "sm-pair-large";
        large.style.height = `${(inked.length * em * 1.3).toFixed(1)}px`;
        large.append(...inked.map(({number, line}, at) => inkOf(view, number, line, em, 0, (at * 1.3 + 0.9) * em)));
        side.append(large);
        paintImagesOf(row, view);
    });
}

/** @param {HTMLElement} root @param {View} view */
function paintHistory(root, view) {
    for (const [action, list] of [["undo", view.list.undo], ["redo", view.list.redo]]) {
        const button = root.querySelector(`[data-action="subtitles.spelling-${action}"]`);
        if (button instanceof HTMLButtonElement) {
            button.disabled = list.length === 0;
        }
    }
}

// The room of the column.

/** @param {HTMLElement} host @param {View} view */
function measureRoom(host, view) {
    const width = host.clientWidth > 0 ? host.clientWidth : BESIDE + WIDEST;
    // The larger image has its room only where the pairs keep enough of their own.
    const beside = width - BESIDE - INSET - LARGER_ROOM - LARGER_INSET;
    view.room = Math.max(120, Math.min(WIDEST, beside >= 300 ? beside : width - BESIDE - INSET));
    view.side = Math.max(0, Math.floor(width - BESIDE - INSET - view.room - LARGER_INSET));
    host.style.setProperty("--sm-pair-room", `${view.room + 20}px`);
}

/** @type {WeakSet<HTMLElement>} */
const watched = new WeakSet();

/** Sizes the pairs again when the window or the list on the left changes the room of the column. @param {HTMLElement} root @param {HTMLElement} host */
function watchRoom(root, host) {
    if (watched.has(host) || typeof ResizeObserver === "undefined") {
        return;
    }
    watched.add(host);
    let width = host.clientWidth;
    new ResizeObserver(() => {
        const key = currentKey(root);
        if (host.clientWidth !== width && host.isConnected && views.has(key)) {
            width = host.clientWidth;
            draw(root, host, key);
        }
    }).observe(host);
}

/** @type {CanvasRenderingContext2D | null | undefined} */
let ruler;
let family = "";

/**
 * How wide each line of a text is at this size, its italics as italics.
 *
 * @param {string} text
 * @param {number} em
 * @returns {number[]}
 */
function lineWidths(text, em) {
    ruler ??= document.createElement("canvas").getContext("2d");
    if (!ruler) {
        return text.split("\n").map(() => 0);
    }
    family ||= getComputedStyle(document.body).fontFamily || "sans-serif";
    const widths = [0];
    for (const {letters, isItalic} of pieces(text)) {
        ruler.font = `${isItalic ? "italic " : ""}${em}px ${family}`;
        letters.split("\n").forEach((line, at) => {
            if (at > 0) {
                widths.push(0);
            }
            widths[widths.length - 1] += /** @type {CanvasRenderingContext2D} */ (ruler).measureText(line).width;
        });
    }
    return widths;
}

// The text of a cue as the page shows it.

/** @param {string} text @returns {{letters: string, isItalic: boolean}[]} */
function pieces(text) {
    return text.split(/(<i>(?:(?!<\/?i>)[\s\S])*<\/i>)/).filter((piece) => piece !== "")
        .map((piece) => piece.startsWith("<i>") && piece.endsWith("</i>") ? {letters: piece.slice(3, -4), isItalic: true} : {letters: piece, isItalic: false});
}

/**
 * The text of a cue as elements: its italics as italics, and any other tag as the letters it is written with.
 *
 * @param {string} text
 * @returns {string}
 */
export function textHtml(text) {
    const escaped = (/** @type {string} */ letters) => letters.replace(/&/g, "&amp;").replace(/</g, "&lt;");
    return pieces(text).map(({letters, isItalic}) => isItalic ? `<i>${escaped(letters)}</i>` : escaped(letters)).join("");
}

/**
 * The text a person left in the element {@link textHtml} filled.
 *
 * @param {HTMLElement} box
 * @returns {string}
 */
export function readText(box) {
    let text = "";
    const walk = (/** @type {Node} */ node) => {
        node.childNodes.forEach((child) => {
            if (child instanceof Text) {
                text += child.data;
            } else if (child instanceof HTMLBRElement) {
                text += "\n";
            } else if (child instanceof HTMLElement && child.localName === "i") {
                if (child.textContent !== "") {
                    text += "<i>";
                    walk(child);
                    text += "</i>";
                }
            } else {
                walk(child);
            }
        });
    };
    walk(box);
    // The browser keeps an empty last line open with one more line break.
    return text.replace(/\r/g, "").replace(/\n$/, "");
}

/** @param {number} ms @returns {string} such as 1:02.5, or 1:21:08.3 past the first hour */
function clock(ms) {
    const tenths = Math.floor(Math.max(0, ms) / 100);
    const [hours, minutes] = [Math.floor(tenths / 36000), Math.floor(tenths / 600) % 60];
    const seconds = ((tenths % 600) / 10).toFixed(1).padStart(4, "0");
    return hours > 0 ? `${hours}:${String(minutes).padStart(2, "0")}:${seconds}` : `${minutes}:${seconds}`;
}

// The caret.

/**
 * @param {HTMLElement} box
 * @returns {{box: HTMLElement, from: number, to: number} | null} where the caret stands, in letters from the start
 */
function caretIn(box) {
    const selection = document.getSelection();
    if (!selection || selection.rangeCount === 0 || !box.contains(selection.anchorNode) || !box.contains(selection.focusNode)) {
        return null;
    }
    const until = (/** @type {Node} */ node, /** @type {number} */ offset) => {
        const range = document.createRange();
        range.setStart(box, 0);
        range.setEnd(node, offset);
        const part = document.createElement("div");
        part.append(range.cloneContents());
        return (part.textContent?.length ?? 0) + part.querySelectorAll("br").length;
    };
    const range = selection.getRangeAt(0);
    return {box, from: until(range.startContainer, range.startOffset), to: until(range.endContainer, range.endOffset)};
}

/** @param {{box: HTMLElement, from: number, to: number}} caret */
function putCaret({box, from, to}) {
    const point = (/** @type {number} */ at) => {
        const walker = document.createTreeWalker(box, NodeFilter.SHOW_TEXT);
        let left = at;
        /** @type {[Node, number]} */
        let last = [box, box.childNodes.length];
        for (let node = walker.nextNode(); node; node = walker.nextNode()) {
            const {length} = /** @type {Text} */ (node);
            if (left <= length) {
                return /** @type {[Node, number]} */ ([node, left]);
            }
            left -= length;
            last = [node, length];
        }
        return last;
    };
    document.getSelection()?.setBaseAndExtent(...point(from), ...point(to));
}

// What a person does.

/**
 * @param {EventTarget | null} target
 * @returns {{root: HTMLElement, host: HTMLElement, key: string, view: View, row: HTMLElement, box: HTMLElement | null} | null}
 */
function rowEvent(target) {
    const row = target instanceof Element ? target.closest("#subtitle-manager [data-spelling-list] [data-pair]") : null;
    const root = row?.closest("#subtitle-manager");
    const host = row?.closest("[data-spelling-list]");
    if (!(row instanceof HTMLElement) || !(root instanceof HTMLElement) || !(host instanceof HTMLElement)) {
        return null;
    }
    const key = currentKey(root);
    const view = views.get(key);
    const box = /** @type {Element} */ (target).closest(".sm-pair-text");
    return view ? {root, host, key, view, row, box: box instanceof HTMLElement ? box : null} : null;
}

/** @param {HTMLElement} root @param {View} view @param {number} index */
function goTo(root, view, index) {
    if (view.current !== index) {
        view.current = index;
        markCurrent(root, view);
    }
}

/**
 * Ends the visit to a text as one change, and draws the list with it.
 *
 * @param {HTMLElement} root
 */
export function finishSpelling(root) {
    const key = currentKey(root);
    const view = views.get(key);
    const host = root.querySelector("[data-spelling-list]");
    if (view && host instanceof HTMLElement && endTyping(key) !== null) {
        draw(root, host, key);
    }
}

/** @param {HTMLElement} root @param {{turned: boolean, isOwn: boolean} | null} taken */
function tellSave(root, taken) {
    if (taken?.turned) {
        readySave(root, taken.isOwn);
        requestStepRender();
    }
}

/**
 * Undoes or redoes the last whole change, whichever of the two steps made it, and goes to its cue.
 *
 * @param {HTMLElement} root
 * @param {boolean} redo
 */
function step(root, redo) {
    finishSpelling(root);
    const key = currentKey(root);
    const view = views.get(key);
    const host = root.querySelector("[data-spelling-list]");
    const before = listOf(key);
    const back = view ? stepBack(key, redo) : null;
    if (!view || !back || !(host instanceof HTMLElement)) {
        return;
    }
    const changed = back.findIndex((cue, index) => cue !== before[index] && (cue.text !== before[index]?.text || cue.start !== before[index]?.start || cue.end !== before[index]?.end));
    const taken = takeCues(key, back, false);
    view.current = Math.min(changed < 0 ? view.current : changed, back.length - 1);
    draw(root, host, key);
    const row = reachRow(host, view.current);
    if (row) {
        showRow(host, row, "nearest");
        settleRows(host);
    }
    tellSave(root, taken);
}

registerActions({
    "subtitles.spelling-undo": (element) => withRoot(element, (root) => step(root, false)),
    "subtitles.spelling-redo": (element) => withRoot(element, (root) => step(root, true)),
    "subtitles.spelling-images": (element) => {
        const root = element.closest("#subtitle-manager");
        return root instanceof HTMLElement ? views.get(currentKey(root))?.loader.ask() : undefined;
    },
});

/** @param {Element} element @param {(root: HTMLElement) => void} run */
function withRoot(element, run) {
    const root = element.closest("#subtitle-manager");
    if (root instanceof HTMLElement) {
        run(root);
    }
}

/** @type {{release: () => void} | null} the text the person is in is the first thing Escape leaves */
let layer = null;

document.addEventListener("focusin", (event) => {
    const found = rowEvent(event.target);
    if (!found?.box) {
        return;
    }
    const {root, host, view, row, box} = found;
    if (view.caret?.box === box) {
        // Step 2 was drawn again around the text, which took the caret with it.
        putCaret(view.caret);
    }
    if (view.visit?.box !== box) {
        view.visit = {box, text: readText(box)};
    }
    goTo(root, view, Number(row.dataset.pair));
    settleRows(host, true);
    layer?.release();
    layer = pushLayer({element: box, dismiss: () => leave(box, true)});
});

document.addEventListener("focusout", (event) => {
    const found = rowEvent(event.target);
    if (!found?.box) {
        return;
    }
    const {root, view, box} = found;
    layer?.release();
    layer = null;
    // Drawing step 2 again takes the focus from the text and gives it back at once, which ends no visit.
    setTimeout(() => {
        if (document.activeElement === box) {
            return;
        }
        if (view.visit?.box === box) {
            view.visit = null;
        }
        if (view.caret?.box === box) {
            view.caret = null;
        }
        if (view.list.typing?.box === box) {
            // A press that goes on is let go of first, or the rows would move from under the mouse.
            afterHold(() => view.list.typing?.box === box && finishSpelling(root));
        }
    }, 0);
});

/**
 * Leaves a text, with what was typed or as it was when the person came to it.
 *
 * @param {HTMLElement} box
 * @param {boolean} putBack
 */
function leave(box, putBack) {
    const found = rowEvent(box);
    if (!found) {
        return;
    }
    const {root, key, view, row} = found;
    const visit = view.visit;
    if (putBack && visit?.box === box && readText(box) !== visit.text) {
        box.innerHTML = textHtml(visit.text);
        tellSave(root, typeInCue(key, box, Number(row.dataset.pair), visit.text));
    }
    view.visit = null;
    view.caret = null;
    finishSpelling(root);
    paintHistory(root, view);
    if (!root.hasAttribute("tabindex")) {
        root.setAttribute("tabindex", "-1");
    }
    root.focus({preventScroll: true});
}

document.addEventListener("selectionchange", () => {
    const box = document.activeElement;
    const found = box instanceof HTMLElement && box.classList.contains("sm-pair-text") ? rowEvent(box) : null;
    if (found?.box) {
        found.view.caret = caretIn(found.box) ?? found.view.caret;
    }
});

document.addEventListener("input", (event) => {
    const found = rowEvent(event.target);
    if (!found?.box) {
        return;
    }
    const {root, key, view, row, box} = found;
    if (view.list.typing && view.list.typing.box !== box) {
        endTyping(key);
    }
    const text = readText(box);
    const taken = typeInCue(key, box, Number(row.dataset.pair), text);
    size(row, view, text);
    view.caret = caretIn(box);
    paintHistory(root, view);
    tellSave(root, taken);
});

// A click beside a text goes to its cue, which shows its image larger, and sets no caret.
document.addEventListener("click", (event) => {
    const found = rowEvent(event.target);
    if (found && !found.box) {
        goTo(found.root, found.view, Number(found.row.dataset.pair));
    }
});

// A browser that cannot edit a text as plain letters pastes what looks like the page it came from.
document.addEventListener("paste", (event) => {
    if (!PLAIN && rowEvent(event.target)?.box) {
        event.preventDefault();
        document.execCommand("insertText", false, event.clipboardData?.getData("text/plain") ?? "");
    }
});

document.addEventListener("keydown", (event) => {
    const root = document.getElementById("subtitle-manager");
    if (!root || stepAction() !== "spelling" || !(event.target instanceof HTMLElement) || event.isComposing) {
        return;
    }
    const found = rowEvent(event.target);
    const isCommand = (event.ctrlKey || event.metaKey) && !event.altKey;
    if (found?.box && event.key === "Enter") {
        if (isCommand) {
            event.preventDefault();
            leave(found.box, false);
        } else if (!PLAIN) {
            event.preventDefault();
            document.execCommand("insertLineBreak");
        }
        return;
    }
    const key = event.key.toLowerCase();
    if (!isCommand || (key !== "z" && key !== "y") || (!found?.box && (!root.contains(event.target) && event.target !== document.body || event.target.matches("input, textarea")))) {
        return;
    }
    const redo = key === "y" || event.shiftKey;
    if (found?.box && found.view.list.typing?.box === found.box && (redo || readText(found.box) !== found.view.visit?.text)) {
        // While a person types, the keys undo what they typed, letter by letter, as in any text.
        return;
    }
    event.preventDefault();
    step(root, redo);
});
