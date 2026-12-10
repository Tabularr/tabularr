/**
 * The shared icon picker behind the style decorations, the title tags and the favorites.
 *
 * This module owns the popover's behavior and its accessibility. A provider owns the
 * searchable icon data, and the surface that hosts the picker owns persistence and the
 * previews around it.
 */

import {formatCount} from "app/count-formatter";
import {
    FONT_AWESOME_SOLID_ICON_COUNT,
    FONT_AWESOME_QUICK_ICONS,
    fontAwesomeIconLabel,
    fontAwesomeClass,
    isFontAwesomeSolidIcon,
    searchFontAwesomeIcons,
    searchRecommendedIcons,
} from "app/font-awesome-icons";
import {
    ICONIFY_PREFIX_LABELS,
    iconifyPreviewIsUnavailable,
    iconifySpec,
    iconifySvgUrl,
    searchIconifyWithSynonyms,
} from "app/icon-picker-iconify";
import {advancedIconError} from "app/icon-picker-validation";
import {automaticIcon, automaticSampleHtml, searchAutomaticIcons} from "app/automatic-icons";
import {escapeHtml} from "app/core";
import {openMenu} from "app/menu-controller";
import {inlineStatusHtml, setInlineStatus} from "app/inline-status";
import {emptyLineHtml, loadingStateHtml} from "app/empty-state";
import {searchFieldHtml} from "app/search-field";
import {flagImageUrl, searchUtfSymbols} from "app/utf-symbols";

/**
 * The neutral glyph for a value with no icon.
 *
 * It is exported so a trigger the server renders, such as the style builder's row template,
 * draws the placeholder the picker falls back to rather than a second spelling.
 *
 * @type {string}
 */
export const ICON_PICKER_EMPTY_PREVIEW =
    '<span class="icon-picker-empty-glyph" aria-hidden="true">◇</span>';

const SEARCH_LIMIT = 256;
const RECENT_LIMIT = 8;
const ICONIFY_DEBOUNCE_MS = 300;

// The three sentences the Icon library tab says about the network, and the only place in
// the app that mentions one. Recommended and Symbols are on this machine, so they are named
// here rather than left for a reader to infer from a tab that works.
const ICONIFY_NEEDS_NETWORK =
    "The icon library is fetched from the internet. Recommended and Symbols work without one.";
const ICONIFY_UNREACHABLE =
    "The icon library is unreachable, so there is nothing to search. "
    + "Recommended and Symbols work without an internet connection.";
const ICONIFY_PREVIEWS_UNAVAILABLE =
    "These icons were found earlier and cannot be drawn without an internet connection.";

/**
 * The sentence above Icon library results that a word's synonyms added to.
 *
 * @param {string} word the typed word, without the collection prefix that narrows the search
 * @param {string[]} synonyms
 * @returns {string}
 */
function iconifySynonymsHint(word, synonyms) {
    return "Few icons match “" + word + "”, so the icons that match "
        + new Intl.ListFormat("en", {style: "long", type: "conjunction"}).format(synonyms)
        + " follow them.";
}

/** @type {string[]} */
let recentSpecs = [];
let pickerSequence = 0;
const pickerMemory = {
    style: {tab: "recommended", queries: {}},
    "font-awesome-solid": {tab: "recommended", queries: {}},
};

/**
 * @typedef {Object} IconPickerConfig
 * @property {HTMLElement} trigger
 * @property {HTMLInputElement} valueInput
 * @property {"style" | "font-awesome-solid"} profile
 * @property {HTMLElement | null} [inlineQuickPickRoot]
 * @property {boolean} [groupResults] Group Recommended by category. Recent is a group either way.
 * @property {boolean} [allowEmpty]
 * @property {boolean} [openAtOnce] Open the picker as it is made, for a host that makes it on the first press.
 * @property {(spec: string) => void} [onCommit]
 * @property {(spec: string) => string} [renderTrigger]
 */

/**
 * Initializes one icon-selection surface.
 *
 * @param {IconPickerConfig} config
 * @returns {() => void}
 */
export function initIconPicker(config) {
    const {
        trigger,
        valueInput,
        profile,
        inlineQuickPickRoot,
        groupResults = false,
        allowEmpty = false,
    } = config;
    const pickerId = "icon-picker-results-" + (++pickerSequence);
    const memory = pickerMemory[profile];
    /** @type {HTMLElement | null} */
    let panel = null;
    /** @type {HTMLInputElement | null} */
    let searchInput = null;
    /** @type {HTMLElement | null} */
    let results = null;
    /** @type {HTMLElement | null} */
    let footer = null;
    /** @type {HTMLInputElement | null} */
    let advancedInput = null;
    /** @type {HTMLElement | null} */
    let advancedError = null;
    /** @type {AbortController | null} */
    let request = null;
    /** @type {ReturnType<typeof setTimeout> | null} */
    let debounce = null;
    let activeTab = memory.tab;
    let destroyed = false;
    let groupSequence = 0;
    /** @type {HTMLElement | null} */
    let createdClearButton = null;

    const tabs = profile === "style"
        ? [["recommended", "Recommended"], ["automatic", "Automatic"], ["utf", "Symbols"], ["iconify", "Icon library"]]
        : [["recommended", "Recommended"], ["all", "All icons"]];

    /** @returns {HTMLElement | null} */
    function clearControl() {
        return trigger.parentElement?.querySelector("[data-icon-picker-clear]")
            ?? inlineQuickPickRoot?.querySelector("[data-icon-picker-clear]")
            ?? createdClearButton;
    }

    /**
     * Creates the no-icon button beside More icons when the host rendered none.
     *
     * It stays hidden while the value is empty, because an empty value already means no icon.
     */
    function ensureClearButton() {
        if (!allowEmpty || !inlineQuickPickRoot || clearControl()) {
            return;
        }
        const button = document.createElement("button");
        button.type = "button";
        button.className = "btn btn--ghost icon-picker-clear";
        button.setAttribute("data-icon-picker-clear", "");
        button.setAttribute("data-tooltip", "No Icon");
        button.setAttribute("aria-label", "No Icon");
        button.hidden = true;
        button.innerHTML = '<span aria-hidden="true">&times;</span> No Icon';
        trigger.insertAdjacentElement("afterend", button);
        createdClearButton = button;
    }

    /** Renders or updates the quick choices that are visible without opening the panel. */
    function renderQuickChoices() {
        if (!inlineQuickPickRoot) {
            return;
        }
        inlineQuickPickRoot.innerHTML = FONT_AWESOME_QUICK_ICONS.map(function (choice) {
            return '<button type="button" class="icon-picker-quick" data-icon-picker-quick="'
                + escapeHtml(choice.name) + '" data-tooltip="' + escapeHtml(choice.label)
                + '" aria-label="' + escapeHtml(choice.label) + '">'
                + '<i class="fa-solid ' + escapeHtml(choice.name) + '" aria-hidden="true"></i></button>';
        }).join("");
        ensureClearButton();
        syncVisibleState();
    }

    /** Keeps the external trigger and the quick row in step with the stored value. */
    function syncVisibleState() {
        const value = valueInput.value.trim();
        const moreTrigger = trigger.classList.contains("icon-picker-more");
        trigger.setAttribute("aria-label", moreTrigger
            ? "More icons" + (value === "" ? "" : ", current: " + displayLabel(value))
            : (value === "" ? "Choose icon" : "Change icon: " + displayLabel(value)));
        trigger.classList.toggle("is-selected", profile === "style" && value !== "");
        const preview = trigger.querySelector("[data-icon-picker-preview]");
        if (preview instanceof HTMLElement) {
            const rendered = config.renderTrigger
                ? config.renderTrigger(value)
                : renderFontAwesome(value);
            preview.innerHTML = value === "" && rendered === "" ? ICON_PICKER_EMPTY_PREVIEW : rendered;
            preview.classList.toggle("is-empty", value === "");
        }
        inlineQuickPickRoot?.querySelectorAll("[data-icon-picker-quick]").forEach(function (button) {
            button.classList.toggle("is-selected", button.getAttribute("data-icon-picker-quick") === value);
        });
        const clear = clearControl();
        if (clear instanceof HTMLElement) {
            clear.hidden = value === "";
        }
        const panelClear = panel?.querySelector("[data-icon-picker-panel-clear]");
        if (panelClear instanceof HTMLElement) {
            panelClear.hidden = value === "";
        }
    }

    /** @param {string} spec @returns {string} */
    function displayLabel(spec) {
        if (spec.startsWith("fa-")) {
            return fontAwesomeIconLabel(spec);
        }
        if (spec.startsWith("utf:")) {
            return spec.slice(4);
        }
        return automaticIcon(spec)?.label || spec || "No Icon";
    }

    /** @param {string} name @returns {string} */
    function renderFontAwesome(name) {
        return isFontAwesomeSolidIcon(name)
            ? '<i class="fa-solid ' + escapeHtml(fontAwesomeClass(name)) + '" aria-hidden="true"></i>'
            : '<i class="fa-solid fa-icons" aria-hidden="true"></i>';
    }

    /** @param {string} spec */
    function rememberRecent(spec) {
        if (spec === "") {
            return;
        }
        recentSpecs = [spec, ...recentSpecs.filter((recent) => recent !== spec)].slice(0, RECENT_LIMIT);
    }

    /** @param {string} spec */
    function commit(spec) {
        const next = spec.trim();
        valueInput.value = next;
        rememberRecent(next);
        config.onCommit?.(next);
        valueInput.dispatchEvent(new Event("input", {bubbles: true}));
        syncVisibleState();
        closePanel(true);
    }

    /** Creates the body-mounted popover once. */
    function createPanel() {
        if (panel) {
            return;
        }
        panel = document.createElement("div");
        panel.className = "popover popover--flush popover--fixed icon-search-panel icon-picker-panel";
        panel.setAttribute("role", "dialog");
        panel.setAttribute("aria-label", "Choose an icon");
        panel.hidden = true;
        panel.innerHTML = '<div class="tabs icon-search-strip" role="tablist">'
            + tabs.map(function ([key, label], index) {
                return '<button type="button" class="tabs__tab' + (index === 0 ? " is-active" : "")
                    + '" data-icon-picker-tab="' + key + '" role="tab" aria-selected="'
                    + (index === 0 ? "true" : "false") + '">' + label + "</button>";
            }).join("")
            + '</div><div class="icon-search-input-row">'
            + searchFieldHtml({fill: true, attributes: {
                placeholder: "Search icons", autocomplete: "off", spellcheck: "false",
                "aria-label": "Search icons", "aria-controls": pickerId,
            }})
            + (allowEmpty && !inlineQuickPickRoot
                ? "<button type=\"button\" class=\"btn btn--ghost icon-picker-panel-clear\" "
                    + "data-icon-picker-panel-clear hidden>No Icon</button>"
                : "") + "</div>"
            + '<div class="icon-search-results" id="' + pickerId + '"></div>'
            + '<div class="icon-search-footer" aria-live="polite">Choose an icon</div>'
            + '<details class="icon-picker-advanced"><summary>Advanced</summary>'
            + '<div class="icon-picker-advanced-row"><input type="text" class="control icon-picker-advanced-input" '
            + 'autocomplete="off" spellcheck="false" aria-label="Icon code">'
            + '<button type="button" class="btn icon-picker-advanced-apply">Apply</button></div>'
            + inlineStatusHtml("", {small: true, extra: "icon-picker-advanced-error", role: "alert"}) + "</details>";
        document.body.appendChild(panel);

        searchInput = panel.querySelector(".icon-search-input-row .search-field-input");
        results = panel.querySelector(".icon-search-results");
        footer = panel.querySelector(".icon-search-footer");
        advancedInput = panel.querySelector(".icon-picker-advanced-input");
        advancedError = panel.querySelector(".icon-picker-advanced-error");
        panel.addEventListener("click", onPanelClick);
        panel.addEventListener("keydown", onPanelKeydown);
        panel.addEventListener("mouseover", onResultAttention);
        panel.addEventListener("focusin", onResultAttention);
        searchInput?.addEventListener("input", renderActiveTab);
    }

    /** @param {string} tab */
    function selectTab(tab) {
        if (searchInput) {
            memory.queries[activeTab] = searchInput.value;
        }
        activeTab = tab;
        memory.tab = tab;
        panel?.querySelectorAll("[data-icon-picker-tab]").forEach(function (button) {
            const selected = button.getAttribute("data-icon-picker-tab") === tab;
            button.classList.toggle("is-active", selected);
            button.setAttribute("aria-selected", selected ? "true" : "false");
        });
        if (searchInput) {
            searchInput.value = memory.queries[tab] || "";
            searchInput.placeholder = tab === "iconify" ? "Search the icon library" : "Search icons";
        }
        renderActiveTab();
        searchInput?.focus();
    }

    /** Renders the selected provider. */
    function renderActiveTab() {
        if (!results || !searchInput) {
            return;
        }
        const query = searchInput.value.trim();
        memory.queries[activeTab] = searchInput.value;
        if (request) {
            request.abort();
            request = null;
        }
        if (debounce) {
            clearTimeout(debounce);
            debounce = null;
        }

        if (activeTab === "recommended") {
            renderRecommended(searchRecommendedIcons(query), query === "");
        } else if (activeTab === "all") {
            renderFontAwesomeResults(searchFontAwesomeIcons(query, FONT_AWESOME_SOLID_ICON_COUNT), query);
        } else if (activeTab === "automatic") {
            renderAutomaticResults(searchAutomaticIcons(query));
        } else if (activeTab === "utf") {
            const normalized = query.startsWith("utf:") ? query.slice(4) : query;
            renderUtfResults(searchUtfSymbols(normalized).slice(0, SEARCH_LIMIT));
        } else {
            renderIconifyPending(query);
        }
        positionPanel();
    }

    /**
     * @param {Array<{icon: string, label: string, category: string, keywords: string[]}>} choices
     * @param {boolean} showRecent
     */
    function renderRecommended(choices, showRecent) {
        if (!results) {
            return;
        }
        let html = "";
        groupSequence = 0;
        const recent = recentSpecs.filter((spec) => profile === "style" || isFontAwesomeSolidIcon(spec));
        if (showRecent && recent.length > 0) {
            html += resultGroup("Recent", recent.map(
                (spec) => resultButton(spec, displayLabel(spec), renderSpec(spec)),
            ).join(""));
        }
        const buttons = choices.map(
            (choice) => resultButton(choice.name, choice.label, renderFontAwesome(choice.name)),
        );
        if (!groupResults) {
            // Recent stays a group above, because it is a different thing rather than a
            // category, and the choices run as one flat grid. A category heading helps only
            // where there are many, and one host's handful reads as clutter.
            html += buttons.length > 0
                ? '<div class="icon-picker-grid">' + buttons.join("") + "</div>"
                : "";
            results.innerHTML = html || emptyLineHtml("No recommended icons found.");
            return;
        }
        const grouped = new Map();
        choices.forEach(function (choice) {
            const group = grouped.get(choice.category) || [];
            group.push(choice);
            grouped.set(choice.category, group);
        });
        grouped.forEach(function (group, category) {
            html += resultGroup(category, group.map(
                (choice) => resultButton(choice.name, choice.label, renderFontAwesome(choice.name)),
            ).join(""));
        });
        results.innerHTML = html || emptyLineHtml("No recommended icons found.");
    }

    /** @param {Array<{name: string, label: string}>} icons @param {string} query */
    function renderFontAwesomeResults(icons, query) {
        if (!results) {
            return;
        }
        results.innerHTML = icons.length > 0
            ? '<div class="icon-picker-grid" role="group" aria-label="Font Awesome icon results">' + icons.map((icon) => resultButton(
                icon.name,
                icon.label,
                renderFontAwesome(icon.name),
            )).join("") + "</div>" + (query === "" && icons.length < FONT_AWESOME_SOLID_ICON_COUNT
                ? '<div class="icon-picker-result-hint">Showing ' + formatCount(icons.length) + " of "
                    + formatCount(FONT_AWESOME_SOLID_ICON_COUNT) + ", type to narrow.</div>"
                : "")
            : emptyLineHtml("No Font Awesome icons found.");
    }

    /**
     * The automatic icons as cards, because each one needs its sentence: what it draws depends
     * on the cell.
     *
     * @param {import("app/automatic-icons").AutomaticIcon[]} icons
     */
    function renderAutomaticResults(icons) {
        if (!results) {
            return;
        }
        results.innerHTML = icons.length > 0
            ? '<div class="icon-picker-automatic" role="group" aria-label="Automatic icons">' + icons.map((icon) =>
                '<button type="button" class="icon-search-item icon-picker-automatic-item" data-spec="' + escapeHtml(icon.spec)
                + '" aria-label="' + escapeHtml(icon.label) + '"><span class="icon-picker-automatic-samples" aria-hidden="true">'
                + icon.samples.map(automaticSampleHtml).join("")
                + '</span><span class="icon-picker-automatic-text"><strong>' + escapeHtml(icon.label) + "</strong><span>"
                + escapeHtml(icon.description) + "</span></span></button>").join("") + "</div>"
            : emptyLineHtml("No automatic icons found.");
    }

    /** @param {import("app/utf-symbols").UtfSymbol[]} symbols */
    function renderUtfResults(symbols) {
        if (!results) {
            return;
        }
        results.innerHTML = symbols.length > 0
            ? '<div class="icon-picker-grid" role="group" aria-label="Symbol results">' + symbols.map(function (symbol) {
                const preview = symbol.isFlag
                    ? '<img src="' + flagImageUrl(symbol.glyph) + '" alt="" class="utf-flag-img">'
                    : '<span class="utf-symbol-icon">' + escapeHtml(symbol.glyph) + "</span>";
                return resultButton("utf:" + symbol.glyph, symbol.keywords[0] || symbol.glyph, preview);
            }).join("") + "</div>"
            : emptyLineHtml("No symbols found.");
    }

    /** @param {string} query */
    function renderIconifyPending(query) {
        if (!results) {
            return;
        }
        if (query === "") {
            results.innerHTML = emptyLineHtml("Type a name to search the icon library.<br>" + ICONIFY_NEEDS_NETWORK, {markup: true});
            return;
        }
        results.innerHTML = loadingStateHtml("Searching…");
        debounce = setTimeout(async function () {
            request = new AbortController();
            try {
                const found = await searchIconifyWithSynonyms(query, request.signal, SEARCH_LIMIT);
                if (destroyed || !results) {
                    return;
                }
                if (found.prefixOnly) {
                    results.innerHTML = emptyLineHtml("Filtered for <strong>"
                        + escapeHtml(ICONIFY_PREFIX_LABELS[found.prefixOnly] || found.prefixOnly)
                        + "</strong><br>Start typing to search.", {markup: true});
                    return;
                }
                if (found.icons.length === 0) {
                    // An unreachable catalog and a search that matched nothing are the same
                    // empty answer, so the reason has to be said rather than left to look
                    // like an empty result.
                    results.innerHTML = found.unreachable
                        ? emptyLineHtml(ICONIFY_UNREACHABLE, {markup: true})
                        : emptyLineHtml("No icons found.");
                    return;
                }
                // CSS masks have no error event, so the first SVG response determines the hint.
                const previewRequest = request;
                const blank = await iconifyPreviewIsUnavailable(
                    iconifySvgUrl(found.icons[0].prefix, found.icons[0].name),
                    previewRequest.signal,
                );
                if (destroyed || !results || previewRequest.signal.aborted) {
                    return;
                }
                results.innerHTML = (blank
                    ? '<div class="icon-picker-result-hint">' + ICONIFY_PREVIEWS_UNAVAILABLE + "</div>"
                    : "")
                    + (found.synonyms.length > 0
                        ? '<div class="icon-picker-result-hint">' + escapeHtml(iconifySynonymsHint(found.word, found.synonyms)) + "</div>"
                        : "")
                    + '<div class="icon-picker-grid" role="group" aria-label="Icon library results">'
                    + found.icons.map(function (icon) {
                        const spec = iconifySpec(icon.prefix, icon.name);
                        const url = iconifySvgUrl(icon.prefix, icon.name);
                        const preview = `<span class="style-deco-icon" style="mask-image:url(${escapeHtml(url)})" aria-hidden="true"></span>`;
                        return resultButton(spec, spec, preview, true);
                    }).join("") + "</div>" + (found.hasMore
                        ? '<div class="icon-picker-result-hint">More results are available. Refine your search.</div>'
                        : "");
                showLoadedCells(results);
            } catch (error) {
                if (error?.name !== "AbortError" && results) {
                    results.innerHTML = emptyLineHtml("Icon search unavailable. " + (error?.message || "Network error"), {error: true});
                }
            }
        }, ICONIFY_DEBOUNCE_MS);
    }

    /**
     * @param {string} spec @param {string} label @param {string} preview
     * @param {boolean} [waits] whether the cell stays hidden until `showLoadedCells` has its icon
     * @returns {string}
     */
    function resultButton(spec, label, preview, waits = false) {
        return '<button type="button" class="icon-search-item" data-spec="'
            + escapeHtml(spec) + '" data-tooltip="' + escapeHtml(label) + '" aria-label="' + escapeHtml(label) + '"'
            + (waits ? " hidden data-icon-waits" : "") + ">"
            + '<span class="icon-search-item-icon">' + preview + "</span></button>";
    }

    /**
     * Shows each icon library cell once its icon has loaded, and takes away the cell of an icon
     * that fails, because a CSS mask draws nothing and says nothing while its image is missing,
     * which left blank cells in the grid. The image the probe loads is the one the mask draws,
     * so the mask finds it loaded.
     *
     * @param {HTMLElement} root
     */
    function showLoadedCells(root) {
        root.querySelectorAll("[data-icon-waits]").forEach((cell) => {
            const mask = cell.querySelector(".style-deco-icon");
            const url = mask instanceof HTMLElement ? mask.style.maskImage.replace(/^url\(["']?|["']?\)$/g, "") : "";
            const probe = new Image();
            probe.onload = () => {
                cell.removeAttribute("data-icon-waits");
                /** @type {HTMLElement} */ (cell).hidden = false;
            };
            probe.onerror = () => cell.remove();
            probe.src = url;
        });
    }

    /** @param {string} label @param {string} buttons @returns {string} */
    function resultGroup(label, buttons) {
        const headingId = pickerId + "-group-" + (++groupSequence);
        return '<section class="icon-picker-section" role="group" aria-labelledby="'
            + headingId + '"><h3 id="' + headingId + '">' + escapeHtml(label)
            + '</h3><div class="icon-picker-grid">' + buttons + "</div></section>";
    }

    /** @param {string} spec @returns {string} */
    function renderSpec(spec) {
        if (isFontAwesomeSolidIcon(spec)) {
            return renderFontAwesome(spec);
        }
        if (spec.startsWith("utf:")) {
            return '<span class="utf-symbol-icon">' + escapeHtml(spec.slice(4)) + "</span>";
        }
        return config.renderTrigger ? config.renderTrigger(spec) : escapeHtml(spec);
    }

    /** @param {Event} event */
    function onPanelClick(event) {
        const target = event.target instanceof Element ? event.target : null;
        if (target?.closest("[data-icon-picker-panel-clear]")) {
            commit("");
            return;
        }
        const tab = target?.closest("[data-icon-picker-tab]");
        if (tab) {
            selectTab(tab.getAttribute("data-icon-picker-tab") || "recommended");
            return;
        }
        const item = target?.closest("[data-spec]");
        if (item) {
            commit(item.getAttribute("data-spec") || "");
            return;
        }
        if (target?.closest(".icon-picker-advanced-apply")) {
            applyAdvancedValue();
        }
    }

    /** Applies and validates the hidden manual code field. */
    function applyAdvancedValue() {
        const value = advancedInput?.value.trim() || "";
        setInlineStatus(advancedError, "");
        if (value === "" && allowEmpty) {
            commit("");
            return;
        }
        const error = advancedIconError(value, profile);
        if (error) {
            setInlineStatus(advancedError, error, {tone: "error"});
            return;
        }
        commit(value);
    }

    /** @param {Event} event */
    function onResultAttention(event) {
        const target = event.target instanceof Element ? event.target.closest("[data-spec]") : null;
        if (target && footer) {
            footer.textContent = target.getAttribute("aria-label") || displayLabel(target.getAttribute("data-spec") || "");
        }
    }

    /** @param {KeyboardEvent} event */
    function onPanelKeydown(event) {
        if (event.key === "Enter" && document.activeElement === advancedInput) {
            event.preventDefault();
            applyAdvancedValue();
            return;
        }
        const focusedItem = event.target instanceof Element
            ? event.target.closest(".icon-search-item")
            : null;
        const fromSearch = event.target === searchInput;
        if ((!focusedItem && !fromSearch)
            || (event.key !== "ArrowDown" && event.key !== "ArrowUp" && event.key !== "Enter")) {
            return;
        }
        const items = Array.from(panel?.querySelectorAll(".icon-search-item:not([hidden])") || []);
        if (items.length === 0) {
            return;
        }
        event.preventDefault();
        const current = focusedItem ? items.indexOf(focusedItem) : -1;
        if (event.key === "Enter" && current >= 0) {
            commit(items[current].getAttribute("data-spec") || "");
            return;
        }
        const direction = event.key === "ArrowUp" ? -1 : 1;
        const nextIndex = current < 0 ? (direction > 0 ? 0 : items.length - 1) : (current + direction + items.length) % items.length;
        items.forEach((item) => item.classList.remove("is-highlighted"));
        items[nextIndex].classList.add("is-highlighted");
        items[nextIndex].focus();
        items[nextIndex].scrollIntoView({block: "nearest"});
    }

    /** @type {import("app/menu-controller").MenuHandle|null} */
    let menuHandle = null;

    /** Opens and fills the body-mounted popover. */
    function openPanel() {
        createPanel();
        if (!panel || !searchInput) {
            return;
        }
        panel.hidden = false;
        syncVisibleState();
        // The menu controller closes any other open menu and closes the picker on an outside
        // click. Escape closes the picker alone, ahead of the dialog it sits in.
        if (!menuHandle?.isOpen()) {
            menuHandle = openMenu({element: panel, anchor: trigger, dismiss: () => closePanel(true), close: () => closePanel(false)});
        }
        trigger.setAttribute("aria-expanded", "true");
        advancedInput.value = valueInput.value;
        const rememberedTab = tabs.some(([key]) => key === memory.tab) ? memory.tab : "recommended";
        activeTab = rememberedTab;
        selectTab(rememberedTab);
        positionPanel();
    }

    /** @param {boolean} restoreFocus */
    function closePanel(restoreFocus) {
        // Focus moves back before the panel hides. Hiding the element that holds focus makes
        // the browser reset focus to <body>, and that reset can land after a focus() call
        // issued in the same tick, which leaves the trigger unfocused on about half the
        // Escape presses.
        if (restoreFocus && trigger.isConnected) {
            trigger.focus();
        }
        if (panel) {
            panel.hidden = true;
        }
        menuHandle?.release();
        menuHandle = null;
        request?.abort();
        trigger.setAttribute("aria-expanded", "false");
    }

    /** Positions the panel against the trigger, flipping inside a scrollable modal. */
    function positionPanel() {
        if (!panel || panel.hidden) {
            return;
        }
        const rect = trigger.getBoundingClientRect();
        const ancestor = scrollAncestor(trigger);
        const bounds = ancestor ? ancestor.getBoundingClientRect() : {top: 0, bottom: window.innerHeight};
        const desiredHeight = Math.min(440, panel.scrollHeight || 300);
        const below = Math.max(0, bounds.bottom - rect.bottom - 8);
        const above = Math.max(0, rect.top - bounds.top - 8);
        const openUp = below < desiredHeight && above > below;
        const width = Math.min(420, Math.max(280, window.innerWidth - 16));
        const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
        panel.style.left = Math.floor(left) + "px";
        panel.style.width = Math.floor(width) + "px";
        panel.style.maxHeight = Math.floor(Math.max(180, Math.min(440, openUp ? above : below))) + "px";
        panel.style.top = openUp ? "auto" : Math.floor(rect.bottom + 4) + "px";
        panel.style.bottom = openUp ? Math.floor(window.innerHeight - rect.top + 4) + "px" : "auto";
    }

    /** @param {HTMLElement} element @returns {HTMLElement | null} */
    function scrollAncestor(element) {
        let current = element.parentElement;
        while (current) {
            const overflow = window.getComputedStyle(current).overflowY;
            if ((overflow === "auto" || overflow === "scroll") && current.scrollHeight > current.clientHeight) {
                return current;
            }
            current = current.parentElement;
        }
        return null;
    }

    function onTriggerClick() {
        if (panel && !panel.hidden) {
            closePanel(true);
        } else {
            openPanel();
        }
    }

    /** @param {MouseEvent} event */
    function onQuickClick(event) {
        const target = event.target instanceof Element ? event.target : null;
        const quick = target?.closest("[data-icon-picker-quick]");
        if (quick) {
            commit(quick.getAttribute("data-icon-picker-quick") || "");
        }
    }

    /** @param {MouseEvent} event */
    function onClearClick(event) {
        event.preventDefault();
        commit("");
    }

    renderQuickChoices();
    syncVisibleState();
    trigger.setAttribute("aria-haspopup", "dialog");
    trigger.setAttribute("aria-expanded", "false");
    trigger.addEventListener("click", onTriggerClick);
    valueInput.addEventListener("input", syncVisibleState);
    inlineQuickPickRoot?.addEventListener("click", onQuickClick);
    clearControl()?.addEventListener("click", onClearClick);
    window.addEventListener("resize", positionPanel);
    window.addEventListener("scroll", positionPanel, true);
    if (config.openAtOnce) {
        openPanel();
    }

    return function destroy() {
        destroyed = true;
        request?.abort();
        if (debounce) {
            clearTimeout(debounce);
        }
        trigger.removeEventListener("click", onTriggerClick);
        valueInput.removeEventListener("input", syncVisibleState);
        inlineQuickPickRoot?.removeEventListener("click", onQuickClick);
        clearControl()?.removeEventListener("click", onClearClick);
        createdClearButton?.remove();
        window.removeEventListener("resize", positionPanel);
        window.removeEventListener("scroll", positionPanel, true);
        menuHandle?.release();
        menuHandle = null;
        panel?.remove();
    };
}
