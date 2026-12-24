/**
 * Mounts an Edit Tracks dialog the way the server sends it: the files as JSON in
 * `script[data-et-files]`, and the file and row templates the list draws them from, with the
 * markup of ctx-dialog-edit-tracks.php trimmed to what the scripts read.
 *
 * `viewsFromMarkup()` reads files written as the rows the dialog used to render, so a test can
 * state its files as markup and mount them as data. A track may also carry a starting state the
 * server never sends, `keep`, `titlePolicy`, and `titleFormat`, which the mount writes to its
 * record as if an edit had made it.
 */
import {fileById, forgetModel} from "app/track-editor-model";
import {mountList, renderList, repaintDrawn} from "app/track-editor-view";

export const FLAGS = ["default", "forced", "enabled", "hearing_impaired", "visual_impaired", "commentary", "original"];

const FLAG_TITLES = {
    default: "Default",
    forced: "Forced",
    enabled: "Enabled",
    hearing_impaired: "Hearing Impaired (SDH)",
    visual_impaired: "Visually Impaired (AD)",
    commentary: "Commentary",
    original: "Original language",
};

export const ICONS = {
    video: "fa-film",
    audio: "fa-volume-high",
    text: "fa-closed-captioning",
    videoClasses: "fa-solid fa-film",
    audioClasses: "fa-solid fa-volume-high",
    textClasses: "fa-solid fa-closed-captioning",
    statusError: "fa-solid fa-circle-exclamation",
    statusWarning: "fa-solid fa-triangle-exclamation",
};

const FILE_TEMPLATE = `
    <template id="et-file-template">
        <div class="et-file">
            <div class="et-file-head">
                <span class="et-file-meta">
                    <label class="et-select et-select--file"><input type="checkbox" class="et-select-check" data-select-file aria-label="Select every track in this file"></label>
                    <span class="et-file-identity">
                        <span class="et-file-icon"></span>
                        <bdi class="et-file-name"></bdi>
                        <span class="state-dot" hidden data-file-changed></span>
                    </span>
                    <span class="et-file-summary"></span>
                    <span class="et-file-selected" hidden></span>
                    <span class="badge badge--sm"></span>
                    <span class="et-file-note"></span>
                </span>
            </div>
            <div data-fast-read hidden><button type="button" data-action="track-editor.read-detailed">Read Detailed MediaInfo</button></div>
            <div class="et-file-callouts" data-file-issues></div>
            <div data-held-edits hidden></div>
            <div data-analysis-region></div>
            <div class="et-tracks"></div>
        </div>
    </template>`;

const ROW_TEMPLATE = `
    <template id="et-track-template" data-icons='${JSON.stringify(ICONS)}'>
        <div class="et-track">
            <span class="et-select-cell"><label class="et-select" data-tooltip="Select for bulk edit"><input type="checkbox" class="et-select-check" data-select aria-label="Select track for bulk edit"></label></span>
            <span class="et-track-name">
                <button class="shared-builder-drag-handle" type="button" draggable="true" aria-label="Drag to reorder" tabindex="-1">drag</button>
                <i class="fa-solid et-type" aria-hidden="true"></i>
                <span class="et-track-label"></span>
                <span class="et-track-issue" role="img" hidden></span>
            </span>
            <span class="et-codec-wrap"><span class="et-codec"></span></span>
            <span class="et-spec"></span>
            <span class="lang-field">
                <input type="text" class="et-input lang-field-input" data-field="language" value="" placeholder="None" size="4" aria-label="Language">
                <span class="lang-field-name" aria-hidden="true"></span>
                <button type="button" class="lang-field-pick" tabindex="-1" aria-label="Pick language"></button>
            </span>
            <span class="et-title-cell">
                <span class="control-affix et-title-box">
                    <input type="text" class="et-input et-title" data-field="title" value="" placeholder="Title">
                    <button type="button" class="control-affix-action et-title-revert" hidden aria-label="Revert the title"></button>
                </span>
                <button type="button" class="btn btn--icon btn--sm et-title-format" aria-haspopup="dialog" aria-expanded="false" aria-label="Title format" data-tooltip="Title format"></button>
            </span>
            <span class="track-flag-group">${FLAGS.map((flag) => `<label class="track-flag" data-tooltip="${FLAG_TITLES[flag]}"><input type="checkbox" aria-label="${FLAG_TITLES[flag]}" data-field="${flag}" data-source-state="unknown" data-edit-decision="leave"></label>`).join("")}</span>
            <span class="et-status">
                <span class="badge et-modified-mark" aria-label="Modified track">Modified</span>
                <span class="badge et-removed-mark" aria-label="Removed track">Removed</span>
                <button type="button" class="et-like-this" aria-haspopup="menu" aria-expanded="false" aria-label="Select similar tracks"></button>
                <input type="checkbox" class="et-keep-input" data-field="keep" checked aria-label="Keep this track">
                <label class="et-keep et-drop" data-tooltip="Remove this track. This rewrites the whole file."></label>
            </span>
        </div>
    </template>`;

/**
 * A track as the server describes it.
 * @param {{id?: number|string, uid?: string, type?: string, codec?: string, language?: string, title?: string,
 *     flags?: Record<string, string>, spec?: string[], tokens?: Record<string, string>, codecRaw?: string}} track
 */
export function trackView({id = 0, uid = "", type = "audio", codec = "AAC", language = "en", title = "", flags = {}, spec = [], tokens = {}, codecRaw = ""}) {
    return {
        id,
        uid,
        type,
        codec,
        codec_raw: codecRaw,
        language,
        title,
        flag_states: Object.fromEntries(FLAGS.map((flag) => [flag, flags[flag] ?? "off"])),
        spec,
        spec_titles: {},
        title_tokens: tokens,
    };
}

/**
 * A file as the server describes it.
 * @param {{id: number|string, tracks?: Array<object>, container?: string, supported?: boolean, converts?: boolean, reason?: string,
 *     path?: string, filename?: string, analysis?: Array<object>, analysisHtml?: string}} file
 */
export function fileView({id, tracks = [], container = "mkv", supported = true, converts = false, reason = "", path = "", filename = "", analysis = [], analysisHtml = ""}) {
    return {
        mediaFileId: String(id),
        path: path || `/tv/E0${id}.${container}`,
        filename: filename || `E0${id}.${container}`,
        container,
        iconHtml: "",
        supported,
        converts,
        reason,
        analysis,
        analysisHtml,
        tracks,
    };
}

/**
 * Reads files written as the rows the dialog used to render: `.et-file` elements with their
 * id, container, and support, each holding `.et-track` rows with their id, uid, type, codec,
 * language and title inputs, and flag inputs that name their source state. A language or
 * title input whose `data-original-*` differs from its value holds an edit, which the record
 * takes, and a file with `hidden` is one the filters hide.
 *
 * @param {string} html @returns {Array<object>}
 */
export function viewsFromMarkup(html) {
    const host = document.createElement("div");
    host.innerHTML = html;
    const files = host.querySelectorAll(".et-file").length > 0
        ? [...host.querySelectorAll(".et-file")]
        : [Object.assign(document.createElement("div"), {innerHTML: html})];
    return files.map((file, index) => ({...fileView({
        id: file.getAttribute("data-media-file-id") ?? String(index + 1),
        container: file.getAttribute("data-container") || "mkv",
        supported: file.getAttribute("data-supported") !== "0",
        converts: file.getAttribute("data-converts") === "1",
        path: file.getAttribute("data-path") || "",
        tracks: [...file.querySelectorAll(".et-track")].map((row) => ({...trackView({
            id: row.getAttribute("data-track-id") ?? 0,
            uid: row.getAttribute("data-track-uid") || "",
            type: row.getAttribute("data-track-type") || "audio",
            codec: row.querySelector(".et-codec")?.textContent?.trim() || "AAC",
            codecRaw: row.getAttribute("data-codec-raw") || "",
            language: row.querySelector('[data-field="language"]')?.getAttribute("data-original-language")
                ?? row.querySelector('[data-field="language"]')?.getAttribute("value") ?? "",
            title: row.querySelector('[data-field="title"]')?.getAttribute("data-original-title")
                ?? row.querySelector('[data-field="title"]')?.getAttribute("value") ?? "",
            flags: Object.fromEntries(FLAGS.map((flag) => {
                const input = row.querySelector(`[data-field="${flag}"]`);
                return [flag, input?.getAttribute("data-source-state") || (input?.hasAttribute("checked") ? "on" : "off")];
            })),
            tokens: {
                codec_display: row.getAttribute("data-codec-display") || "",
                channels: row.getAttribute("data-channels") || "",
            },
        }),
        keep: row.querySelector('[data-field="keep"]')?.hasAttribute("checked") ?? true,
        titlePolicy: row.getAttribute("data-title-policy") || "leave",
        titleFormat: row.getAttribute("data-title-format") || "",
        language_now: row.querySelector('[data-field="language"]')?.getAttribute("value") ?? null,
        title_now: row.querySelector('[data-field="title"]')?.getAttribute("value") ?? null})),
    }), hidden: file.hasAttribute("hidden")}));
}

/**
 * Mounts the dialog on `files`, and draws it.
 *
 * @param {Array<object>|string} files the files as data, or as rows the dialog used to render
 * @param {{before?: string, after?: string, outside?: string, initialIssues?: object}} [parts] markup inside the
 *     list before and after the files, such as the action bar, markup in the modal outside the
 *     list, such as the footer, and the findings the server sent
 * @returns {HTMLElement} the dialog's `#edit-tracks-root`
 */
export function mountDialog(files, parts = {}) {
    forgetModel();
    const views = typeof files === "string" ? viewsFromMarkup(files) : files;
    const anchor = document.getElementById("ctx-dialog-anchor") ?? document.body.appendChild(Object.assign(document.createElement("div"), {id: "ctx-dialog-anchor"}));
    anchor.innerHTML = `
        <div class="modal-content et-modal">
            <div class="et-editor-view has-tracks">
                <div class="et-body-region">
                    <div class="et-body" id="edit-tracks-root" data-scroll-host>${parts.before ?? ""}${parts.after ?? ""}</div>
                </div>
            </div>
            ${parts.outside ?? ""}
            <script type="application/json" data-initial-issues>${JSON.stringify(parts.initialIssues ?? {issues: []})}</script>
            <script type="application/json" data-et-files>${JSON.stringify(views)}</script>
            ${FILE_TEMPLATE}
            ${ROW_TEMPLATE}
        </div>`;
    const root = /** @type {HTMLElement} */ (document.getElementById("edit-tracks-root"));
    mountList(root);
    views.forEach((view) => {
        const file = fileById(view.mediaFileId);
        (view.tracks ?? []).forEach((/** @type {*} */ track, index) => {
            const record = file?.tracks[index];
            if (record) {
                record.keep = track.keep ?? true;
                record.titlePolicy = track.titlePolicy ?? "leave";
                record.titleFormat = track.titleFormat ?? "";
                record.language = track.language_now ?? record.language;
                record.title = track.title_now ?? record.title;
            }
        });
        if (file && view.hidden) {
            file.hidden = true;
        }
    });
    renderList();
    repaintDrawn();
    return root;
}
