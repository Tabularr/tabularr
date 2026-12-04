/**
 * The view of every diff `partials/_cue-diff.php` draws: which rows show, the folds over the
 * unchanged runs and their reveal buttons, the kind chips, Changes only and Surrounding lines.
 *
 * The server draws every row, and this module decides which of them show, so a fold reveals
 * one more row without a request. A diff names its scope in `data-diff-scope`, and the chips
 * and switches that drive it name the same scope, so two diffs on one page never share a
 * filter. Within a scope a reveal is remembered by the row's position under the diff's
 * `data-diff-key`, which holds across a redraw of the same subtitle. A block marked
 * `data-on-mount="diff-view.mount"` paints the scope its `data-diff-mount` names when it lands.
 *
 * The MediaInfo track map is the same diff with a row per track. A click on a track opens
 * its field view, All fields adds the stored fields beyond the curated ones, and the part
 * picker of a split shows one part's map and head at a time.
 *
 * A kind that is off is said: the hidden line beside the chips counts the rows it hides, and
 * a diff whose changed rows are all hidden says so in their place.
 */

import {countText} from "app/count-formatter";
import {registerActions} from "app/actions";
import {joinedList} from "app/list-words";
import {hiddenSentence, offReason, paintHiddenLine, paintHiddenNote} from "app/hidden-line";

/** The rows a fold names when the diff names none. */
const DEFAULT_FOLD_NOUN = "unchanged cue|unchanged cues";

/**
 * @typedef {{changesOnly: boolean, surrounding: boolean, hiddenKinds: Set<string>, revealed: Map<string, Set<number>>}} DiffState
 */

/** @type {Map<string, DiffState>} */
const scopes = new Map();

/**
 * The state of one scope, made on first use with every changed row shown.
 *
 * @param {string} scope
 * @returns {DiffState}
 */
export function diffState(scope) {
    let state = scopes.get(scope);
    if (!state) {
        state = {changesOnly: true, surrounding: false, hiddenKinds: new Set(), revealed: new Map()};
        scopes.set(scope, state);
    }
    return state;
}

/**
 * Forgets a scope's filters and reveals, for a new run of the view it belongs to.
 *
 * @param {string} scope
 */
export function resetDiffState(scope) {
    scopes.delete(scope);
}

/**
 * Brings every diff of a scope under `root` up to date, with its chips and switches.
 *
 * @param {ParentNode} root
 * @param {string} scope
 */
export function paintDiffScope(root, scope) {
    const state = diffState(scope);
    root.querySelectorAll(`[data-diff-scope="${CSS.escape(scope)}"]`).forEach((node) => {
        const element = /** @type {HTMLElement} */ (node);
        if (element.hasAttribute("data-diff")) {
            paintDiff(element, state);
        } else if (element instanceof HTMLInputElement && element.dataset.diffView) {
            element.checked = element.dataset.diffView === "surrounding" ? state.surrounding : state.changesOnly;
        } else if (element.dataset.action === "diff-view.kind") {
            const kind = String(element.dataset.kind || "");
            // A kind with no row chooses nothing, so it shows as an off button, never as pressed.
            const on = kind === "same" ? !state.changesOnly : !state.hiddenKinds.has(kind) && !(element instanceof HTMLButtonElement && element.disabled);
            element.setAttribute("aria-pressed", on ? "true" : "false");
        }
    });
    root.querySelectorAll(`[data-diff-hidden="${CSS.escape(scope)}"]`).forEach((line) => {
        paintHiddenKinds(/** @type {HTMLElement} */ (line), root, scope, state);
    });
}

/**
 * Says how many changed rows the kinds that are off hide, beside the chips and, when they are
 * all hidden, in the diff. A split's parts share their kinds, and each counts its own rows.
 *
 * @param {HTMLElement} line
 * @param {ParentNode} root
 * @param {string} scope
 * @param {DiffState} state
 */
function paintHiddenKinds(line, root, scope, state) {
    const part = line.closest("[data-compare-part]") ?? root;
    const diff = part.querySelector(`[data-diff][data-diff-scope="${CSS.escape(scope)}"]`);
    const changed = /** @type {HTMLElement[]} */ (Array.from(diff?.querySelectorAll(".diff-view__row:not([data-kind='same'])") ?? []));
    const hidden = changed.filter((row) => row.hidden);
    const off = new Set(hidden.flatMap(kindsOf));
    const chips = /** @type {HTMLElement[]} */ (Array.from(part.querySelectorAll(`[data-action="diff-view.kind"][data-diff-scope="${CSS.escape(scope)}"]`)));
    const reasons = chips.filter((chip) => off.has(String(chip.dataset.kind)) && state.hiddenKinds.has(String(chip.dataset.kind)))
        .map((chip) => offReason(String(chip.dataset.label || "")));
    const [one, many] = String(line.dataset.hiddenNoun || "cue|cues").split("|");
    const sentence = hiddenSentence(hidden.length, one, many ?? one, reasons, line.dataset.hiddenAlso);
    paintHiddenLine(line, sentence);
    paintHiddenNote(diff, hidden.length === changed.length ? sentence : "", {after: diff?.querySelector(".diff-view__head")});
}

/** The kinds of a row, of which a note line can have several. @param {HTMLElement} row */
function kindsOf(row) {
    return String(row.dataset.kinds || row.dataset.kind).split(" ");
}

/**
 * Shows the changed rows of the kinds that are on, and the unchanged rows the view asks for,
 * then draws each fold over the unchanged rows that stay hidden.
 *
 * @param {HTMLElement} diff
 * @param {DiffState} state
 */
function paintDiff(diff, state) {
    const rows = /** @type {HTMLElement[]} */ (Array.from(diff.querySelectorAll(".diff-view__row")));
    const shown = state.revealed.get(String(diff.dataset.diffKey || "")) ?? new Set();
    const changedShown = rows.map((row) => row.dataset.kind !== "same"
        && kindsOf(row).some((kind) => !state.hiddenKinds.has(kind)));
    /** @type {Map<string, FoldRun>} */
    const runs = new Map();
    rows.forEach((row, index) => {
        if (row.dataset.kind !== "same") {
            row.hidden = !changedShown[index];
            return;
        }
        const beside = state.surrounding && (changedShown[index - 1] === true || changedShown[index + 1] === true);
        row.hidden = state.changesOnly && !beside && !shown.has(Number(row.dataset.pos));
        const key = String(row.dataset.run || "");
        const run = runs.get(key) ?? {rows: [], firstIndex: index, lastIndex: index};
        run.rows.push(row);
        run.lastIndex = index;
        runs.set(key, run);
    });
    const noun = String(diff.getAttribute("data-fold-noun") || DEFAULT_FOLD_NOUN);
    const restNoun = String(diff.getAttribute("data-fold-rest") || noun);
    diff.querySelectorAll(".diff-view__fold").forEach((node) => {
        const fold = /** @type {HTMLElement} */ (node);
        paintFold(fold, runs.get(String(fold.dataset.fold || "")), rows.length, {noun, restNoun}, state);
    });
}

/**
 * The unchanged rows of one run, in order, and where the run starts and ends among all rows.
 *
 * @typedef {{rows: HTMLElement[], firstIndex: number, lastIndex: number}} FoldRun
 */

/**
 * The rows a fold counts, and the same rows where it names another row before them.
 *
 * @typedef {{noun: string, restNoun: string}} FoldNouns
 */

/**
 * One fold: its count of hidden rows and the buttons that reveal the row next to the change
 * above it and the one next to the change below it. The fold sits where its hidden rows are.
 * The runs are gathered once per paint, so a diff of thousands of rows paints in one pass.
 *
 * @param {HTMLElement} fold
 * @param {FoldRun | undefined} run
 * @param {number} rowCount
 * @param {FoldNouns} nouns
 * @param {DiffState} state
 */
function paintFold(fold, run, rowCount, nouns, state) {
    const hidden = run ? run.rows.filter((row) => row.hidden) : [];
    fold.hidden = !state.changesOnly || hidden.length === 0;
    if (fold.hidden || !run) {
        return;
    }
    hidden[0].before(fold);
    const count = fold.querySelector("[data-fold-count]");
    if (count) {
        count.textContent = foldText(hidden, nouns);
    }
    const top = /** @type {HTMLButtonElement | null} */ (fold.querySelector("[data-edge=\"first\"]"));
    const bottom = /** @type {HTMLButtonElement | null} */ (fold.querySelector("[data-edge=\"last\"]"));
    // A run is bounded by changed rows, so it has one above it unless it opens the diff.
    if (top) {
        top.hidden = run.firstIndex === 0;
        top.setAttribute("aria-label", revealLabel(hidden[0]));
        top.dataset.tooltip = revealLabel(hidden[0]);
    }
    if (bottom) {
        bottom.hidden = run.lastIndex === rowCount - 1 || (hidden.length === 1 && top !== null && !top.hidden);
        bottom.setAttribute("aria-label", revealLabel(hidden[hidden.length - 1]));
        bottom.dataset.tooltip = revealLabel(hidden[hidden.length - 1]);
    }
}

/**
 * What a fold covers. A row with a name of its own, as the track map's General, is named, and the
 * rest are counted after it.
 *
 * @param {HTMLElement[]} hidden
 * @param {FoldNouns} nouns
 * @returns {string}
 */
function foldText(hidden, nouns) {
    const names = hidden.map((row) => String(row.dataset.foldName || "")).filter((name) => name !== "");
    const rest = hidden.length - names.length;
    const [one, many] = (names.length === 0 ? nouns.noun : nouns.restNoun).split("|");
    const counted = rest === 0 ? [] : [countText(rest, one, many ?? one)];
    return names.length === 0 ? counted.join("") : `${joinedList([...names, ...counted])} unchanged`;
}

/**
 * What a reveal button shows: the row's own words when it names them, as a track does, else
 * the number of its first source cue.
 *
 * @param {HTMLElement} row
 * @returns {string}
 */
function revealLabel(row) {
    const own = String(row.dataset.revealLabel || "");
    return own !== "" ? own : `Show line ${row.querySelector(".cue-diff__n")?.textContent?.trim() ?? ""}`;
}

/**
 * Opens or closes the field view under a track row.
 *
 * @param {HTMLElement} element The row's cell or its toggle.
 */
function toggleTrack(element) {
    const row = element.closest(".track-diff__row");
    const fields = row?.querySelector(":scope > .field-diff");
    if (!(row instanceof HTMLElement) || !(fields instanceof HTMLElement)) {
        return;
    }
    fields.hidden = !fields.hidden;
    row.classList.toggle("is-open", !fields.hidden);
    row.querySelectorAll("button.track-diff__toggle").forEach((button) => button.setAttribute("aria-expanded", fields.hidden ? "false" : "true"));
}

/**
 * Shows one part of a split, its track map and its After in the head, and marks it in every
 * part picker of the dialog.
 *
 * @param {HTMLElement} element
 */
function pickPart(element) {
    const root = element.closest(".modal-content") ?? document;
    const part = String(element.dataset.part || "");
    root.querySelectorAll("[data-compare-part]").forEach((node) => {
        /** @type {HTMLElement} */ (node).hidden = /** @type {HTMLElement} */ (node).dataset.comparePart !== part;
    });
    root.querySelectorAll("[data-action=\"diff-view.part\"]").forEach((node) => {
        const on = /** @type {HTMLElement} */ (node).dataset.part === part;
        node.classList.toggle("is-active", on);
        node.setAttribute("aria-pressed", on ? "true" : "false");
    });
}

/**
 * Shows one more hidden row of a fold, next to the change above it or the one below it.
 *
 * @param {HTMLElement} button
 */
function reveal(button) {
    const diff = /** @type {HTMLElement | null} */ (button.closest("[data-diff]"));
    if (!diff) {
        return;
    }
    const run = String(button.dataset.fold || "");
    const hidden = /** @type {HTMLElement[]} */ (Array.from(diff.querySelectorAll(`.diff-view__row[data-run="${CSS.escape(run)}"]`)))
        .filter((row) => row.hidden);
    const row = button.dataset.edge === "last" ? hidden[hidden.length - 1] : hidden[0];
    if (!row) {
        return;
    }
    const state = diffState(String(diff.dataset.diffScope || ""));
    const key = String(diff.dataset.diffKey || "");
    const shown = state.revealed.get(key) ?? new Set();
    shown.add(Number(row.dataset.pos));
    state.revealed.set(key, shown);
    paintDiff(diff, state);
}

registerActions({
    // A diff that arrives on its own, such as a compare, starts its scope afresh and is
    // painted as it lands. Step 2 paints its own diff, so it carries no mount.
    "diff-view.mount": (element) => {
        const scope = String(element.dataset.diffMount || "");
        if (scope !== "") {
            resetDiffState(scope);
            paintDiffScope(element, scope);
        }
    },
    "diff-view.reveal": (element) => reveal(element),
    "diff-view.track": (element) => toggleTrack(element),
    "diff-view.fields": (element) => {
        if (!(element instanceof HTMLInputElement)) {
            return;
        }
        element.closest(".field-diff")?.querySelectorAll(".field-diff__extra").forEach((row) => {
            /** @type {HTMLElement} */ (row).hidden = !element.checked;
        });
    },
    "diff-view.part": (element) => pickPart(element),
    "diff-view.kind": (element) => {
        const scope = String(element.dataset.diffScope || "");
        const state = diffState(scope);
        const kind = String(element.dataset.kind || "");
        if (kind === "same") {
            state.changesOnly = !state.changesOnly;
        } else if (state.hiddenKinds.has(kind)) {
            state.hiddenKinds.delete(kind);
        } else {
            state.hiddenKinds.add(kind);
        }
        paintDiffScope(document, scope);
    },
    "diff-view.show-all": (element) => {
        const scope = String(element.closest("[data-diff-hidden]")?.getAttribute("data-diff-hidden") || "");
        diffState(scope).hiddenKinds.clear();
        paintDiffScope(document, scope);
    },
    "diff-view.view": (element) => {
        if (!(element instanceof HTMLInputElement)) {
            return;
        }
        const scope = String(element.dataset.diffScope || "");
        const state = diffState(scope);
        if (element.dataset.diffView === "surrounding") {
            state.surrounding = element.checked;
        } else {
            state.changesOnly = element.checked;
        }
        paintDiffScope(document, scope);
    },
});
