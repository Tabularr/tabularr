/**
 * Step 2's Basic Sync panel: the offset with its step size and nudges, the speed, and the
 * cue list and video retimed in the browser while a value changes.
 *
 * Each cue row carries its source times, and the panel holds the source text. A value change
 * retimes both at once with the rule `SubtitleSyncChange::cueTimes()` states, then sets the
 * options and asks for step 2 again once the change ends, so the cue list becomes the one the
 * task's engine drew. The video shows that drawn text while the values match it. The step
 * size holds across the redraws of one step 2.
 *
 * When the server compared the subtitle's timing with a track inside its video and is
 * sure, the panel's note carries the offset and speed it found, and the first panel of a step
 * that holds no change yet takes them, once. A change the person makes first, or one the step
 * opened with, is left as it is, and a comparison still waiting for an extraction keeps the
 * offer open until its answer arrives.
 */

import {countText, formatCount} from "app/count-formatter";
import {registerActions} from "app/actions";
import {hasOpenMenu} from "app/menu-controller";
import {clearResults} from "app/subtitle-diff";
import {stepPlayer, useSubtitles} from "app/subtitle-step-player";
import {paintListRows, rowsOf} from "app/subtitle-step-rows";
import {requestStepRender, setOption} from "app/subtitle-step-table";

export const OFFSET = "offset_ms";
export const SPEED = "speed";
export const FACTOR = "speed_factor";

/** The task's defaults, which travel as no value so a preset that sets none still matches. */
const DEFAULTS = {[OFFSET]: 0, [SPEED]: "none", [FACTOR]: 1};

const NTSC_FILM = 24000 / 1001;

/** The factor of each speed, as `SubtitleSpeed::factor()`. */
const SPEED_FACTORS = /** @type {Record<string, number>} */ ({
    "none": 1,
    "23.976_25": NTSC_FILM / 25,
    "25_23.976": 25 / NTSC_FILM,
    "23.976_24": NTSC_FILM / 24,
    "24_23.976": 24 / NTSC_FILM,
    "24_25": 24 / 25,
    "25_24": 25 / 24,
});

const MAX_OFFSET_MS = 36_000_000;
const MIN_FACTOR = 0.5;
const MAX_FACTOR = 2;

/** How long a change waits for the next one before the panel is drawn again, in milliseconds. */
const SETTLE_MS = 400;

/** A cue time, as `CueTime::PATTERN`. */
export const TIME = String.raw`(?:\d{1,4}:)?\d{1,2}:\d{1,2}[,.]\d{1,3}`;
const TIMING_LINE = new RegExp(String.raw`^([^\d\n]*?)(${TIME})([ \t]*-->[ \t]*)(${TIME})`, "gm");
/** Two times joined by a tilde on a line of their own, which `CueTime::TIMES` reads as a timing line. */
const TILDE_TIMING_LINE = new RegExp(String.raw`^()(${TIME})([ \t]*~[ \t]*)(${TIME})(?=[ \t]*\r?$)`, "gm");
const ASS_EVENT = /^(\s*(?:dialogue|comment)\s*:[^,\n]*,)(\s*\d+:\d{1,2}:\d{1,2}[.:]\d{1,3}\s*),(\s*\d+:\d{1,2}:\d{1,2}[.:]\d{1,3}\s*)([^\n]*)/gim;
const ASS_TIMED_TAG = /\\(?:(k[fot]?)(\s*)(\d+(?:\.\d+)?)|(t|move|fade?)\(([^()\\}]*))/gi;

/**
 * @typedef {{offset: number, speed: string, factor: number, problem: string}} SyncChange
 */

let stepMs = 100;
let settleTimer = 0;

/** Whether this step 2 may still take the change its timing comparison found. */
let suggestionOpen = true;

/** Steps by 100 ms again, for a new step 2, which may take the change its comparison finds. */
export function resetSync() {
    stepMs = 100;
    suggestionOpen = true;
    window.clearTimeout(settleTimer);
}

/**
 * The change these values describe, with why it is not one, as `SubtitleSyncChange::fromValues()`.
 *
 * @param {number} offset
 * @param {string} speed
 * @param {number} custom
 * @returns {SyncChange}
 */
export function changeOf(offset, speed, custom) {
    const factor = speed === "custom" ? custom : (SPEED_FACTORS[speed] ?? NaN);
    let problem = "";
    if (!Number.isFinite(offset) || Math.abs(offset) > MAX_OFFSET_MS) {
        problem = "The offset is more than ten hours.";
    } else if (!Number.isFinite(factor)) {
        problem = speed in SPEED_FACTORS || speed === "custom" ? "The custom speed factor is outside 0.5 to 2." : "The speed is not one Basic Sync knows.";
    } else if (factor < MIN_FACTOR || factor > MAX_FACTOR) {
        problem = "The custom speed factor is outside 0.5 to 2.";
    }
    return {offset: Math.trunc(offset), speed, factor: problem === "" ? factor : 1, problem};
}

/**
 * A cue's start and end after the change, or null when the change removes it. A cue that
 * already ends at zero stays there.
 *
 * @param {number} startMs
 * @param {number} endMs
 * @param {SyncChange} change
 * @param {boolean} hundredths whether the times round to 10 ms, as ASS writes them
 * @returns {[number, number] | null}
 */
export function cueTimes(startMs, endMs, change, hundredths) {
    let start = Math.round(startMs * change.factor) + change.offset;
    let end = Math.round(endMs * change.factor) + change.offset;
    if (hundredths) {
        start = Math.round(start / 10) * 10;
        end = Math.round(end / 10) * 10;
    }
    if (end <= 0) {
        return endMs <= 0 ? [0, 0] : null;
    }
    return [Math.max(0, start), end];
}

/**
 * A time as SRT writes it, as `SubtitlePreviewPresenter::cueTime()`.
 *
 * @param {number} ms
 * @returns {string}
 */
export function cueTime(ms) {
    const value = Math.max(0, Math.round(ms));
    const pad = (/** @type {number} */ number, /** @type {number} */ width) => String(number).padStart(width, "0");
    return `${pad(Math.floor(value / 3_600_000), 2)}:${pad(Math.floor(value / 60_000) % 60, 2)}:${pad(Math.floor(value / 1000) % 60, 2)},${pad(value % 1000, 3)}`;
}

/**
 * The text with every cue retimed, for the video. A removed cue keeps its place at zero,
 * where no player shows it.
 *
 * @param {string} text
 * @param {"ass" | "text"} kind
 * @param {SyncChange} change
 * @returns {string}
 */
export function retimeText(text, kind, change) {
    if (kind === "ass") {
        return text.replace(ASS_EVENT, (_, lead, start, end, rest) => {
            const times = cueTimes(readTime(start), readTime(end), change, true) ?? [0, 0];
            return `${lead}${assTime(times[0])},${assTime(times[1])}${times[1] > 0 ? scaleOverrides(rest, change.factor) : rest}`;
        });
    }
    const retimeLine = (_, lead, start, arrow, end) => {
        const times = cueTimes(readTime(start), readTime(end), change, false) ?? [0, 0];
        const separator = String(start).includes(",") ? "," : ".";
        return `${lead}${cueTime(times[0]).replace(",", separator)}${arrow}${cueTime(times[1]).replace(",", separator)}`;
    };
    return text.replace(TIMING_LINE, retimeLine).replace(TILDE_TIMING_LINE, retimeLine);
}

/**
 * An ASS event's text with the lengths in its override blocks scaled, as
 * `SubtitleRetimer::scaleOverrides()`.
 *
 * @param {string} text
 * @param {number} factor
 * @returns {string}
 */
function scaleOverrides(text, factor) {
    if (Math.abs(factor - 1) < 1e-9) {
        return text;
    }
    let sung = 0;
    return text.replace(/\{[^}]*\}/g, (block) => block.replace(ASS_TIMED_TAG, (tag, karaoke, space, length, call, args) => {
        if (call !== undefined) {
            return `\\${call}(${scaleArguments(call.toLowerCase(), args, factor)}`;
        }
        const value = Number(length);
        if (karaoke.toLowerCase() === "kt") {
            return `\\${karaoke}${space}${Math.round(value * factor)}`;
        }
        const scaled = Math.round((sung + value) * factor) - Math.round(sung * factor);
        sung += value;
        return `\\${karaoke}${space}${scaled}`;
    }));
}

/**
 * A number rounded as PHP rounds it, where a half goes away from zero.
 *
 * @param {number} value
 * @returns {number}
 */
function roundAway(value) {
    return Math.sign(value) * Math.round(Math.abs(value));
}

/**
 * The arguments of a timed ASS tag with the times among them scaled.
 *
 * @param {string} tag
 * @param {string} args
 * @param {number} factor
 * @returns {string}
 */
function scaleArguments(tag, args, factor) {
    const parts = args.split(",");
    /** @type {number[]} */
    let times = [];
    if (tag === "t" && parts.length >= 3) {
        times = [0, 1];
    } else if (tag === "move" && parts.length === 6) {
        times = [4, 5];
    } else if (tag.startsWith("fad") && (parts.length === 2 || parts.length === 7)) {
        times = parts.length === 2 ? [0, 1] : [3, 4, 5, 6];
    }
    return parts.map((part, at) => times.includes(at)
        ? part.replace(/^(\s*)(-?\d+(?:\.\d+)?)(\s*)$/, (_, before, value, after) => `${before}${roundAway(Number(value) * factor)}${after}`)
        : part).join(",");
}

/**
 * The change in words, as `SubtitleSyncChange::describe()`.
 *
 * @param {SyncChange} change
 * @param {string} speedLabel the speed's name
 * @returns {string}
 */
export function describeChange(change, speedLabel) {
    if (change.problem !== "") {
        return change.problem;
    }
    /** @type {string[]} */
    const parts = [];
    if (change.offset !== 0) {
        parts.push(`${change.offset > 0 ? "Later" : "Earlier"} by ${seconds(Math.abs(change.offset))}`);
    }
    if (Math.abs(change.factor - 1) >= 1e-9) {
        parts.push(change.speed === "custom" ? `speed times ${trimNumber(change.factor, 6)}` : `speed ${speedLabel} fps`);
    }
    const text = parts.length === 0 ? "No timing change" : parts.join(", ");
    return text.charAt(0).toUpperCase() + text.slice(1);
}

/**
 * Marks the step size, retimes the cue list and gives the video its subtitle.
 *
 * @param {ParentNode} root the modal
 */
export function paintSync(root) {
    const panel = root.querySelector("[data-sync-panel]");
    if (!(panel instanceof HTMLElement)) {
        return;
    }
    panel.querySelectorAll("[data-action=\"subtitles.sync-step\"]").forEach((button) => {
        const on = Number(/** @type {HTMLElement} */ (button).dataset.step) === stepMs;
        button.classList.toggle("is-active", on);
        button.setAttribute("aria-pressed", on ? "true" : "false");
    });
    const offset = field(panel, OFFSET);
    if (offset) {
        offset.step = String(stepMs);
    }
    retimePanel(panel);
    const table = panel.querySelector("[data-sync-cues]");
    if (table instanceof HTMLElement) {
        paintListRows(table);
    }
    takeSuggestion(panel);
}

/**
 * Fills in the offset and speed the timing comparison found, once a step, while the panel holds
 * no change yet, and asks for step 2 again with them.
 *
 * @param {HTMLElement} panel
 */
function takeSuggestion(panel) {
    if (!suggestionOpen) {
        return;
    }
    const note = panel.querySelector("[data-sync-comparison]");
    if (note instanceof HTMLElement && note.hasAttribute("data-step-pending")) {
        return;
    }
    suggestionOpen = false;
    const suggest = note instanceof HTMLElement ? parseJson(note.dataset.syncSuggest || "") : null;
    const rendered = parseJson(panel.dataset.syncRendered || "");
    const untouched = rendered !== null && Number(rendered[OFFSET]) === DEFAULTS[OFFSET] && String(rendered[SPEED]) === DEFAULTS[SPEED];
    if (suggest === null || !untouched) {
        return;
    }
    const offset = Math.trunc(Number(suggest[OFFSET]));
    const speed = String(suggest[SPEED] || DEFAULTS[SPEED]);
    setOption(OFFSET, Number.isFinite(offset) && offset !== DEFAULTS[OFFSET] ? offset : undefined);
    setOption(SPEED, speed === DEFAULTS[SPEED] ? undefined : speed);
    requestStepRender();
}

/**
 * The change the panel's fields hold now.
 *
 * @param {ParentNode} panel
 * @returns {SyncChange}
 */
function panelChange(panel) {
    const offset = field(panel, OFFSET);
    const factor = field(panel, FACTOR);
    return changeOf(
        offset && offset.value.trim() !== "" ? Number(offset.value) : 0,
        speedOf(panel),
        factor && factor.value.trim() !== "" ? Number(factor.value) : NaN,
    );
}

/**
 * Retimes the panel's cue rows, its readout and its video from the fields.
 *
 * @param {HTMLElement} panel
 */
function retimePanel(panel) {
    const change = panelChange(panel);
    const factorField = panel.querySelector("[data-sync-factor]");
    if (factorField instanceof HTMLElement) {
        factorField.hidden = change.speed !== "custom";
    }
    const readout = panel.querySelector("[data-sync-readout]");
    if (readout) {
        readout.textContent = describeChange(change, speedLabel(panel, change.speed));
        readout.classList.toggle("is-invalid", change.problem !== "");
    }
    if (change.problem !== "") {
        return;
    }
    const hundredths = panel.dataset.hundredths === "1";
    const table = panel.querySelector("[data-sync-cues]");
    const rows = table instanceof HTMLElement ? rowsOf(table, "tbody tr") : [];
    let removed = 0;
    rows.forEach((row) => {
        const times = cueTimes(Number(row.data.start || 0), Number(row.data.end || 0), change, hundredths);
        removed += times === null ? 1 : 0;
        row.mark("is-removed", times === null);
        row.paintWith((node) => {
            const start = node.querySelector("[data-sync-new=\"start\"]");
            const end = node.querySelector("[data-sync-new=\"end\"]");
            if (start) {
                start.textContent = times === null ? "Removed" : cueTime(times[0]);
            }
            if (end) {
                end.textContent = times === null ? "" : cueTime(times[1]);
            }
        });
    });
    const count = panel.querySelector("[data-sync-count]");
    if (count) {
        count.textContent = `${countText(rows.length, "cue", "cues")}${removed > 0 ? `, ${formatCount(removed)} removed` : ""}`;
    }
    const root = panel.closest("#subtitle-manager");
    const video = videoText(panel, change);
    if (root && video) {
        useSubtitles(root, [video]);
    }
}

/**
 * The subtitle the video shows: the text the server drew while the fields still hold its
 * values, else the source retimed here.
 *
 * @param {HTMLElement} panel
 * @param {SyncChange} change
 * @returns {{kind: "ass" | "text", text: string} | null}
 */
function videoText(panel, change) {
    const rendered = parseJson(panel.dataset.syncRendered || "");
    const drawn = rendered && changeOf(Number(rendered[OFFSET]), String(rendered[SPEED]), Number(rendered[FACTOR]));
    const after = parseJson(panel.querySelector("[data-sync-after]")?.textContent || "");
    if (drawn && after && typeof after.text === "string" && drawn.offset === change.offset && drawn.speed === change.speed
        && Math.abs(drawn.factor - change.factor) < 1e-9) {
        return {kind: after.kind === "ass" ? "ass" : "text", text: after.text};
    }
    const source = parseJson(panel.querySelector("[data-sync-source]")?.textContent || "");
    if (!source || typeof source.text !== "string") {
        return null;
    }
    const kind = source.kind === "ass" ? "ass" : "text";
    return {kind, text: retimeText(source.text, kind, change)};
}

/**
 * Retimes the panel and sets the options now, so an Apply right after a nudge sends what the
 * list shows, and asks for step 2 again once the change ends.
 *
 * @param {HTMLElement} panel
 */
function changed(panel) {
    suggestionOpen = false;
    retimePanel(panel);
    storeOptions(panel);
    settle(panel);
}

/**
 * Commits once the change has rested, and waits while a menu is open, because the redraw
 * moves the controls and moving a node closes the popover open in it.
 *
 * @param {HTMLElement} panel
 */
function settle(panel) {
    window.clearTimeout(settleTimer);
    settleTimer = window.setTimeout(() => {
        if (hasOpenMenu()) {
            settle(panel);
            return;
        }
        commit(panel);
    }, SETTLE_MS);
}

/**
 * Sets the three options from the fields and asks for step 2 again. A redraw that landed
 * while the change rested moved the fields into a new panel, which is read instead.
 *
 * @param {HTMLElement} from
 */
function commit(from) {
    window.clearTimeout(settleTimer);
    const panel = from.isConnected ? from : document.querySelector("#subtitle-manager [data-sync-panel]");
    if (!(panel instanceof HTMLElement)) {
        return;
    }
    const values = storeOptions(panel);
    // The key the server gives these values. A redraw of older values leaves the controls be.
    const controls = panel.querySelector("[data-sync-controls]");
    if (controls instanceof HTMLElement) {
        controls.dataset.stepKeep = controlsKey(Number(values[OFFSET]), String(values[SPEED]), Number(values[FACTOR]));
    }
    clearResults();
    requestStepRender();
}

/**
 * Sets the three options from the fields.
 *
 * @param {HTMLElement} panel
 * @returns {Record<string, unknown>} the values
 */
function storeOptions(panel) {
    const offset = field(panel, OFFSET);
    const factor = field(panel, FACTOR);
    const speed = speedOf(panel);
    /** @type {Record<string, unknown>} */
    const values = {
        [OFFSET]: offset && offset.value.trim() !== "" ? Math.trunc(Number(offset.value)) : 0,
        [SPEED]: speed,
        [FACTOR]: factor && factor.value.trim() !== "" ? Number(factor.value) : DEFAULTS[FACTOR],
    };
    Object.entries(values).forEach(([key, value]) => {
        setOption(key, value === DEFAULTS[/** @type {keyof typeof DEFAULTS} */ (key)] ? undefined : value);
    });
    return values;
}

/**
 * The key the server gives the controls for these values, so a redraw that brings them keeps
 * the controls on the page, with an open speed list and the focus.
 *
 * @param {number} offset
 * @param {string} speed
 * @param {number} factor
 * @returns {string}
 */
export function controlsKey(offset, speed, factor) {
    return `sync-controls:${offset}:${speed}:${trimNumber(factor, 6)}`;
}

/**
 * @param {ParentNode} panel
 * @param {string} key
 * @returns {HTMLInputElement | null}
 */
function field(panel, key) {
    const input = panel.querySelector(`input[data-sync-field="${key}"]`);
    return input instanceof HTMLInputElement ? input : null;
}

/** @param {ParentNode} panel @returns {string} */
function speedOf(panel) {
    const input = panel.querySelector("[data-action-change=\"subtitles.sync-speed\"] input[name=\"sync_speed\"]");
    if (input instanceof HTMLInputElement && input.value !== "") {
        return input.value;
    }
    const combo = parseJson(panel.querySelector("[data-action-change=\"subtitles.sync-speed\"]")?.getAttribute("data-combo") || "");
    return typeof combo?.value === "string" ? combo.value : DEFAULTS[SPEED];
}

/** @param {ParentNode} panel @param {string} speed @returns {string} */
function speedLabel(panel, speed) {
    const combo = parseJson(panel.querySelector("[data-action-change=\"subtitles.sync-speed\"]")?.getAttribute("data-combo") || "");
    const options = Array.isArray(combo?.options) ? combo.options : [];
    return String(options.find((/** @type {{value: string}} */ option) => option.value === speed)?.label ?? speed);
}

/** @param {string} text @returns {any} */
function parseJson(text) {
    if (text === "") {
        return null;
    }
    try {
        return JSON.parse(text);
    } catch {
        return null;
    }
}

/** @param {string} time @returns {number} */
function readTime(time) {
    const parts = time.trim().split(/[:,.]/);
    const fraction = Number(String(parts.pop() ?? "0").padEnd(3, "0"));
    return parts.reduce((total, part) => total * 60 + Number(part), 0) * 1000 + fraction;
}

/** @param {number} ms @returns {string} */
function assTime(ms) {
    const cs = Math.round(ms / 10);
    const pad = (/** @type {number} */ number) => String(number).padStart(2, "0");
    return `${Math.floor(cs / 360_000)}:${pad(Math.floor(cs / 6000) % 60)}:${pad(Math.floor(cs / 100) % 60)}.${pad(cs % 100)}`;
}

/** @param {number} ms @returns {string} */
function seconds(ms) {
    return `${trimNumber(ms / 1000, 3)} s`;
}

/** @param {number} value @param {number} digits @returns {string} */
function trimNumber(value, digits) {
    return value.toFixed(digits).replace(/0+$/, "").replace(/\.$/, "");
}

registerActions({
    "subtitles.sync-live": (element) => {
        const panel = element.closest("[data-sync-panel]");
        if (panel instanceof HTMLElement) {
            changed(panel);
        }
    },
    "subtitles.sync-commit": (element) => {
        const panel = element.closest("[data-sync-panel]");
        if (panel instanceof HTMLElement) {
            retimePanel(panel);
            commit(panel);
        }
    },
    "subtitles.sync-speed": (element) => {
        const panel = element.closest("[data-sync-panel]");
        if (panel instanceof HTMLElement) {
            retimePanel(panel);
            commit(panel);
        }
    },
    "subtitles.sync-nudge": (element, event) => {
        const panel = element.closest("[data-sync-panel]");
        const offset = panel ? field(panel, OFFSET) : null;
        if (!(panel instanceof HTMLElement) || !offset) {
            return;
        }
        const times = event instanceof MouseEvent && event.shiftKey ? 10 : 1;
        const next = (Number(offset.value) || 0) + Number(element.dataset.direction || 0) * stepMs * times;
        offset.value = String(Math.max(-MAX_OFFSET_MS, Math.min(MAX_OFFSET_MS, next)));
        changed(panel);
    },
    "subtitles.sync-step": (element) => {
        const value = Number(element.dataset.step || 0);
        const root = element.closest("#subtitle-manager");
        if (value > 0 && root) {
            stepMs = value;
            paintSync(root);
        }
    },
    "subtitles.sync-seek": (element) => {
        const panel = element.closest("[data-sync-panel]");
        const root = element.closest("#subtitle-manager");
        const host = root?.querySelector("[data-step-player]");
        const player = root ? stepPlayer(root) : null;
        if (!(panel instanceof HTMLElement) || !player || !(host instanceof HTMLElement) || host.hidden) {
            return;
        }
        const times = cueTimes(Number(element.dataset.start || 0), Number(element.dataset.end || 0), panelChange(panel), panel.dataset.hundredths === "1");
        if (times) {
            player.seek(times[0] / 1000);
            player.play();
        }
    },
});
