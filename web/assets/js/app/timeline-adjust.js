/**
 * The timeline dialog a task's output is adjusted on: Adjust Cuts on a staged split in Staged
 * Files, and Choose Where to Cut on a file the split left whole because it found no break for a
 * cut, from the file's row in the Task Monitor and from the file's menu.
 *
 * The dialog opens on the cuts the run used, or for a skipped file on the cuts it found and the
 * even share for each one it did not find, and picks no place for the person. The timeline shows
 * each cut's search window with every black screen, chapter mark, nearly black screen, and scene
 * change during a silence the run found in it, which a click moves the selected cut to. Below it the
 * selected cut's stretch shows the keyframes near the cut, because the split copies the streams
 * without re-encoding, so a part starts on the first keyframe at or after its cut, which the
 * dialog marks. A cut is dragged on either strip, and its keys step it by a frame, a second, or
 * five seconds. Play Around the Cut plays from 5 s before the cut to 5 s after it.
 *
 * Apply sends the cuts in milliseconds and the episode each part becomes, and the choice beside it
 * says whether the new parts wait in Staged Files or are installed at once, which the browser
 * remembers for the next time.
 *
 * A task that declares its timeline with `removes`, as Join Video Parts does for Trim at the Joins,
 * opens the dialog on the output that waits, the joined file, with no mark set and a line at each
 * join. Its marks bound stretches, each with a Keep box in place of an episode, and Apply sends
 * each stretch left unchecked as a start and an end in milliseconds to cut out.
 */

import {registerActions} from "app/actions";
import {createComboBox} from "app/combobox";
import {escapeHtml, nameHtml} from "app/core";
import {position} from "app/count-formatter";
import {iconHtml} from "app/icons";
import {requestJson} from "app/json-request";
import {modalCloseHtml, modalHelpHtml, modalTitleHtml} from "app/modal-chrome";
import {openStagedOutputPreview, openVideoPreviewModal} from "app/preview-modals";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";
import {toast} from "app/toast";

/** The least length of a part, in seconds, as the split's plan refuses a shorter one. */
const MINIMUM_PART_SECONDS = 60;

/** How much of the file the stretch under the timeline shows on each side of the selected cut. */
const STRETCH_SECONDS = 15;

/** How far Play Around the Cut plays on each side of the cut. */
const PLAY_SECONDS = 5;

/** The step of a frame when the file's frame rate is not known yet, one frame at 24 frames a second. */
const DEFAULT_FRAME_SECONDS = 1 / 24;

/** Where the browser remembers Apply's last choice. */
const THEN_KEY = "tabularr.timeline-adjust.then";

/**
 * @typedef {{number: number, title: string}} EpisodeChoice
 * @typedef {{source: string, staged_id?: number, job_id?: number, media_file_id?: number, title: string, task_label: string,
 *     mark: string, marks: string, adds: boolean, keyframes: boolean, duration: number, cuts: number[], expected: number[],
 *     windows: number[][], blacks: number[][], chapters: number[], faint?: number[][], scenes?: number[], season: number, parts: number[], episodes: EpisodeChoice[],
 *     removes?: boolean, joins?: number[], file_name: string, play: {file_id: number, staged_id: number, index: number|null, ext: string}}} TimelineData
 */

/** The least length of a stretch to cut out, in seconds, as the task refuses a shorter one. */
const MINIMUM_TRIM_SECONDS = 1;

/**
 * @type {{data: TimelineData|null, cuts: number[], episodes: number[], keeps: boolean[], selected: number, keyframes: Map<number, number[]>,
 *     frame: number, applying: boolean, opener: HTMLElement|null, dragging: number}}
 */
const dialog = {data: null, cuts: [], episodes: [], keeps: [true], selected: 0, keyframes: new Map(), frame: DEFAULT_FRAME_SECONDS, applying: false, opener: null, dragging: -1};

/** @type {import("app/combobox").ComboboxApi[]} The episode pickers of the parts, drawn again with the dialog. */
let pickers = [];

/** @returns {HTMLElement} the dialog, added to the page the first time it opens */
function modal() {
    const found = document.getElementById("timeline-adjust-modal");
    if (found instanceof HTMLElement) {
        return found;
    }
    const root = document.createElement("div");
    root.id = "timeline-adjust-modal";
    root.className = "modal-backdrop tla-backdrop";
    root.hidden = true;
    root.innerHTML = `<div class="modal-content modal-size--wide tla" role="dialog" aria-modal="true" aria-labelledby="timeline-adjust-title">
        <div class="modal-header"><div class="modal-header__main" data-tla-title></div>
            <div class="modal-header__actions" data-tla-actions></div></div>
        <div class="modal-body modal-body--scrollable" data-tla-body></div>
        <div class="modal-footer" data-tla-footer></div>
    </div>`;
    document.body.appendChild(root);
    wireModalBackdropClose(root, () => close());
    root.addEventListener("pointerdown", startDrag);
    root.addEventListener("keydown", stepWithKeys);
    root.addEventListener("change", changed);

    return root;
}

/**
 * Opens the dialog on what `url` answers.
 * @param {string} url
 * @param {HTMLElement|null} opener
 */
async function open(url, opener) {
    const response = await requestJson(url);
    const data = response.ok && response.data?.ok ? /** @type {TimelineData} */ (response.data.data) : null;
    if (!data) {
        toast.error(response.message || "The timeline of the file could not be read.");
        return;
    }
    dialog.data = data;
    dialog.cuts = [...data.cuts];
    dialog.episodes = partEpisodes(data);
    dialog.keeps = dialog.cuts.map(() => true).concat(true);
    dialog.selected = 0;
    dialog.keyframes = new Map();
    dialog.frame = DEFAULT_FRAME_SECONDS;
    dialog.applying = false;
    dialog.opener = opener;
    const root = modal();
    const title = root.querySelector("[data-tla-title]");
    if (title) {
        title.innerHTML = modalTitleHtml(data.title, {icon: "staged-adjust", id: "timeline-adjust-title"});
    }
    // The help names the page of the dialog's own task: the split's cuts or the join's trims.
    const actions = root.querySelector("[data-tla-actions]");
    if (actions) {
        actions.innerHTML = data.removes
            ? `${modalHelpHtml("trim-at-the-joins")}${modalCloseHtml({action: "timeline.close"})}`
            : `${modalHelpHtml("timeline-adjust")}${modalCloseHtml({action: "timeline.close"})}`;
    }
    draw();
    openModal(root);
    root.querySelector(".tla-marker.is-selected")?.focus();
    // Every cut's keyframes are read at once, so each part's start in the table is the keyframe
    // it really starts on.
    dialog.cuts.forEach((cut) => void readKeyframes(cut));
}

/**
 * The episode each part becomes when the dialog opens: the parts the run named, or the file's
 * episodes in order when it named fewer.
 * @param {TimelineData} data
 * @returns {number[]}
 */
function partEpisodes(data) {
    const numbers = data.episodes.map((episode) => episode.number);
    const parts = data.parts.length === data.cuts.length + 1 ? [...data.parts] : numbers.slice(0, data.cuts.length + 1);
    while (parts.length < data.cuts.length + 1) {
        parts.push((parts[parts.length - 1] ?? 0) + 1);
    }
    return parts;
}

function close() {
    const root = document.getElementById("timeline-adjust-modal");
    if (root instanceof HTMLElement) {
        closeModal(root);
    }
    if (dialog.opener?.isConnected) {
        dialog.opener.focus();
    }
}

/**
 * A time as the dialog writes it, to the hundredth of a second, "22:31.04", because a frame is
 * a few hundredths long and a cut one frame before a keyframe must not read as the keyframe's time.
 * @param {number} seconds
 * @returns {string}
 */
function at(seconds) {
    const hundredths = Math.round(Math.max(0, seconds) * 100);
    return `${position(Math.floor(hundredths / 100))}.${String(hundredths % 100).padStart(2, "0")}`;
}

/**
 * The share of the file a time is at, as a CSS percentage.
 * @param {number} seconds
 * @param {number} from
 * @param {number} to
 * @returns {string}
 */
function share(seconds, from, to) {
    return `${(Math.min(Math.max((seconds - from) / Math.max(to - from, 0.001), 0), 1) * 100).toFixed(3)}%`;
}

/**
 * The first keyframe at or after a cut, which its part starts on, or null while the keyframes near
 * it are not read.
 * @param {number} cut
 * @returns {number|null}
 */
function landing(cut) {
    const times = dialog.keyframes.get(keyOf(cut));
    if (times === undefined) {
        return null;
    }
    return times.find((time) => time >= cut - 0.0005) ?? null;
}

/**
 * The keyframes read near a cut are kept by the second they were read around.
 * @param {number} cut
 * @returns {number}
 */
function keyOf(cut) {
    for (const key of dialog.keyframes.keys()) {
        if (Math.abs(key - cut) <= STRETCH_SECONDS - 3) {
            return key;
        }
    }
    return Math.round(cut);
}

/**
 * Reads the keyframes near a cut, the selected one unless another is named, once for each stretch.
 * @param {number|undefined} [cut]
 */
async function readKeyframes(cut = dialog.cuts[dialog.selected]) {
    const data = dialog.data;
    if (!data || !data.keyframes || cut === undefined || dialog.keyframes.has(keyOf(cut))) {
        return;
    }
    const around = Math.round(cut);
    dialog.keyframes.set(around, []);
    const query = new URLSearchParams({at: String(around), staged_id: String(data.staged_id ?? 0), file_id: String(data.media_file_id ?? data.play.file_id)});
    const response = await requestJson(`/ui/timeline/keyframes?${query}`);
    if (!response.ok) {
        dialog.keyframes.delete(around);
        toast.error(response.message || "The keyframes near the cut could not be read.");
        return;
    }
    const times = Array.isArray(response.data?.data?.times) ? response.data.data.times.map(Number) : [];
    const frame = Number(response.data?.data?.frame || 0);
    if (frame > 0) {
        dialog.frame = frame;
    }
    dialog.keyframes.set(around, times);
    draw();
}

/** Why Apply cannot run with the cuts as they are, or "" when it can. */
function problem() {
    const data = dialog.data;
    if (!data) {
        return "";
    }
    if (data.removes) {
        return trimProblem(data);
    }
    if (dialog.cuts.length === 0) {
        return `A split needs at least one ${data.mark}.`;
    }
    let before = 0;
    for (const cut of dialog.cuts) {
        if (cut - before < MINIMUM_PART_SECONDS) {
            return `Each part is at least a minute long, and the ${data.mark} at ${at(cut)} leaves a shorter one.`;
        }
        before = cut;
    }
    if (data.duration - before < MINIMUM_PART_SECONDS) {
        return `The last part is at least a minute long, and the ${data.mark} at ${at(before)} leaves a shorter one.`;
    }
    if (new Set(dialog.episodes).size !== dialog.episodes.length) {
        return "Each part becomes a different episode.";
    }
    return "";
}

/**
 * Why Apply cannot cut out the stretches as they are, or "" when it can.
 * @param {TimelineData} data
 * @returns {string}
 */
function trimProblem(data) {
    const bounds = [0, ...dialog.cuts, data.duration];
    const cut = dialog.keeps.map((keep, index) => (keep ? null : [bounds[index], bounds[index + 1]])).filter((stretch) => stretch !== null);
    if (cut.length === 0) {
        return `Add a ${data.mark} on each side of the stretch to cut out, and clear its Keep box.`;
    }
    const short = cut.find(([from, to]) => to - from < MINIMUM_TRIM_SECONDS);
    if (short) {
        return `A stretch to cut out is at least a second long, and the one at ${at(short[0])} is shorter.`;
    }
    if (!dialog.keeps.some((keep) => keep)) {
        return "Keep some of the joined file, because cutting out all of it leaves nothing.";
    }
    return "";
}

/** Draws the dialog from its state. */
function draw() {
    const data = dialog.data;
    const root = document.getElementById("timeline-adjust-modal");
    const body = root?.querySelector("[data-tla-body]");
    const footer = root?.querySelector("[data-tla-footer]");
    if (!data || !body || !footer) {
        return;
    }
    const cut = dialog.cuts[dialog.selected];
    const focused = focusedControl(root);
    pickers.forEach((picker) => picker.destroy());
    pickers = [];
    const lead = data.removes
        ? `The join copies the streams without re-encoding, so each stretch starts and ends on the first keyframe at or after its ${escapeHtml(data.mark)}. A blue line marks each join, where the next part starts.`
        : `The split copies the streams without re-encoding, so a part starts on the first keyframe at or after its ${escapeHtml(data.mark)}. Black screens and chapter marks show where an episode may end, and nearly black screens and scene changes during a silence show where it might.`;
    body.innerHTML = `<p class="tla-file">${nameHtml(data.file_name)}</p>`
        + `<p class="tla-lead">${lead}</p>`
        + overviewHtml(data)
        + (cut === undefined ? noMarkHtml(data) : stretchHtml(data, cut))
        + (data.removes ? stretchesHtml(data) : partsHtml(data));
    body.querySelectorAll("[data-tla-episode]").forEach((slot) => {
        if (!(slot instanceof HTMLElement)) {
            return;
        }
        const part = Number(slot.dataset.tlaEpisode);
        pickers.push(createComboBox({
            container: slot,
            options: episodeChoices(data).map((episode) => ({
                value: String(episode.number),
                label: episodeCode(data.season, episode.number) + (episode.title === "" ? "" : " " + episode.title),
            })),
            selectedValue: String(dialog.episodes[part] ?? ""),
            ariaLabel: `The episode part ${part + 1} becomes`,
            onChange: (/** @type {string} */ value) => {
                dialog.episodes[part] = Number(value);
                draw();
            },
        }));
    });
    const then = rememberedThen();
    const reason = problem();
    const legend = data.removes ? "<legend>New file</legend>" : "<legend>New parts</legend>";
    footer.innerHTML = `<div class="tla-footer"><fieldset class="tla-then">${legend}`
        + `<label><input type="radio" name="tla-then" value="wait"${then === "wait" ? " checked" : ""}> Wait in Staged Files</label>`
        + `<label><input type="radio" name="tla-then" value="install"${then === "install" ? " checked" : ""}> Install at Once</label></fieldset>`
        + `<span class="tla-problem" role="status">${escapeHtml(reason)}</span>`
        + "<span class=\"tla-spacer\"></span>"
        + '<button type="button" class="btn" data-action="timeline.close">Cancel</button>'
        + `<button type="button" class="btn btn--primary" data-action="timeline.apply"${reason !== "" || dialog.applying ? " disabled" : ""}>Apply</button></div>`;
    focused?.();
}

/** The attributes that tell one control of the dialog from another across a redraw. */
const CONTROL_KEYS = ["aria-label", "data-action", "data-index", "data-to", "name", "value"];

/**
 * What puts the focus back after a redraw, when it is on a control the redraw replaces, or null
 * when it is elsewhere. The dialog draws its body and footer anew whenever its state changes, as
 * it does when the keyframes near a cut arrive, so without this a person using the keyboard would
 * find the focus on the page behind the dialog.
 * @param {HTMLElement} root
 * @returns {(() => void)|null}
 */
function focusedControl(root) {
    const active = document.activeElement;
    if (!(active instanceof HTMLElement) || !root.contains(active) || active.closest("[data-tla-body], [data-tla-footer]") === null) {
        return null;
    }
    const signature = (/** @type {Element} */ element) => element.tagName + CONTROL_KEYS.map((key) => `|${element.getAttribute(key) ?? ""}`).join("");
    const same = (/** @type {Element} */ element) => signature(element) === signature(active);
    const nth = [...root.querySelectorAll(active.tagName)].filter(same).indexOf(active);
    return () => {
        const again = [...root.querySelectorAll(active.tagName)].filter(same)[nth];
        if (again instanceof HTMLElement) {
            again.focus();
            return;
        }
        root.querySelector(".tla-marker.is-selected")?.focus();
    };
}

/**
 * The whole file: the parts, each cut's search window with its black screens and chapter marks,
 * and the cuts as markers.
 * @param {TimelineData} data
 * @returns {string}
 */
function overviewHtml(data) {
    const end = data.duration;
    const bounds = [0, ...dialog.cuts, end];
    // Trim at the Joins names each stretch along the top of the strip, clear of the join lines, and
    // a stretch too narrow for its name gives it in a tooltip, as the table below does.
    let html = `<div class="tla-overview${data.removes ? " tla-overview--trim" : ""}" data-tla-strip="overview" data-from="0" data-to="${end}">`;
    for (let i = 0; i + 1 < bounds.length; i++) {
        const tone = data.removes && !dialog.keeps[i] ? "cut" : (i % 2 === 0 ? "odd" : "even");
        const label = data.removes ? (dialog.keeps[i] ? `Stretch ${i + 1}` : "Cut out") : `Part ${i + 1}`;
        const named = data.removes ? ` data-tooltip="${escapeHtml(label)}"` : "";
        html += `<span class="tla-part tla-part--${tone}"${named} style="left: ${share(bounds[i], 0, end)}; width: calc(${share(bounds[i + 1], 0, end)} - ${share(bounds[i], 0, end)})"><span class="tla-part__label">${escapeHtml(label)}</span></span>`;
    }
    data.windows.forEach(([from, to]) => {
        html += `<span class="tla-window" style="left: ${share(from, 0, end)}; width: calc(${share(to, 0, end)} - ${share(from, 0, end)})"></span>`;
    });
    html += candidatesHtml(data, 0, end);
    dialog.cuts.forEach((cut, index) => {
        html += markerHtml(data, cut, index, 0, end);
    });
    return html + `</div><div class="tla-scale"><span>0:00</span><span>${escapeHtml(position(end))}</span></div>`;
}

/**
 * The line in place of the selected mark's stretch while no mark is set, as Trim at the Joins
 * opens, with the button that adds the first one.
 * @param {TimelineData} data
 * @returns {string}
 */
function noMarkHtml(data) {
    return data.adds
        ? `<div class="tla-stretch-head"><span class="tla-spacer"></span><button type="button" class="btn btn--sm" data-action="timeline.add">${iconHtml("add-item")} Add ${escapeHtml(capitalized(data.mark))}</button></div>`
        : "";
}

/**
 * The selected cut's stretch: its candidates and keyframes, the keyframe its part starts on, and
 * the buttons for that cut.
 * @param {TimelineData} data
 * @param {number} cut
 * @returns {string}
 */
function stretchHtml(data, cut) {
    const from = Math.max(0, cut - STRETCH_SECONDS);
    const to = Math.min(data.duration, cut + STRETCH_SECONDS);
    const start = landing(cut);
    let html = `<div class="tla-stretch-head"><strong>${escapeHtml(capitalized(data.mark))} ${dialog.selected + 1} at ${escapeHtml(at(cut))}</strong>`
        + `<span>${data.keyframes ? (start === null ? "Reading the keyframes near it…" : `${data.removes ? `Stretch ${dialog.selected + 2}` : `Part ${dialog.selected + 2}`} starts on the keyframe at ${escapeHtml(at(start))}.`) : ""}</span>`
        + "<span class=\"tla-spacer\"></span>"
        + `<button type="button" class="btn btn--sm" data-action="timeline.play">${iconHtml("staged-play")} Play Around the ${escapeHtml(capitalized(data.mark))}</button>`
        + (data.adds && dialog.cuts.length > (data.removes ? 0 : 1) ? `<button type="button" class="btn btn--sm" data-action="timeline.remove">${iconHtml("close")} Remove ${escapeHtml(capitalized(data.mark))}</button>` : "")
        + (data.adds ? `<button type="button" class="btn btn--sm" data-action="timeline.add">${iconHtml("add-item")} Add ${escapeHtml(capitalized(data.mark))}</button>` : "")
        + `</div><div class="tla-stretch" data-tla-strip="stretch" data-from="${from}" data-to="${to}">`;
    html += candidatesHtml(data, from, to);
    for (const time of dialog.keyframes.get(keyOf(cut)) ?? []) {
        if (time >= from && time <= to) {
            html += `<button type="button" class="tla-keyframe${start !== null && Math.abs(time - start) < 0.0005 ? " is-landing" : ""}" style="left: ${share(time, from, to)}"`
                + ` data-action="timeline.move" data-to="${time}" data-tooltip="Keyframe at ${escapeHtml(at(time))}" aria-label="Move the ${escapeHtml(data.mark)} to the keyframe at ${escapeHtml(at(time))}"></button>`;
        }
    }
    html += markerHtml(data, cut, dialog.selected, from, to);
    return html + `</div><div class="tla-scale"><span>${escapeHtml(at(from))}</span><span>${escapeHtml(at(to))}</span></div>`
        + `<p class="tla-keys">${keysHtml(data)}</p>`;
}

/**
 * @param {TimelineData} data
 * @returns {string} the line that names the keys a selected mark takes
 */
function keysHtml(data) {
    return `The arrow keys move the selected ${escapeHtml(data.mark)} by a frame, with Shift by a second, and Page Up and Page Down by five seconds.`;
}

/**
 * The black screens, chapter marks, nearly black screens, and scene changes during a silence
 * between two times, each a button that moves the selected cut to it: a black screen's middle, as
 * the split cuts at, a chapter mark's start, or the moment of a scene change.
 * @param {TimelineData} data
 * @param {number} from
 * @param {number} to
 * @returns {string}
 */
function candidatesHtml(data, from, to) {
    let html = "";
    data.blacks.forEach(([start, end]) => {
        if (end < from || start > to) {
            return;
        }
        const middle = (start + end) / 2;
        html += `<button type="button" class="tla-black" style="left: ${share(start, from, to)}; width: max(4px, calc(${share(end, from, to)} - ${share(start, from, to)}))"`
            + ` data-action="timeline.move" data-to="${middle}" data-tooltip="Black screen from ${escapeHtml(at(start))} to ${escapeHtml(at(end))}"`
            + ` aria-label="Move the ${escapeHtml(data.mark)} to the black screen at ${escapeHtml(at(middle))}"></button>`;
    });
    (data.faint ?? []).forEach(([start, end]) => {
        if (end < from || start > to) {
            return;
        }
        const middle = (start + end) / 2;
        html += `<button type="button" class="tla-faint" style="left: ${share(start, from, to)}; width: max(4px, calc(${share(end, from, to)} - ${share(start, from, to)}))"`
            + ` data-action="timeline.move" data-to="${middle}" data-tooltip="Nearly black screen from ${escapeHtml(at(start))} to ${escapeHtml(at(end))}"`
            + ` aria-label="Move the ${escapeHtml(data.mark)} to the nearly black screen at ${escapeHtml(at(middle))}"></button>`;
    });
    (data.scenes ?? []).forEach((scene) => {
        if (scene < from || scene > to) {
            return;
        }
        html += `<button type="button" class="tla-scene" style="left: ${share(scene, from, to)}" data-action="timeline.move" data-to="${scene}"`
            + ` data-tooltip="Scene change during a silence at ${escapeHtml(at(scene))}" aria-label="Move the ${escapeHtml(data.mark)} to the scene change at ${escapeHtml(at(scene))}"></button>`;
    });
    data.chapters.forEach((chapter) => {
        if (chapter < from || chapter > to) {
            return;
        }
        html += `<button type="button" class="tla-chapter" style="left: ${share(chapter, from, to)}" data-action="timeline.move" data-to="${chapter}"`
            + ` data-tooltip="Chapter mark at ${escapeHtml(at(chapter))}" aria-label="Move the ${escapeHtml(data.mark)} to the chapter mark at ${escapeHtml(at(chapter))}"></button>`;
    });
    (data.joins ?? []).forEach((join, index) => {
        if (join < from || join > to) {
            return;
        }
        html += `<button type="button" class="tla-chapter" style="left: ${share(join, from, to)}" data-action="timeline.move" data-to="${join}"`
            + ` data-tooltip="Join at ${escapeHtml(at(join))}, where part ${index + 2} starts" aria-label="Move the ${escapeHtml(data.mark)} to the join at ${escapeHtml(at(join))}"></button>`;
    });
    return html;
}

/**
 * A cut's marker, a slider a person drags or steps with the keys.
 * @param {TimelineData} data
 * @param {number} cut
 * @param {number} index
 * @param {number} from
 * @param {number} to
 * @returns {string}
 */
function markerHtml(data, cut, index, from, to) {
    const label = `${capitalized(data.mark)} ${index + 1}`;
    return `<span class="tla-marker${index === dialog.selected ? " is-selected" : ""}" role="slider" tabindex="0" style="left: ${share(cut, from, to)}"`
        + ` data-index="${index}" aria-label="${escapeHtml(label)}" aria-valuemin="0" aria-valuemax="${data.duration}" aria-valuenow="${cut}" aria-valuetext="${escapeHtml(at(cut))}"`
        + ` data-tooltip="${escapeHtml(label)} at ${escapeHtml(at(cut))}"></span>`;
}

/**
 * The parts with where each starts and the episode it becomes, which a person changes among the
 * episodes the file's name and Sonarr name, through a combobox drawn into each part's slot.
 * @param {TimelineData} data
 * @returns {string}
 */
function partsHtml(data) {
    // A part starts on the keyframe its cut lands on, once the keyframes near the cut are read.
    const bounds = [0, ...dialog.cuts.map((cut) => landing(cut) ?? cut), data.duration];
    let rows = "";
    for (let i = 0; i + 1 < bounds.length; i++) {
        rows += `<tr><th scope="row">Part ${i + 1}</th><td>${escapeHtml(at(bounds[i]))}</td><td>${escapeHtml(position(bounds[i + 1] - bounds[i]))}</td>`
            + `<td><span class="tla-episode" data-tla-episode="${i}"></span></td></tr>`;
    }
    return `<table class="data-table data-table--sm tla-parts"><thead><tr><th>Part</th><th>Starts</th><th>Length</th><th>Becomes</th></tr></thead><tbody>${rows}</tbody></table>`;
}

/**
 * The stretches the marks bound, with where each starts, its length, and a Keep box, which a person
 * clears on a stretch to cut out.
 * @param {TimelineData} data
 * @returns {string}
 */
function stretchesHtml(data) {
    const bounds = [0, ...dialog.cuts.map((cut) => landing(cut) ?? cut), data.duration];
    let rows = "";
    for (let i = 0; i + 1 < bounds.length; i++) {
        rows += `<tr><th scope="row">Stretch ${i + 1}</th><td>${escapeHtml(at(bounds[i]))}</td><td>${escapeHtml(position(bounds[i + 1] - bounds[i]))}</td>`
            + `<td><input type="checkbox" data-tla-keep="${i}"${dialog.keeps[i] ? " checked" : ""} aria-label="Keep stretch ${i + 1}"></td></tr>`;
    }
    return `<table class="data-table data-table--sm tla-parts"><thead><tr><th>Stretch</th><th>Starts</th><th>Length</th><th>Keep</th></tr></thead><tbody>${rows}</tbody></table>`;
}

/**
 * The episodes a part may become: those the file's name and Sonarr name, each episode a part
 * already becomes, and the episode after the highest of them, which a part added past the named
 * episodes becomes.
 * @param {TimelineData} data
 * @returns {EpisodeChoice[]}
 */
function episodeChoices(data) {
    const choices = new Map(data.episodes.map((episode) => [episode.number, episode.title]));
    dialog.episodes.forEach((number) => {
        if (!choices.has(number)) {
            choices.set(number, "");
        }
    });
    const next = Math.max(0, ...choices.keys()) + 1;
    choices.set(next, choices.get(next) ?? "");
    return [...choices].sort((a, b) => a[0] - b[0]).map(([number, title]) => ({number, title}));
}

/**
 * @param {number} season
 * @param {number} episode
 * @returns {string}
 */
function episodeCode(season, episode) {
    const pad = (/** @type {number} */ value) => String(value).padStart(2, "0");
    return season > 0 ? `S${pad(season)}E${pad(episode)}` : `Episode ${episode}`;
}

/**
 * @param {string} text
 * @returns {string}
 */
function capitalized(text) {
    return text.charAt(0).toUpperCase() + text.slice(1);
}

/** @returns {string} Apply's remembered choice, "wait" unless "install" was chosen last */
function rememberedThen() {
    try {
        return localStorage.getItem(THEN_KEY) === "install" ? "install" : "wait";
    } catch {
        return "wait";
    }
}

/**
 * Moves a cut, keeps the cuts in order, and keeps the selection on the moved cut.
 * @param {number} index
 * @param {number} seconds
 */
function moveCut(index, seconds) {
    const data = dialog.data;
    if (!data || index < 0 || index >= dialog.cuts.length) {
        return;
    }
    const moved = Math.round(Math.min(Math.max(seconds, 0), data.duration) * 1000) / 1000;
    dialog.cuts[index] = moved;
    dialog.cuts.sort((a, b) => a - b);
    dialog.selected = dialog.cuts.indexOf(moved);
    draw();
    void readKeyframes();
}

/** @param {Event} event */
function changed(event) {
    const target = event.target;
    if (target instanceof HTMLInputElement && target.dataset.tlaKeep !== undefined) {
        dialog.keeps[Number(target.dataset.tlaKeep)] = target.checked;
        draw();
        document.querySelector(`#timeline-adjust-modal [data-tla-keep="${target.dataset.tlaKeep}"]`)?.focus();
        return;
    }
    if (target instanceof HTMLInputElement && target.name === "tla-then") {
        try {
            localStorage.setItem(THEN_KEY, target.value === "install" ? "install" : "wait");
        } catch {
            // A browser that keeps nothing asks again next time.
        }
    }
}

/**
 * Steps the focused marker: a frame with an arrow key, a second with Shift, five seconds with Page
 * Up and Page Down.
 * @param {KeyboardEvent} event
 */
function stepWithKeys(event) {
    const marker = event.target;
    if (!(marker instanceof HTMLElement) || !marker.classList.contains("tla-marker")) {
        return;
    }
    const steps = {ArrowLeft: -1, ArrowRight: 1, ArrowDown: -1, ArrowUp: 1, PageDown: -5, PageUp: 5};
    const step = steps[/** @type {keyof typeof steps} */ (event.key)];
    if (step === undefined) {
        return;
    }
    event.preventDefault();
    const index = Number(marker.dataset.index);
    const size = event.key.startsWith("Page") ? 1 : (event.shiftKey ? 1 : dialog.frame);
    moveCut(index, dialog.cuts[index] + step * size);
    document.querySelector(`#timeline-adjust-modal .tla-marker[data-index="${dialog.selected}"]`)?.focus();
}

/**
 * Starts dragging a marker on either strip.
 * @param {PointerEvent} event
 */
function startDrag(event) {
    const marker = event.target;
    if (!(marker instanceof HTMLElement) || !marker.classList.contains("tla-marker")) {
        return;
    }
    const strip = marker.closest("[data-tla-strip]");
    if (!(strip instanceof HTMLElement)) {
        return;
    }
    event.preventDefault();
    dialog.dragging = Number(marker.dataset.index);
    dialog.selected = dialog.dragging;
    const from = Number(strip.dataset.from);
    const to = Number(strip.dataset.to);
    const box = strip.getBoundingClientRect();
    const which = strip.dataset.tlaStrip;
    const move = (/** @type {PointerEvent} */ moved) => {
        const seconds = from + (Math.min(Math.max(moved.clientX - box.left, 0), box.width) / Math.max(box.width, 1)) * (to - from);
        dialog.cuts[dialog.dragging] = Math.round(seconds * 1000) / 1000;
        const live = document.querySelector(`#timeline-adjust-modal [data-tla-strip="${which}"] .tla-marker[data-index="${dialog.dragging}"]`);
        if (live instanceof HTMLElement) {
            live.style.left = share(seconds, from, to);
        }
    };
    const end = () => {
        window.removeEventListener("pointermove", move);
        window.removeEventListener("pointerup", end);
        const index = dialog.dragging;
        dialog.dragging = -1;
        moveCut(index, dialog.cuts[index]);
        document.querySelector(`#timeline-adjust-modal .tla-marker[data-index="${dialog.selected}"]`)?.focus();
    };
    window.addEventListener("pointermove", move);
    window.addEventListener("pointerup", end);
}

/** Plays the original from 5 s before the selected cut and pauses 5 s after it. */
function playAroundCut() {
    const data = dialog.data;
    const cut = dialog.cuts[dialog.selected];
    if (!data || cut === undefined) {
        return;
    }
    const start = Math.max(0, cut - PLAY_SECONDS);
    pauseAt(cut + PLAY_SECONDS);
    if (data.play.index !== null && data.play.staged_id > 0) {
        openStagedOutputPreview(data.play.staged_id, data.play.index, data.play.ext, data.file_name, start);
        return;
    }
    void openVideoPreviewModal(data.play.file_id, data.file_name, data.play.ext, {startSeconds: start});
}

/**
 * Pauses the preview that opens next once it reaches `seconds`, once. Media events do not bubble,
 * so the document hears them in the capture phase.
 * @param {number} seconds
 */
function pauseAt(seconds) {
    const reached = (/** @type {Event} */ event) => {
        const video = event.target;
        if (!(video instanceof HTMLVideoElement) || video.closest("#timeline-adjust-modal")) {
            return;
        }
        if (video.currentTime >= seconds) {
            video.pause();
            document.removeEventListener("timeupdate", reached, true);
        }
    };
    document.addEventListener("timeupdate", reached, true);
    // A preview closed before it reached the end stops listening once it is gone.
    setTimeout(() => document.removeEventListener("timeupdate", reached, true), (PLAY_SECONDS * 2 + 120) * 1000);
}

/**
 * The cut a place on the timeline moves: the selected cut on its own stretch, and on the whole
 * file the cut nearest the place, whose search window the place is in.
 * @param {number} seconds
 * @returns {number}
 */
function nearestCut(seconds) {
    const selected = dialog.cuts[dialog.selected];
    if (selected !== undefined && Math.abs(selected - seconds) <= STRETCH_SECONDS) {
        return dialog.selected;
    }
    let nearest = 0;
    dialog.cuts.forEach((cut, index) => {
        if (Math.abs(cut - seconds) < Math.abs(dialog.cuts[nearest] - seconds)) {
            nearest = index;
        }
    });
    return nearest;
}

/**
 * Adds a mark that bounds stretches: at the first join no mark is on yet, so a person starts where
 * a repeat usually is, or in the middle of the longest stretch when every join has one. The new
 * stretch is kept until the person clears its box.
 * @param {TimelineData} data
 */
function addTrimMark(data) {
    const taken = (/** @type {number} */ time) => dialog.cuts.some((cut) => Math.abs(cut - time) < 0.5);
    const bounds = [0, ...dialog.cuts, data.duration];
    let longest = 0;
    for (let i = 1; i + 1 < bounds.length; i++) {
        if (bounds[i + 1] - bounds[i] > bounds[longest + 1] - bounds[longest]) {
            longest = i;
        }
    }
    const place = (data.joins ?? []).find((join) => !taken(join)) ?? Math.round((bounds[longest] + bounds[longest + 1]) / 2);
    const after = dialog.cuts.filter((cut) => cut < place).length;
    dialog.keeps.splice(after + 1, 0, dialog.keeps[after] ?? true);
    dialog.cuts.push(place);
    moveCut(dialog.cuts.length - 1, place);
}

/** Adds a cut in the middle of the longest part, with the next episode for the new part. */
function addCut() {
    const data = dialog.data;
    if (!data) {
        return;
    }
    if (data.removes) {
        addTrimMark(data);
        return;
    }
    const bounds = [0, ...dialog.cuts, data.duration];
    let longest = 0;
    for (let i = 1; i + 1 < bounds.length; i++) {
        if (bounds[i + 1] - bounds[i] > bounds[longest + 1] - bounds[longest]) {
            longest = i;
        }
    }
    const middle = Math.round((bounds[longest] + bounds[longest + 1]) / 2);
    const taken = new Set(dialog.episodes);
    const next = episodeChoices(data).map((episode) => episode.number).find((number) => !taken.has(number)) ?? Math.max(0, ...dialog.episodes) + 1;
    dialog.episodes.splice(longest + 1, 0, next);
    dialog.cuts.push(middle);
    moveCut(dialog.cuts.length - 1, middle);
}

/** Removes the selected cut, and the episode of the part after it, or the stretch after it. */
function removeCut() {
    if (dialog.cuts.length < (dialog.data?.removes ? 1 : 2)) {
        return;
    }
    dialog.cuts.splice(dialog.selected, 1);
    dialog.episodes.splice(dialog.selected + 1, 1);
    dialog.keeps.splice(dialog.selected + 1, 1);
    dialog.selected = Math.max(0, dialog.selected - 1);
    draw();
    void readKeyframes();
}

/** Runs the task with the person's cuts. */
async function apply() {
    const data = dialog.data;
    if (!data || dialog.applying || problem() !== "") {
        return;
    }
    dialog.applying = true;
    draw();
    const then = rememberedThen();
    const bounds = [0, ...dialog.cuts, data.duration].map((time) => Math.round(time * 1000));
    const trims = dialog.keeps.map((keep, index) => (keep ? null : [bounds[index], bounds[index + 1]])).filter((stretch) => stretch !== null);
    const body = data.removes ? {trims_ms: trims, then} : {cuts_ms: dialog.cuts.map((cut) => Math.round(cut * 1000)), episodes: dialog.episodes, then};
    const response = data.source === "staged"
        ? await requestJson(`/ui/timeline/staged/${encodeURIComponent(String(data.staged_id))}`, {json: body})
        : await requestJson("/ui/timeline/skipped", {json: {...body, job_id: data.job_id, file_id: data.media_file_id}});
    dialog.applying = false;
    if (!response.ok) {
        draw();
        toast.error(response.message || `${data.task_label} could not be run with these ${data.marks}.`);
        return;
    }
    const jobId = Number(response.data?.data?.job_id || 0);
    close();
    const made = data.removes ? "the new file" : "the new parts";
    const placed = then === "install" ? (data.removes ? "is installed at once" : "are installed at once") : (data.removes ? "waits in Staged Files" : "wait in Staged Files");
    toast.success(`${data.task_label} runs with your ${data.marks}${jobId > 0 ? ` as task #${jobId}` : ""}, and ${made} ${placed}.`);
}

/**
 * Opens Adjust Cuts on a staged output.
 * @param {string} stagedId
 * @param {HTMLElement|null} [opener]
 */
export function openStagedTimeline(stagedId, opener = null) {
    void open(`/ui/timeline/staged/${encodeURIComponent(stagedId)}`, opener);
}

/**
 * Opens Choose Where to Cut on a file a run skipped, or with no run the last run that left a
 * timeline for the file.
 * @param {number} jobId
 * @param {number} fileId
 * @param {HTMLElement|null} [opener]
 */
export function openSkippedTimeline(jobId, fileId, opener = null) {
    const query = new URLSearchParams({job_id: String(jobId), file_id: String(fileId)});
    void open(`/ui/timeline/skipped?${query}`, opener);
}

registerActions({
    "timeline.close": () => close(),
    "timeline.move": (element) => moveCut(nearestCut(Number(element.dataset.to)), Number(element.dataset.to)),
    "timeline.play": () => playAroundCut(),
    "timeline.add": () => addCut(),
    "timeline.remove": () => removeCut(),
    "timeline.apply": () => void apply(),
});
