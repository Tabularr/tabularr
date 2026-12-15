/**
 * A small Edit Subtitles modal in the shape the server renders, for the subtitle manager's
 * tests. S01E01 holds an external SRT and two embedded tracks, one of them image-based.
 * S01E02 holds one embedded French track and a `+1` menu for one more.
 */

/**
 * @param {{id: string, key: string, origin: string, language: string, label: string, refuse?: string, converts?: string, image?: boolean}} track
 */
function trackRow(track) {
    return `<div class="sm-row sm-row-track${track.image ? ' is-image' : ''}" role="treeitem" aria-level="2" aria-checked="false" tabindex="-1"
        data-source="${track.id}" data-key="${track.key}" data-origin="${track.origin}" data-language="${track.language}"
        data-label="${track.label}" data-refuse="${track.refuse ?? ''}"${track.converts ? ` data-converts="${track.converts}"` : ''} data-action="subtitles.focus-track">
        <label class="checkbox-hit-area"><input type="checkbox" class="sm-check" tabindex="-1" data-action-change="subtitles.check-track"></label><span></span>
        <span class="sm-nm">${track.label}</span></div>`;
}

/** @param {string} id @param {string} language @param {string} kind */
function chip(id, language, kind) {
    return `<button type="button" class="sm-lc sm-lc--${kind}" data-source="${id}" data-action="subtitles.check-chip">${language}</button>`;
}

export const KEYS = {
    external: "external:1:/tv/Show/Show - S01E01.en.srt",
    embedded: "embedded:1:uid:333",
    image: "embedded:1:uid:555",
    french: "embedded:2:uid:777",
    german: "embedded:2:uid:888",
};

/** @param {{collapsed?: boolean, imageShown?: boolean, language?: string, opened?: string, openSpeed?: string, openOffset?: string, strip?: string}} [options] */
export function modalHtml(options = {}) {
    return `<div class="modal-backdrop">
    <div class="modal-content sm-modal" id="subtitle-manager" data-scope="folder_path=%2Ftv%2FShow"${options.openSpeed ? ` data-open-speed="${options.openSpeed}"` : ""}${options.openOffset !== undefined ? ` data-open-offset="${options.openOffset}"` : ""} data-on-mount="subtitles.mount">${options.strip ?? ""}
        <div class="sm-heading" data-step1><div class="sm-status" data-subtitle-status>Nothing selected</div></div>
        <div class="sm-heading" data-step-slot="header" hidden></div>
        <div class="modal-body sm-body${options.collapsed ? " is-preview-collapsed" : ""}" data-subtitle-body data-step1>
            <div class="sm-tree-pane">
                <input type="file" data-subtitle-file-input data-action-change="subtitles.received">
                <div class="sm-tools">
                    <input type="search" class="search-field-input" data-action-input="subtitles.filter-text">
                    <button class="chip chip--sm" aria-pressed="true" data-kind="external" data-action="subtitles.toggle-kind">External <b class="chip__count"></b></button>
                    <button class="chip chip--sm" aria-pressed="true" data-kind="embedded" data-action="subtitles.toggle-kind">Embedded <b class="chip__count"></b></button>
                    <button class="chip chip--sm" aria-pressed="${options.imageShown ? "true" : "false"}" data-kind="image_based" data-action="subtitles.toggle-kind">Image-based <b class="chip__count"></b></button>
                    <div class="sm-language" data-action-change="subtitles.language"><input type="hidden" name="language" value=""></div>
                    <div class="hidden-line" data-subtitle-hidden hidden><span role="status" data-hidden-text></span>
                        <button data-action="subtitles.show-all">Show All</button></div>
                    <span class="sm-columns"><button data-action="subtitles.open-columns">Columns</button>
                        <span class="menu menu--sm sm-menu" role="menu" hidden>
                            <button class="menu-item" role="menuitemcheckbox" aria-checked="true" data-column="language" data-action="subtitles.toggle-column">Language</button>
                            <button class="menu-item" role="menuitemcheckbox" aria-checked="true" data-column="flags" data-action="subtitles.toggle-column">Flags</button>
                        </span></span>
                </div>
                <div class="sm-tree" data-subtitle-tree data-language="${options.language ?? ""}" data-opened="${options.opened ?? ""}" data-on-mount="subtitles.mount-tree">
                    <div class="list-head list-head--sm sm-tree-head"><label class="checkbox-hit-area"><input type="checkbox" class="sm-check" data-action-change="subtitles.check-all"></label></div>
                    <div class="sm-video is-open" data-video-block data-video-id="1" data-details="read" data-refusals='["Image-based subtitles have no text.","An embedded SRT track has no other format to convert to.","This track is already in its video."]'>
                        <div class="sm-row sm-row-video" role="treeitem" aria-level="1" aria-checked="false" tabindex="-1" aria-expanded="true">
                            <label class="checkbox-hit-area"><input type="checkbox" class="sm-check" data-action-change="subtitles.check-video"></label>
                            <button class="sm-chev" data-action="subtitles.toggle-video"></button>
                            <span class="sm-vn" title="Show - S01E01 - Pilot.mkv"><span class="sm-ep">S01E01</span><span class="sm-ttl">Pilot</span></span>
                            <span class="sm-chips">${chip("1-a", "en", "external")}${chip("1-b", "en", "embedded")}${chip("1-c", "en", "embedded")}</span>
                            <span class="sm-stt">3 subtitles</span>
                        </div>
                        <div class="sm-tracks">
                            ${trackRow({id: "1-a", key: KEYS.external, origin: "external", language: "en", label: "S01E01 .en.srt"})}
                            ${trackRow({id: "1-b", key: KEYS.embedded, origin: "embedded", language: "en", label: "S01E01 Track 3", refuse: "convert:1 embed:2"})}
                            ${trackRow({id: "1-c", key: KEYS.image, origin: "embedded", language: "en", label: "S01E01 Track 5", refuse: "clean:0 fix:0 convert:0 embed:2", image: true})}
                        </div>
                    </div>
                    <div class="sm-video" data-video-block data-video-id="2" data-details="none" data-refusals='["This track is already in its video."]'>
                        <div class="sm-row sm-row-video" role="treeitem" aria-level="1" aria-checked="false" tabindex="-1" aria-expanded="false">
                            <input type="checkbox" class="sm-check" data-action-change="subtitles.check-video">
                            <button class="sm-chev" data-action="subtitles.toggle-video"></button>
                            <span class="sm-vn" title="Show - S01E02 - Low Water.mkv"><span class="sm-ep">S01E02</span><span class="sm-ttl">Low Water</span></span>
                            <span class="sm-chips">${chip("2-a", "fr", "embedded")}<span class="sm-more"><button class="sm-lc sm-lc--more" aria-expanded="false" data-action="subtitles.open-more">+1</button>
                                <span class="menu menu--sm sm-menu" role="menu" hidden><button class="menu-item" role="menuitemcheckbox" aria-checked="false" data-source="2-b" data-action="subtitles.check-chip">de</button></span></span></span>
                            <span class="sm-stt">2 subtitles</span>
                        </div>
                        <div class="sm-tracks" hidden>
                            ${trackRow({id: "2-a", key: KEYS.french, origin: "embedded", language: "fr", label: "S01E02 Track 3", refuse: "embed:0"})}
                            ${trackRow({id: "2-b", key: KEYS.german, origin: "embedded", language: "de", label: "S01E02 Track 4", refuse: "embed:0"})}
                        </div>
                    </div>
                    <p data-subtitle-filter-empty hidden>No file matches the search.</p>
                </div>
                <div class="sm-received" data-subtitle-received hidden></div>
                <p class="sm-select-hint" data-subtitle-select-hint>Select a subtitle to use an action.</p>
                <div class="sm-select-bar">
                    <span data-subtitle-sum>Nothing selected</span>
                    <button data-action="subtitles.clear" disabled>Clear</button>
                    <button class="sm-action" disabled data-subtitle-action="name" data-label="Label" data-verb="labeled" data-step-ready="1" data-action="subtitles.run-action">Name <span data-subtitle-part hidden></span></button>
                    <button class="sm-action" disabled data-subtitle-action="clean" data-label="Clean" data-verb="cleaned" data-action="subtitles.run-action">Clean <span data-subtitle-part hidden></span></button>
                    <span class="sm-bar-more"><button disabled aria-expanded="false" data-subtitle-more data-action="subtitles.open-bar-more">More</button>
                        <span class="menu menu--sm sm-menu" role="menu" hidden>
                            <button class="menu-item" role="menuitem" disabled data-subtitle-action="convert" data-label="Convert" data-verb="converted" data-step-ready="1" data-action="subtitles.run-action">Convert <span data-subtitle-part hidden></span></button>
                            <button class="menu-item" role="menuitem" disabled data-subtitle-action="extract" data-label="Extract" data-verb="extracted" data-step-ready="1" data-action="subtitles.run-action">Extract <span data-subtitle-part hidden></span></button>
                            <button class="menu-item" role="menuitem" disabled data-subtitle-action="embed" data-label="Embed into the video" data-verb="embedded" data-step-ready="1" data-action="subtitles.run-action">Embed <span data-subtitle-part hidden></span></button>
                            <button class="menu-item menu-item--danger" role="menuitem" disabled data-subtitle-action="trash" data-label="Move to Trash" data-verb="moved to the trash" data-step-ready="1" data-action="subtitles.run-action">Move to Trash <span data-subtitle-part hidden></span></button>
                        </span></span>
                </div>
            </div>
            <section class="sm-preview">
                <button data-action="subtitles.toggle-preview">Show</button>
                <div class="sm-preview-body" id="subtitle-preview" data-preview-url="/partials/subtitles/preview">
                    <span data-subtitle-preview-message>Click a subtitle to see its cues.</span>
                </div>
                <template data-subtitle-preview-empty><span data-subtitle-preview-message>Click a subtitle to see its cues.</span></template>
            </section>
        </div>
        <div class="modal-body" data-step-slot="body" hidden></div>
        <div class="modal-footer">
            <div data-step1><span data-subtitle-note><span data-subtitle-note-text>Pick subtitles.</span>
                <button data-action="subtitles.refresh" data-subtitle-refresh hidden>Refresh</button></span></div>
            <div data-step-slot="footer" hidden></div>
        </div>
        <div id="subtitle-tree-region"></div>
    </div>
</div>`;
}

/** Puts the modal in the page and runs its mount actions, as a settled swap does. */
export function mountModal(options = {}) {
    const anchor = document.createElement("div");
    anchor.id = "ctx-dialog-anchor";
    anchor.innerHTML = modalHtml(options);
    document.body.appendChild(anchor);
    anchor.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: true}));
    return /** @type {HTMLElement} */ (document.getElementById("subtitle-manager"));
}
