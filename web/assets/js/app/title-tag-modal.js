/**
 * The media page's title tag editor: its token pickers, and the create-tag dialog beside it.
 *
 * The editor has a picker for this library and one per app section, built by
 * `app/title-tag-app-sections`. A tag created in the dialog joins the open editor already
 * selected, so Save Tags applies it with whatever else was picked and not yet saved.
 * `title-tag-panel.js` opens the editor and calls both exports.
 *
 * Hide on This Title and Show here answer with the editor again, and a Save an app refused
 * does too. What the person staged and had not saved is staged again on the new editor.
 */

import {requestJson} from "app/json-request";
import {extractErrorMessage, isolate} from "app/core";
import {joinedList} from "app/list-words";
import {closeModal, openModal, setModalMessageEl, wireModalBackdropClose} from "app/settings-editor-core";
import {bindColorPopover, colorCssValue, renderColorPopoverBody} from "app/color-picker";
import {csrfToken} from "app/csrf";
import {holdCommitUntilChanged} from "app/dialog-commit";
import {isOwnHtmxRequest} from "app/htmx-origin";
import {initIconPicker} from "app/icon-picker";
import {setInlineStatus} from "app/inline-status";
import {buildTagChip} from "app/tag-chip";
import {createTagTokenPicker} from "app/tag-token-picker";
import {appTagChangesValue, createAppTagSection} from "app/title-tag-app-sections";

/** The palette color a new tag starts on, a token rather than a hex value. */
const DEFAULT_TAG_COLOR = "style-violet";

let modalBound = false;

/**
 * @typedef {import("app/title-tag-app-sections").AppTagChange} AppTagChange
 * @typedef {{add: number[], remove: number[], apps: AppTagChange[]}} StagedEdit
 */

/**
 * The open editor: its pickers, the options this library's picker was built from and the
 * manual tags the title had when it opened.
 *
 * @type {{picker: import("app/tag-token-picker").TagTokenPicker,
 *         options: Array<{id: number, label: string, color: string, icon: string}>,
 *         saved: number[],
 *         sections: import("app/title-tag-app-sections").AppTagSection[],
 *         sync: () => void}|null}
 */
let titleTagEditor = null;

/**
 * What was staged when a request that answers with a new editor went out, staged again on it.
 * @type {StagedEdit|null}
 */
let carried = null;

/**
 * Reads the JSON the editor partial emits beside the picker, or null.
 * @param {string} id
 * @returns {*}
 */
function readFeed(id) {
    const node = document.getElementById(id);
    if (!node || !node.textContent) {
        return null;
    }
    try {
        return JSON.parse(node.textContent);
    } catch {
        return null;
    }
}

/**
 * Posts a rule exclusion and swaps the answer into the strip it names.
 * @param {string} endpoint
 * @param {string} target
 * @param {Record<string, string>} values
 */
function postExclusion(endpoint, target, values) {
    const htmx = /** @type {any} */ (window).htmx;
    if (!htmx || typeof htmx.ajax !== "function") {
        return;
    }
    htmx.ajax("POST", endpoint, {
        target: target,
        swap: "outerHTML",
        values: Object.assign({_csrf: csrfToken()}, values),
    });
}

/**
 * Builds the token pickers inside the editor dialog from the payload the partial emits.
 *
 * It runs on every swap into the dialog mount, because the panel is fetched again on every
 * row click, so the previous pickers are destroyed first.
 */
export function initTitleTagEditorPicker() {
    const host = document.getElementById("title-tag-editor-picker");
    const config = readFeed("title-tag-editor-config");
    titleTagEditor?.picker.destroy();
    titleTagEditor?.sections.forEach((section) => section.destroy());
    titleTagEditor = null;
    const staged = carried;
    carried = null;
    if (!host || !config || typeof config !== "object") {
        return;
    }

    const options = Array.isArray(config.options) ? config.options : [];
    const locked = (Array.isArray(config.locked) ? config.locked : []).map((entry) => {
        // Only a tag a rule alone assigned can be excluded for one title. An app's tag is
        // whatever the app says, and a tag several sources assign stays while any of them
        // does, so those tokens get no remove control rather than one that does nothing.
        const ruleId = Number(entry.rule_id || 0);
        const origin = typeof entry.origin === "string" && entry.origin !== "" ? entry.origin : null;
        return {
            id: Number(entry.id),
            reason: String(entry.reason || ""),
            origin,
            originLabel: String(entry.origin_label || ""),
            onRemove: ruleId > 0 && origin === "rule"
                ? () => postExclusion(String(config.exclude_url || ""), "#" + String(config.target || "").replace(/^#/, ""), {rule_id: String(ruleId)})
                : undefined,
        };
    });

    const form = host.closest("form");
    const dialog = host.closest(".title-tag-dialog-backdrop") || document;
    const sourcesHost = dialog.querySelector("[data-title-tag-sources]");
    const laterSourcesHost = dialog.querySelector("[data-title-tag-sources-after]");
    const saved = Array.isArray(config.selected) ? config.selected.map(Number) : [];
    const payload = appTagChangesField(form);
    const moveStatus = document.createElement("div");
    moveStatus.setAttribute("role", "status");
    // Under the add row rather than inside it, where it would sit beside New Tag.
    (host.closest(".title-tag-editor-add") || host).after(moveStatus);
    /** @type {import("app/title-tag-app-sections").AppTagSection[]} */
    const sections = [];
    /** @type {Array<{id: number, label: string}>} */
    let moves = [];
    const sync = () => {
        if (payload) {
            payload.value = appTagChangesValue(sections);
        }
        setInlineStatus(moveStatus, moveNotice(moves, sections), {});
        moveStatus.classList.add("inline-status--sm");
    };
    let previous = saved;
    /** @type {import("app/tag-token-picker").TagTokenPicker} */
    const picker = createTagTokenPicker({
        host: host,
        name: String(config.name || "tag_ids[]"),
        options: options,
        selected: saved,
        locked: locked,
        showPlaceholderWithTags: true,
        separateSearch: true,
        sections: sourcesHost instanceof HTMLElement
            ? {host: sourcesHost, after: laterSourcesHost instanceof HTMLElement ? laterSourcesHost : undefined}
            : undefined,
        placeholder: "Search tags to add…",
        sectionTitle: typeof config.section_title === "string" ? config.section_title : undefined,
        onChange: () => {
            const picked = picker.getSelected().filter((id) => !previous.includes(id) && !saved.includes(id));
            const moved = moveToApps(picked, sections);
            if (moved.length > 0) {
                picker.setSelected(picker.getSelected().filter((id) => !moved.includes(id)));
                moves = [...moves.filter((move) => !moved.includes(move.id)),
                    ...moved.map((id) => ({id, label: options.find((option) => Number(option.id) === id)?.label || ""}))];
            }
            previous = picker.getSelected();
            sync();
        },
    });
    // A section offers a typed tag here as that tag, and counts the title as one the tag's
    // new link reaches unless the title has the tag already.
    const library = {tags: options, has: [...saved, ...locked.map((entry) => Number(entry.id))]};
    (Array.isArray(config.connections) ? config.connections : []).forEach((section) => {
        const root = dialog.querySelector(`[data-app-tag-section="${Number(section.connection_id)}"]`);
        if (root instanceof HTMLElement) {
            sections.push(createAppTagSection(section, root, sync, library));
        }
    });
    titleTagEditor = {options, picker, saved, sections, sync};
    sync();

    // The saved state is the commit's baseline, so what is staged again below enables Save.
    if (form instanceof HTMLFormElement) {
        holdCommitUntilChanged(form);
    }
    restage(staged);
    restage(failedWrites(config.results, sections));
    bindEditorControls(dialog instanceof HTMLElement ? dialog : null, config);
}

/**
 * The hidden field Save posts the app sections' changes in, added to the form once.
 * @param {HTMLFormElement|null} form
 * @returns {HTMLInputElement|null}
 */
function appTagChangesField(form) {
    if (!form) {
        return null;
    }
    const existing = form.querySelector('input[name="app_tag_changes"]');
    if (existing instanceof HTMLInputElement) {
        return existing;
    }
    const input = document.createElement("input");
    input.type = "hidden";
    input.name = "app_tag_changes";
    form.appendChild(input);
    return input;
}

/**
 * Moves each tag picked in this library that has a Both Ways link to a reaching app into that
 * app's section, so Save writes it there rather than adding a manual tag. A link whose app tag
 * is in no catalog yet, as a Plex label no item carries, moves the pick as well.
 *
 * @param {number[]} picked
 * @param {import("app/title-tag-app-sections").AppTagSection[]} sections
 * @returns {number[]} the tags that moved
 */
export function moveToApps(picked, sections) {
    return picked.filter((id) => {
        const targets = sections.filter((section) => section.bothWaysValue(id) !== null);
        targets.forEach((section) => section.select(/** @type {string} */ (section.bothWaysValue(id))));
        return targets.length > 0;
    });
}

/**
 * Says where each moved tag went, for the moves whose token is still staged in its section.
 *
 * @param {Array<{id: number, label: string}>} moves
 * @param {import("app/title-tag-app-sections").AppTagSection[]} sections
 * @returns {string}
 */
function moveNotice(moves, sections) {
    return moves.map((move) => {
        const names = sections.filter((section) => section.adds(section.bothWaysValue(move.id) ?? ""))
            .map((section) => section.name());
        return names.length === 0 ? "" : `Save adds ${isolate(move.label)} to ${joinedList(names.map(isolate))}, because its link there runs both ways.`;
    }).filter((line) => line !== "").join("\n");
}

/**
 * What the person had staged and not saved, as changes against the editor's saved state.
 * @returns {StagedEdit|null}
 */
function stagedEdit() {
    if (!titleTagEditor) {
        return null;
    }
    const now = titleTagEditor.picker.getSelected();
    const saved = titleTagEditor.saved;
    return {
        add: now.filter((id) => !saved.includes(id)),
        remove: saved.filter((id) => !now.includes(id)),
        apps: titleTagEditor.sections.map((section) => section.change()),
    };
}

/**
 * Stages a set of changes on the open editor. A tag or a connection the new editor no longer
 * offers is skipped.
 * @param {StagedEdit|null} staged
 */
function restage(staged) {
    if (!staged || !titleTagEditor) {
        return;
    }
    const editor = titleTagEditor;
    const offered = new Set(editor.options.map((option) => Number(option.id)));
    const library = editor.picker.getSelected().filter((id) => !staged.remove.includes(id))
        .concat(staged.add.filter((id) => offered.has(id)));
    editor.picker.setSelected(library);
    staged.apps.forEach((change) => {
        editor.sections.find((section) => section.connectionId === Number(change.connection_id))?.stage(change);
    });
    editor.sync();
}

/**
 * Each write a Save could not make, as a change to stage again, so the person's choice stays
 * in the editor that shows the saved state. A reverted write is not staged, because the app
 * holds what it chose and the result line says why.
 *
 * @param {*} results
 * @param {import("app/title-tag-app-sections").AppTagSection[]} sections
 * @returns {StagedEdit}
 */
export function failedWrites(results, sections) {
    /** @type {Map<number, AppTagChange>} */
    const byConnection = new Map();
    (Array.isArray(results) ? results : []).filter((write) => write.status === "failed").forEach((write) => {
        const id = Number(write.connection_id);
        if (!sections.some((section) => section.connectionId === id)) {
            return;
        }
        const change = byConnection.get(id) || {connection_id: id, add: [], remove: [], create: []};
        const key = String(write.tag_key || "");
        if (write.operation === "remove") {
            change.remove.push(key);
        } else if (Number(write.sent_tag_id) > 0) {
            change.send = [...(change.send || []), Number(write.sent_tag_id)];
        } else if (write.created) {
            change.create.push(String(write.typed_name || write.tag_label || ""));
        } else {
            change.add.push(key);
        }
        byConnection.set(id, change);
    });

    return {add: [], remove: [], apps: [...byConnection.values()]};
}

/**
 * Wires the controls inside the editor that the server renders or a section builds: Show
 * here, Hide on This Title and Add Again. Each editor is a new element, so it is wired once.
 *
 * @param {Element|null} dialog
 * @param {Record<string, *>} config
 */
function bindEditorControls(dialog, config) {
    if (!(dialog instanceof HTMLElement)) {
        return;
    }
    dialog.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        const show = target?.closest("[data-app-tag-show]");
        const hide = target?.closest("[data-app-tag-hide]");
        const readd = target?.closest("[data-app-tag-readd]");
        if (show instanceof HTMLElement) {
            const section = sectionOf(show);
            postVisibility(String(config.show_url || ""), String(config.dialog_target || ""), show.dataset.appTagShow || "",
                (message) => section?.showError(message || `Could not show ${show.dataset.appTagLabel || "the tag"} here.`));
        } else if (hide instanceof HTMLElement) {
            const status = hideStatus(hide);
            postVisibility(String(config.hide_url || ""), String(config.dialog_target || ""), hide.dataset.appTagHide || "",
                (message) => setInlineStatus(status, message || "Could not hide the tag on this title.", {tone: "error"}));
        } else if (readd instanceof HTMLElement) {
            sectionOf(readd)?.stage({add: [readd.dataset.appTagReadd || ""]});
        }
    });
}

/**
 * The section a control sits in.
 * @param {Element} control
 */
function sectionOf(control) {
    const id = Number(control.closest("[data-app-tag-section]")?.getAttribute("data-app-tag-section") || 0);
    return titleTagEditor?.sections.find((section) => section.connectionId === id) || null;
}

/**
 * The line at the foot of a result that says why its Hide on This Title failed.
 * @param {HTMLElement} button
 * @returns {HTMLElement}
 */
function hideStatus(button) {
    const body = button.closest(".callout-body") || /** @type {HTMLElement} */ (button.parentElement);
    const existing = body.querySelector("[data-app-tag-hide-status]");
    if (existing instanceof HTMLElement) {
        return existing;
    }
    const line = document.createElement("div");
    line.setAttribute("data-app-tag-hide-status", "");
    line.setAttribute("role", "alert");
    line.classList.add("inline-status--sm");
    body.appendChild(line);
    return line;
}

/**
 * Posts a hide or a show of one link on the title, which answers with the editor again.
 *
 * A refusal is kept in view. Show here deletes the hide before it pulls the title, so a failed
 * pull leaves the tag shown here and only the error says the pull did not run.
 *
 * @param {string} endpoint
 * @param {string} target
 * @param {string} mappingId
 * @param {(message: string) => void} onError
 */
function postVisibility(endpoint, target, mappingId, onError) {
    const htmx = /** @type {any} */ (window).htmx;
    const mount = target === "" ? null : document.querySelector(target);
    if (!htmx || typeof htmx.ajax !== "function" || !(mount instanceof HTMLElement) || endpoint === "" || mappingId === "") {
        return;
    }
    carried = stagedEdit();
    /** @param {Event} event */
    const settle = (event) => {
        if (!isOwnHtmxRequest(mount, event)) {
            return;
        }
        mount.removeEventListener("htmx:afterRequest", settle);
        carried = null;
        const detail = /** @type {{xhr?: XMLHttpRequest}} */ (/** @type {CustomEvent} */ (event).detail || {});
        const status = detail.xhr ? detail.xhr.status : 0;
        if (status < 200 || status >= 300) {
            onError(responseText(detail.xhr));
        }
    };
    mount.addEventListener("htmx:afterRequest", settle);
    htmx.ajax("POST", endpoint, {
        target: target,
        swap: "innerHTML",
        values: {_csrf: csrfToken(), mapping_id: mappingId},
    });
}

/**
 * Says in the editor's footer why the server refused a Save, which htmx does not swap.
 * @param {HTMLFormElement} form
 * @param {XMLHttpRequest|undefined} xhr
 */
export function showSaveRefusal(form, xhr) {
    const line = form.querySelector("[data-title-tag-save-status]");
    setInlineStatus(line, responseText(xhr) || "Could not save the tags.", {tone: "error"});
}

/**
 * The text of a refusal, which the endpoint renders as an empty-state line.
 * @param {XMLHttpRequest|undefined} xhr
 * @returns {string}
 */
function responseText(xhr) {
    const body = xhr && typeof xhr.responseText === "string" ? xhr.responseText : "";
    if (body === "") {
        return "";
    }
    return (new DOMParser().parseFromString(body, "text/html").body.textContent || "").trim();
}

/**
 * Adds a newly created tag to the open editor, already selected.
 * @param {{id?: number, label?: string, color?: string|null, icon?: string|null}} tag
 */
function insertCreatedTag(tag) {
    if (!titleTagEditor || !tag.id || !tag.label) {
        return;
    }
    document.querySelector(".title-tag-dialog-backdrop [data-title-tag-empty]")?.remove();
    titleTagEditor.options = titleTagEditor.options.concat([{
        id: Number(tag.id),
        label: String(tag.label),
        color: String(tag.color || ""),
        icon: String(tag.icon || ""),
    }]);
    titleTagEditor.picker.setOptions(titleTagEditor.options, titleTagEditor.picker.getSelected().concat([Number(tag.id)]));
}

/** Mirrors the dialog's label, color and icon into its preview chip and color button. */
function syncTagPreview() {
    const preview = document.getElementById("ttag-tag-preview");
    if (!preview) {
        return;
    }
    const label = /** @type {HTMLInputElement|null} */ (document.getElementById("ttag-tag-label"));
    const color = /** @type {HTMLInputElement|null} */ (document.getElementById("ttag-tag-color"));
    const icon = /** @type {HTMLInputElement|null} */ (document.getElementById("ttag-tag-icon"));
    // The chip is replaced rather than repainted, because the chip builder is its one writer.
    // It keeps its id, so the next keystroke finds it again.
    const fresh = buildTagChip({
        label: (label?.value || "").trim() || "Preview",
        color: color?.value || "",
        icon: (icon?.value || "").trim(),
        extraClass: "ttag-tag-preview",
    });
    fresh.id = "ttag-tag-preview";
    preview.replaceWith(fresh);
    const symbol = document.getElementById("ttag-color-trigger-symbol");
    if (symbol) {
        symbol.style.color = colorCssValue(color?.value || "") || "";
    }
}

/** Opens the dialog on an empty new tag. */
function openTagModal() {
    const modal = document.getElementById("ttag-tag-modal");
    if (!modal) {
        return;
    }
    ["ttag-tag-id", "ttag-tag-label", "ttag-tag-description", "ttag-tag-icon"].forEach((id) => {
        const input = /** @type {HTMLInputElement|null} */ (document.getElementById(id));
        if (input) {
            input.value = "";
        }
    });
    const color = /** @type {HTMLInputElement|null} */ (document.getElementById("ttag-tag-color"));
    if (color) {
        color.value = DEFAULT_TAG_COLOR;
    }
    document.getElementById("ttag-tag-icon")?.dispatchEvent(new Event("input", {bubbles: true}));
    syncTagPreview();
    setModalMessageEl(modal.querySelector("[data-ttag-message]"), "", "");
    openModal(modal);
}

/**
 * Saves the dialog as JSON and folds the tag into the open editor.
 * @param {HTMLFormElement} form
 * @param {HTMLElement} modal
 * @returns {Promise<void>}
 */
async function submitTagForm(form, modal) {
    const submit = /** @type {HTMLButtonElement|null} */ (form.querySelector('button[type="submit"]'));
    const message = modal.querySelector("[data-ttag-message]");
    if (submit) {
        submit.disabled = true;
    }
    setModalMessageEl(message, "", "");
    const response = await requestJson(form.action, {headers: {Accept: "application/json"}, form: new FormData(form)});
    try {
        const payload = response.data;
        if (!response.ok || !payload?.ok) {
            setModalMessageEl(message, extractErrorMessage(payload, "Could not save the tag."), "error");
            return;
        }
        insertCreatedTag(payload?.data?.tag || {});
        closeModal(modal);
    } catch {
        setModalMessageEl(message, "Could not save the tag.", "error");
    } finally {
        if (submit) {
            submit.disabled = false;
        }
    }
}

/** Wires the dialog's color popover. */
function initTagColorPicker() {
    const trigger = document.getElementById("ttag-color-trigger");
    const popover = document.getElementById("ttag-color-popover");
    const input = /** @type {HTMLInputElement|null} */ (document.getElementById("ttag-tag-color"));
    if (!trigger || !popover || !input) {
        return;
    }
    popover.innerHTML = renderColorPopoverBody();
    const picker = bindColorPopover({
        popover: popover,
        getValue: () => input.value,
        onChange: (color) => {
            input.value = color;
            syncTagPreview();
        },
    });
    trigger.addEventListener("click", () => {
        if (popover.hidden) {
            picker.open(trigger);
        } else {
            picker.close();
        }
    });
}

/** Wires the create-tag dialog on the page that hosts it, once. */
export function initSharedTitleTagModal() {
    const modal = document.getElementById("ttag-tag-modal");
    if (!modal || modalBound) {
        return;
    }
    modalBound = true;

    ["ttag-tag-label", "ttag-tag-icon"].forEach((id) => document.getElementById(id)?.addEventListener("input", syncTagPreview));
    const iconTrigger = document.getElementById("ttag-icon-more");
    const iconInput = /** @type {HTMLInputElement|null} */ (document.getElementById("ttag-tag-icon"));
    const quickPicks = document.getElementById("ttag-icon-quick-picks");
    if (iconTrigger && iconInput && quickPicks) {
        initIconPicker({
            trigger: iconTrigger,
            valueInput: iconInput,
            profile: "font-awesome-solid",
            inlineQuickPickRoot: quickPicks,
            groupResults: false,
            allowEmpty: true,
            onCommit: syncTagPreview,
        });
    }
    initTagColorPicker();

    modal.querySelectorAll("[data-ttag-close]").forEach((button) => button.addEventListener("click", () => closeModal(modal)));
    wireModalBackdropClose(modal, () => closeModal(modal));
    document.body.addEventListener("click", (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest("[data-ttag-new-tag]")) {
            openTagModal();
        }
    });
    const form = /** @type {HTMLFormElement|null} */ (modal.querySelector("[data-ttag-media-tag-form]"));
    form?.addEventListener("submit", (event) => {
        event.preventDefault();
        void submitTagForm(form, modal);
    });
}
