import {requestJson} from "app/json-request";
import {taskKey as roleKey} from "app/dom";
import {csrfToken} from "app/csrf";
import {countText, formatCount} from "app/count-formatter";
import {registerActions} from "app/actions";
import {initSettingsDirectoryPickers} from "app/settings-directory-picker";
import {escapeHtml, extractErrorMessage, isolate} from "app/core";
import {getCombobox, getComboboxFromElement, initComboboxAuto} from "app/combobox";
import {confirmDialog} from "app/confirm";
import {openMenu} from "app/menu-controller";
import {iconClasses, iconHtml} from "app/icons";
import {syncControlAffixUnits} from "app/control-affix";
import {expandFilterField, focusField, hasRequiredOption, OPTION_PANELS, optionPart, readFieldValue,
    refreshFilterSummary, holdsOneRowId, refreshFoldSummaries, refreshSwitchDependents, removeFilterField, renderOptionFields,
    setTokenFieldValues, suggestedCatalogs} from "app/task-picker-fields";
import {differsFromFieldDefault, normalizedFieldDefault} from "app/task-field-defaults";
import {syncRemovesTracksNote} from "app/removes-tracks";
import {presetMenuOption} from "app/task-preset-menu";
import {getTokenField, initTokenFieldsAuto, unmatchedNameMessage} from "app/token-field";
import {prefetchValueCatalogs} from "app/value-catalogs";
import {openNewPresetDialog} from "app/task-preset-name-dialog";
import {joinNames} from "app/join-names";
import {toast} from "app/toast";
import {pinPopoverToAnchor, trackAnchor, unpinPopover} from "app/popover-anchor";
import {isOwnHtmxRequest} from "app/htmx-origin";

let editorSequence = 0;
/** @type {WeakMap<Element, ReturnType<typeof createTaskOptionsEditor>>} */
const editors = new WeakMap();

/** @typedef {{presetHost?: HTMLElement|null, runModeHost?: HTMLElement|null, idPrefix?: string, readOnly?: boolean,
 * onChange?: () => void, onPresetSelected?: () => void}} EditorOptions */

/**
 * Mounts task options and presets on caller-owned elements.
 *
 * A `.task-picker-frame` around the fields may hold a `[data-preset-says]` line, which says what
 * the selected preset does not hold yet, and a `[data-run-mode-host]`, which takes the run mode
 * switch of a task with no tab strip. A `runModeHost` takes the switch whatever the strip, as Run
 * Task's footer does, where whether to dry run is decided at the moment of running. `readOnly`
 * leaves the tabs working and nothing else.
 * @param {HTMLElement} fields @param {Record<string, any>} def
 * @param {EditorOptions} [options]
 */
export function createTaskOptionsEditor(fields, def, options = {}) {
    const bar = options.presetHost ?? null;
    const runModeHost = options.runModeHost ?? null;
    const frame = /** @type {HTMLElement|null} */ (fields.closest(".task-picker-frame"));
    const prefix = options.idPrefix ?? `task-options-${++editorSequence}`;
    const taskKey = String(def.key || "");
    const lifetime = new AbortController();
    let disposed = false;
    let presetLoad = 0;
    /** @type {(() => void)|null} */
    let releaseAddFilterPosition = null;
    /** @type {import("app/menu-controller").MenuHandle|null} */
    let filterLayer = null;
    /** The id of the preset whose name is being edited, or null. @type {string|null} */
    let renamedPresetId = null;
    /** The panel shown, which a new render keeps. @type {string} */
    let openPart = "task";
    let naming = false;
    /** @type {WeakMap<HTMLButtonElement, number>} */
    const presetSavedTimers = new WeakMap();
    const timers = new Set();
    const widgetGroups = new Map();
    /** Releases the open filter menu and its positioning. */
    function closeMenus() {
        filterLayer?.release();
        filterLayer = null;
        releaseAddFilterPosition?.();
        releaseAddFilterPosition = null;
        fields.querySelectorAll("[data-add-filter-menu][open]").forEach((menu) => {
            if (menu instanceof HTMLDetailsElement) {
                menu.open = false;
            }
        });
    }

    /** The task's schema fields. @returns {Record<string, unknown>[]} */
    function schemaFields() {
        return Array.isArray(def.options_schema) ? def.options_schema.filter(Boolean) : [];
    }

    /**
     * The control of one option.
     * @param {string} key
     * @returns {HTMLElement|null}
     */
    function control(key) {
        return key === "" ? null : fields.querySelector("[data-option-key=\"" + key + "\"]");
    }

    /**
     * The option whose typed text names no row, or null. Its value is without what was typed,
     * which for a library can be every library.
     * @returns {{keys: string[], message: string}|null}
     */
    function unreadName() {
        for (const el of fields.querySelectorAll("[data-token-field][data-option-key]")) {
            const text = getTokenField(el.id)?.unreadText() ?? "";
            if (text !== "") {
                return {keys: [String(el.getAttribute("data-option-key"))], message: unmatchedNameMessage(text)};
            }
        }
        return null;
    }

    /** Whether a typed text names no row, which is then said and shown. */
    function holdsUnreadName() {
        const unread = unreadName();
        if (unread === null) {
            return false;
        }
        reveal(unread.keys[0]);
        toast.warning(unread.message);
        return true;
    }

    /**
     * What a run of these options still needs: the keys to fill in, with the sentence that names
     * them, or null when nothing is missing.
     * @returns {{keys: string[], message: string}|null}
     */
    function missing() {
        const schema = schemaFields();
        const unread = unreadName();
        if (unread !== null) {
            return unread;
        }
        const labelOf = (/** @type {string} */ key) => {
            const field = schema.find((f) => String(f.key || "") === key);
            return String(field?.label || key);
        };
        const required = schema.filter((field) => {
            const el = field.required === true ? control(String(field.key || "")) : null;
            if (!el) {
                return false;
            }
            const value = readFieldValue(el);
            return !(Array.isArray(value) ? value.length > 0
                : (value !== null && value !== false && String(value).trim() !== "" && !(value === 0 && holdsOneRowId(field))));
        }).map((field) => String(field.key || ""));
        if (required.length > 0) {
            return {keys: required, message: `Set ${joinNames(required.map(labelOf), "and")} first.`};
        }
        if (!hasRequiredOption(def, collect())) {
            const keys = /** @type {unknown[]} */ (def.requires_one_of).map(String).filter((key) => control(key) !== null);
            return {keys, message: keys.length > 3
                ? "Set one of the task options first."
                : `Set ${joinNames(keys.map(labelOf), "or")} first.`};
        }
        return null;
    }

    /**
     * Shows one panel and marks its tab. A task with one panel has no tabs, and nothing changes.
     * @param {string} part
     */
    function openTab(part) {
        if (!fields.querySelector(`[role="tab"][data-option-tab="${part}"]`)) {
            return;
        }
        closeMenus();
        openPart = part;
        fields.querySelectorAll("[role=\"tab\"][data-option-tab]").forEach((tab) => {
            const chosen = tab.getAttribute("data-option-tab") === part;
            tab.setAttribute("aria-selected", String(chosen));
            tab.setAttribute("tabindex", chosen ? "0" : "-1");
        });
        fields.querySelectorAll("[data-option-panel]").forEach((panel) => {
            /** @type {HTMLElement} */ (panel).hidden = panel.getAttribute("data-option-panel") !== part;
        });
    }

    /**
     * Brings one option on screen, through its tab and its fold, and puts the cursor in it.
     * @param {string} key
     */
    function reveal(key) {
        const el = control(key);
        if (!el) {
            return;
        }
        openTab(el.closest("[data-option-panel]")?.getAttribute("data-option-panel") || "");
        const fold = el.closest("details[data-more]");
        if (fold instanceof HTMLDetailsElement) {
            fold.open = true;
        }
        el.closest(".option-row")?.scrollIntoView?.({block: "center"});
        focusField(el);
    }

    /**
     * Replaces the option fields and binds their widgets and change handlers.
     * @param {Record<string, unknown>} def @param {Record<string, unknown>} values
     */
    function render(def, values) {
        closeMenus();

        destroyWidgets(fields);

        // A summary line names what an option holds once its catalog is there.
        void prefetchValueCatalogs(suggestedCatalogs(Array.isArray(def.options_schema) ? def.options_schema : []))
            .then(() => disposed || options.onChange?.());
        fields.innerHTML = renderOptionFields(def, values);
        // These values are the person's own until a preset chosen from here on changes one.
        presetsConvert = false;
        presetTurnedOn = false;
        scopeControlIds(fields);
        placeRunModeSwitch();
        frame?.classList.toggle("task-picker-frame--single", fields.querySelector("[role=\"tab\"]") === null);
        openTab(openPart);
        if (options.readOnly) {
            fields.querySelectorAll("[data-option-panel]").forEach((panel) => {
                /** @type {HTMLElement} */ (panel).inert = true;
            });
            runModeButtons().forEach((button) => {
                button.disabled = true;
            });
        }
        initSettingsDirectoryPickers(null);
        syncControlAffixUnits(fields);

        initComboboxAuto();
        initTokenFieldsAuto(fields);
        rememberWidgets(fields);
        // Bound to this mount's lifetime, so a replaced editor stops answering the same fields.
        fields.querySelectorAll(".task-picker-field-input").forEach((el) => {
            el.addEventListener("input", () => {
                refresh(def);
            }, {signal: lifetime.signal});
            el.addEventListener("change", () => {
                refresh(def);
            }, {signal: lifetime.signal});
        });

        fields.querySelectorAll("[data-field-type=\"select\"]").forEach((el) => {
            if (el.id === "") {
                return;
            }
            getCombobox(el.id)?.subscribe((value) => {
                storeComboValue(el, value);
                refresh(def);
            });
        });
        refresh(def);
    }

    /**
     * Moves the run mode switch into the host given for it, whatever the form's strip, or else the
     * switch of a form with no strip into the frame, when the frame takes it.
     */
    function placeRunModeSwitch() {
        const row = fields.querySelector("[data-run-mode-row]");
        if (runModeHost) {
            const drawn = fields.querySelector("[data-run-mode-switch]");
            runModeHost.replaceChildren(...(drawn ? [drawn] : []));
            row?.remove();
            return;
        }
        const host = frame?.querySelector("[data-run-mode-host]");
        host?.replaceChildren(...(row?.children ?? []));
        if (host) {
            row?.remove();
        }
    }

    /** The Live and Dry Run buttons, in the form, the frame, or the host given for them. @returns {HTMLButtonElement[]} */
    function runModeButtons() {
        return /** @type {HTMLButtonElement[]} */ ([...(runModeHost ?? frame ?? fields).querySelectorAll("[data-run-mode-switch] [data-run-mode-value]")]);
    }

    /** Whether a dry run is chosen. */
    function isDryRun() {
        const input = fields.querySelector("[data-run-mode]");
        return input instanceof HTMLInputElement && input.checked;
    }

    /** Points the switch at the run mode input, and marks the dialog while a dry run is chosen. */
    function refreshRunMode() {
        const dry = isDryRun();
        runModeButtons().forEach((button) => {
            button.setAttribute("aria-pressed", String((button.getAttribute("data-run-mode-value") === "dry") === dry));
        });
        fields.closest(".task-picker-dialog")?.classList.toggle("is-dry-run", dry);
    }

    /**
     * How many options of each kind differ from a set of defaults. The run mode is a kind of its
     * own, because neither tab holds it.
     * @param {Record<string, unknown>} defaults
     * @returns {{task: number, run: number, mode: number}}
     */
    function changedParts(defaults) {
        const parts = {task: 0, run: 0, mode: 0};
        schemaFields().forEach((field) => {
            const el = control(String(field.key || ""));
            if (el && differsFromFieldDefault(field, defaults, readFieldValue(el))) {
                parts[optionPart(field)]++;
            }
        });
        return parts;
    }

    /** Writes how many options of each tab differ from the task's defaults. */
    function refreshTabs() {
        const parts = changedParts(def.default_options ?? {});
        fields.querySelectorAll("[data-tab-changed]").forEach((note) => {
            const count = parts[/** @type {"task"|"run"} */ (note.getAttribute("data-tab-changed"))] ?? 0;
            /** @type {HTMLElement} */ (note).hidden = count === 0;
            note.textContent = count === 0 ? "" : `${formatCount(count)} changed`;
        });
    }

    /**
     * Updates the default markers, summaries and preset Save state.
     * @param {Record<string, unknown>} def
     */
    function refresh(def) {
        const schema = Array.isArray(def.options_schema) ? def.options_schema : [];
        const defaults = /** @type {Record<string, unknown>} */ ((typeof def.default_options === "object" && def.default_options !== null) ? def.default_options : {});
        schema.forEach((/** @type {Record<string, unknown>} */ field) => {
            const key = String(field.key || "");
            if (key === "") {
                return;
            }
            const el = fields.querySelector("[data-option-key=\"" + key + "\"]");
            const dot = fields.querySelector("[data-reset-key=\"" + key + "\"]");
            if (!el || !(dot instanceof HTMLElement)) {
                return;
            }
            dot.hidden = !differsFromFieldDefault(field, defaults, readFieldValue(el));
        });
        refreshFilterSummary(fields);
        refreshSwitchDependents(fields);
        refreshFoldSummaries(fields);
        refreshTabs();
        refreshRunMode();
        options.onChange?.();
        refreshSave();
    }

    /** Counts rendered options that differ from the task's resolved defaults. */
    function changedCount() {
        const parts = changedParts(def.default_options ?? {});
        return parts.task + parts.run + parts.mode;
    }

    /**
     * Resets one option to its resolved default.
     * @param {string} key
     */
    function resetField(key) {
        const schema = Array.isArray(def.options_schema) ? def.options_schema : [];
        const field = /** @type {Record<string, unknown>|undefined} */ (schema.find(
            (/** @type {Record<string, unknown>} */ f) => String((f && f.key) || "") === key,
        ));
        if (!field) {
            return;
        }
        const defaults = /** @type {Record<string, unknown>} */ ((typeof def.default_options === "object" && def.default_options !== null) ? def.default_options : {});
        const dv = normalizedFieldDefault(field, defaults);
        const el = fields.querySelector("[data-option-key=\"" + key + "\"]");
        if (!el) {
            return;
        }
        if (el instanceof HTMLInputElement && el.type === "checkbox") {
            el.checked = dv === true;
        } else if (el.hasAttribute("data-token-field")) {
            setTokenFieldValues(el, Array.isArray(dv) ? dv.map(String) : [dv].filter((value) => value !== null && value !== 0 && value !== "").map(String));
        } else if (el.getAttribute("data-field-type") === "tag-input" && el instanceof HTMLInputElement) {
            el.value = Array.isArray(dv) ? dv.join(", ") : "";
        } else if (el.getAttribute("data-field-type") === "select") {
            setComboValue(el, dv === null || dv === undefined ? "" : String(dv));
        } else if (el instanceof HTMLInputElement || el instanceof HTMLSelectElement) {
            el.value = dv === null || dv === undefined ? "" : String(dv);
        }
        refresh(def);
    }

    /**
     * Writes a select value to its widget and fallback configuration.
     * @param {Element} el
     * @param {string} value
     */
    function setComboValue(el, value) {
        storeComboValue(el, value);
        if (el.id !== "") {
            getCombobox(el.id)?.setValue(value, true);
        }
    }

    /**
     * Keeps the select configuration in step with its committed value.
     * @param {Element} el
     * @param {string} value
     */
    function storeComboValue(el, value) {
        try {
            const cfg = JSON.parse(el.getAttribute("data-combo") || "{}");
            cfg.value = value;
            el.setAttribute("data-combo", JSON.stringify(cfg));
        } catch { /* the config is malformed, so the live instance stays the authority */ }
    }

    /** Reads the preset records carried by this editor's bar. */
    function presets() {
        try {
            const inner = bar?.querySelector("[data-presets]");
            if (!inner) {
                return [];
            }
            return JSON.parse(inner.getAttribute("data-presets") || "[]");
        } catch {
            return [];
        }
    }

    /** Reads the selected preset from this editor's bar. */
    function selectedPresetId() {
        const cb = getCombobox(bar?.querySelector("[data-combo]")?.id || "");
        if (cb) {
            const val = cb.getValue();
            if (val !== "" && val !== null) {
                return val;
            }
        }
        const inner = bar?.querySelector("[data-selected-preset-id]");
        if (inner) {
            return inner.getAttribute("data-selected-preset-id") || null;
        }
        return null;
    }

    /** Reads the ordered Edit Tracks presets. */
    function selectedPresetIds() {
        return getTokenField(bar?.querySelector("[data-token-field]")?.id || "")?.getValues() ?? [];
    }

    /** Shows the bar's note while a chosen track preset removes tracks. */
    function syncRemovalNote() {
        const options = presets().map((/** @type {Record<string, unknown>} */ preset) => presetMenuOption(/** @type {any} */ (preset)));
        syncRemovesTracksNote(bar?.querySelector("[data-removes-tracks-note]"), options, selectedPresetIds());
    }

    /** Whether a chosen track preset has the conversion to MKV on. */
    let presetsConvert = false;

    /** Whether a preset turned the option on rather than a person, so leaving the preset out turns it off again. */
    let presetTurnedOn = false;

    /**
     * Follows the chosen track presets with Convert Unsupported Videos to MKV, the one option a
     * track preset holds beside its tracks. A person's own choice stays.
     *
     * @param {boolean} [opening] whether the form holds a run's own options, as Edit Options opens
     *     it, which the presets that run used do not change
     */
    function syncPresetConversion(opening = false) {
        const field = fields.querySelector("[data-option-key=\"convert_to_mkv\"]");
        if (!(field instanceof HTMLInputElement) || taskKey !== roleKey("editTracks")) {
            return;
        }
        const chosen = new Set(selectedPresetIds().map(String));
        const converts = presets().some((/** @type {Record<string, any>} */ preset) => chosen.has(String(preset.id)) && preset.options?.convert_to_mkv === true);
        if (opening) {
            presetTurnedOn = converts && field.checked;
        } else if (converts !== presetsConvert && field.checked !== converts && (converts || presetTurnedOn)) {
            field.checked = converts;
            presetTurnedOn = converts;
            refresh(def);
        } else if (!converts) {
            presetTurnedOn = false;
        }
        presetsConvert = converts;
    }

    /** The options whose value a chosen preset gave, which are no choice of the person to remember. @returns {string[]} */
    function presetOptionKeys() {
        return presetTurnedOn ? ["convert_to_mkv"] : [];
    }

    /**
     * Applies a preset's options and selects it in the bar.
     * @param {string|number} presetId
     */
    function selectPreset(presetId) {
        const preset = presets().find((/** @type {Record<string, unknown>} */ p) => String(p.id) === String(presetId));
        if (!preset) {
            return;
        }

        render(def, /** @type {Record<string, unknown>} */ (preset.options || {}));

        options.onPresetSelected?.();

        options.onChange?.();
        return loadPresets(presetId);
    }

    /** The preset the bar has selected, or undefined. @returns {Record<string, any>|undefined} */
    function selectedPreset() {
        const presetId = selectedPresetId();
        return presets().find((/** @type {Record<string, unknown>} */ p) => String(p.id) === String(presetId));
    }

    /** Enables Save when the fields differ from the selected preset, and says which tab they are on. */
    function refreshSave() {
        const preset = selectedPreset();
        const unsaved = preset ? changedParts({...def.default_options, ...preset.options}) : null;
        refreshSays(unsaved);
        const button = bar?.querySelector('[data-action="task-options.save-preset"]');
        if (!(button instanceof HTMLButtonElement) || button.hasAttribute("aria-busy")) {
            return;
        }
        if (!unsaved) {
            button.disabled = false;
            button.dataset.tooltip = "Save as a new preset";
            return;
        }
        const changed = unsaved.task + unsaved.run + unsaved.mode > 0;
        if (changed && presetSavedTimers.has(button)) {
            const timer = presetSavedTimers.get(button);
            clearTimeout(timer);
            timers.delete(timer);
            presetSavedTimers.delete(button);
            button.innerHTML = `${iconHtml("save", "button-icon")}Save`;
        }
        button.disabled = !changed;
        button.dataset.tooltip = changed ? "Save changes to the selected preset" : "No changes to save";
    }

    /**
     * Says beside the preset what it keeps, or which options are not saved in it. Each tab named
     * is a button that opens the tab.
     * @param {{task: number, run: number, mode: number}|null} unsaved  null with no preset selected
     */
    function refreshSays(unsaved) {
        const says = frame?.querySelector("[data-preset-says]");
        if (!(says instanceof HTMLElement)) {
            return;
        }
        const tabbed = fields.querySelector("[role=\"tab\"]") !== null;
        const names = unsaved === null ? [] : /** @type {Array<"task"|"run">} */ (["task", "run"]).filter((part) => unsaved[part] > 0)
            .map((part) => (tabbed
                ? `<button type="button" class="btn btn--link" data-action="task-options.open-tab" data-option-tab="${part}">${OPTION_PANELS[part]}</button>`
                : "options"));
        if (unsaved !== null && unsaved.mode > 0) {
            names.push("run mode");
        }
        const kept = unsaved !== null && tabbed ? "Keeps both tabs" : "";
        const html = names.length > 0 ? `Not saved: ${names.join(", ")}` : kept;
        // A rewrite of the same text would take the focus off a tab button.
        if (says.dataset.says !== html) {
            says.dataset.says = html;
            says.innerHTML = html;
        }
        says.hidden = html === "";
        says.classList.toggle("is-unsaved", names.length > 0);
    }

    async function savePreset() {
        const presetId = selectedPresetId();
        if (!presetId) {
            void newPreset();
            return;
        }

        const preset = presets().find((/** @type {Record<string, unknown>} */ p) => String(p.id) === String(presetId));
        if (!preset) {
            return;
        }

        const button = bar?.querySelector('[data-action="task-options.save-preset"]');
        if (!(button instanceof HTMLButtonElement) || button.disabled || holdsUnreadName()) {
            return;
        }
        const inner = bar?.querySelector("[data-presets]");
        const options = collect();
        button.disabled = true;
        button.setAttribute("aria-busy", "true");
        const response = await requestJson("/ui/tasks/presets/save", {json: {
            preset_id: String(presetId), options, _csrf: csrfToken(),
        }});
        button.removeAttribute("aria-busy");
        const json = response.data;
        if (!response.ok || !json?.ok) {
            toast.error(extractErrorMessage(json, "Failed to save preset."));
            refreshSave();
            return;
        }
        if (!button.isConnected || !(inner instanceof HTMLElement)) {
            return;
        }
        const storedPresets = presets();
        const stored = storedPresets.find((/** @type {Record<string, unknown>} */ p) => String(p.id) === String(presetId));
        if (stored) {
            stored.options = options;
            inner.dataset.presets = JSON.stringify(storedPresets);
        }
        button.innerHTML = `${iconHtml("action-apply", "button-icon")}Saved`;
        const timer = window.setTimeout(() => {
            timers.delete(timer);
            presetSavedTimers.delete(button);
            button.innerHTML = `${iconHtml("save", "button-icon")}Save`;
            refreshSave();
        }, 2000);
        timers.add(timer);
        presetSavedTimers.set(button, timer);
        refreshSave();
        toast.success("Preset saved.");
    }

    /** Asks for a new preset's name and creates it from the form, then selects it. */
    function newPreset() {
        if (holdsUnreadName()) {
            return undefined;
        }
        const schema = schemaFields();
        const changed = changedParts(def.default_options ?? {});
        const kept = /** @type {Array<"task"|"run">} */ (["task", "run"]).map((part) => {
            const count = schema.filter((field) => optionPart(field) === part && control(String(field.key || "")) !== null).length;
            const changedText = changed[part] > 0 ? `, ${formatCount(changed[part])} changed` : "";
            return {name: OPTION_PANELS[part], value: countText(count, "option", "options") + changedText, count};
        }).filter((item) => item.count > 0);
        if (fields.querySelector("[data-run-mode]")) {
            kept.push({name: "Run Mode", value: isDryRun() ? "Dry Run" : "Live", count: 1});
        }
        return openNewPresetDialog({
            taskLabel: String(def.label || taskKey),
            kept,
            create: async (name, description) => {
                const response = await requestJson("/ui/tasks/presets/create", {
                    json: {task_key: taskKey, preset_name: name, description, options: collect(), _csrf: csrfToken()},
                });
                const json = response.data;
                if (!response.ok || !json?.ok) {
                    return extractErrorMessage(json, "Could not save the preset.");
                }
                toast.success("Preset created.");
                await loadPresets(json.data?.preset_id ?? null);
                return "";
            },
        });
    }

    /** Copies the selected built-in preset under a free name and selects the copy. */
    async function duplicatePreset() {
        const presetId = selectedPresetId();
        if (!presetId) {
            return;
        }
        const response = await requestJson("/ui/tasks/presets/duplicate", {json: {preset_id: String(presetId), _csrf: csrfToken()}});
        const json = response.data;
        if (!response.ok || !json?.ok) {
            toast.error(extractErrorMessage(json, "Failed to duplicate the preset."));
            return;
        }
        toast.success(`Preset duplicated as “${isolate(String(json.data?.preset_name || ""))}”.`);
        await loadPresets(json.data?.preset_id ?? null);
    }

    /** Opens the selected preset's name for editing, without changing its options. */
    function renamePreset() {
        const id = selectedPresetId();
        const preset = selectedPreset();
        if (!preset || !bar) {
            return;
        }
        renamedPresetId = id;
        destroyWidgets(bar);
        const nameId = prefix === "" ? "task-picker-new-preset-input" : `${prefix}-preset-name`;
        bar.innerHTML = `<div class="task-picker-preset-bar-inner task-picker-preset-bar-create">
            <label class="task-picker-preset-label-text" for="${escapeHtml(nameId)}">Preset Name</label>
            <input type="text" id="${escapeHtml(nameId)}" data-preset-name class="control control--sm task-picker-new-preset-input"
                   autocomplete="off">
            <button type="button" class="btn btn--sm btn--ghost"
                    data-action="task-options.cancel-rename">
                <i class="${iconClasses("action-cancel")} button-icon" aria-hidden="true"></i>Cancel
            </button>
            <button type="button" class="btn btn--sm btn--secondary"
                    data-action="task-options.confirm-rename">
                <i class="${iconClasses("action-apply")} button-icon" aria-hidden="true"></i>Rename
            </button>
        </div>`;
        const input = /** @type {HTMLInputElement | null} */ (bar.querySelector("[data-preset-name]"));
        if (input) {
            input.value = String(preset.preset_name || "");
            // Enter commits the name, as the Rename button does.
            input.addEventListener("keydown", (event) => {
                if (event.key === "Enter" && !event.isComposing) {
                    event.preventDefault();
                    void confirmName();
                }
            }, {signal: lifetime.signal});
            input.focus();
            input.select();
        }
    }

    async function confirmName() {
        const input = /** @type {HTMLInputElement | null} */ (bar?.querySelector("[data-preset-name]"));
        const name = input ? String(input.value || "").trim() : "";
        if (name === "") {
            toast.warning("Enter a preset name.", input ? {anchor: input} : undefined);
            return;
        }
        // A second Enter or click while the first request runs would post the name twice.
        if (naming) {
            return;
        }
        naming = true;
        const response = await requestJson("/ui/tasks/presets/rename", {
            json: {preset_id: renamedPresetId, preset_name: name, _csrf: csrfToken()},
        }).finally(() => {
            naming = false;
        });
        const json = response.data;
        if (!response.ok || !json?.ok) {
            toast.error(extractErrorMessage(json, "Failed to rename preset."));
            return;
        }
        toast.success("Preset renamed.");
        renamedPresetId = null;
        await loadPresets(json.data?.preset_id || null);
    }

    function cancelName() {
        void loadPresets(renamedPresetId);
        renamedPresetId = null;
    }

    async function deletePreset() {
        const presetId = selectedPresetId();
        if (!presetId) {
            return;
        }
        const preset = presets().find((/** @type {Record<string, unknown>} */ p) => String(p.id) === String(presetId));
        if (!await confirmDialog({
            title: "Delete Preset",
            message: `This deletes the preset “${isolate(String(preset?.preset_name || preset?.name || ""))}”. Tasks that already ran with it keep their results.`,
            variant: "danger",
            okLabel: "Delete",
            detail: "This cannot be undone.",
        })) {
            return;
        }

        const token = csrfToken();
        const response = await requestJson("/ui/tasks/presets/delete", {json: {preset_id: presetId, _csrf: token}});
        const json = response.data;
        if (!response.ok || !json?.ok) {
            toast.error(extractErrorMessage(json, "Failed to delete preset."));
            return;
        }
        try {
            toast.success("Preset deleted.");
            await loadPresets(null);
        } catch {
            toast.error("Network error deleting preset.");
        }
    }

    function collect() {
        /** @type {Record<string, unknown>} */
        const options = {};
        fields.querySelectorAll(".task-picker-field-input").forEach((el) => {
            const key = el.getAttribute("data-option-key");
            if (!key) {
                return;
            }
            options[key] = readFieldValue(el);
        });
        if (taskKey !== "" && taskKey === roleKey("editTracks")) {
            options.preset_ids = selectedPresetIds();
        }
        return options;
    }

    /**
     * Moves between the tabs with the arrow keys, Home and End, as a tab strip does.
     * @param {KeyboardEvent} event
     */
    function moveTab(event) {
        const tab = event.target instanceof Element ? event.target.closest("[role=\"tab\"][data-option-tab]") : null;
        if (!tab) {
            return;
        }
        const tabs = /** @type {HTMLElement[]} */ ([...fields.querySelectorAll("[role=\"tab\"][data-option-tab]")]);
        const at = tabs.indexOf(/** @type {HTMLElement} */ (tab));
        /** @type {Record<string, number>} */
        const moves = {ArrowRight: (at + 1) % tabs.length, ArrowLeft: (at + tabs.length - 1) % tabs.length, Home: 0, End: tabs.length - 1};
        const next = tabs[moves[event.key] ?? -1];
        if (next) {
            event.preventDefault();
            openTab(next.dataset.optionTab || "");
            next.focus();
        }
    }

    /** Binds filter menus, tab keys and resets for this editor's lifetime. */
    function installFieldEvents() {
        fields.addEventListener("keydown", moveTab, {signal: lifetime.signal});
        document.addEventListener("click", (e) => {
            const target = e.target instanceof Element ? e.target : null;
            if (!target) {
                return;
            }
            const dotBtn = fields.contains(target) ? target.closest("[data-reset-key]") : null;
            if (dotBtn) {
                resetField(String(dotBtn.getAttribute("data-reset-key") || ""));
                return;
            }
            const host = fields;

            const addFilter = fields.contains(target) ? target.closest("[data-add-filter]") : null;
            if (addFilter && host) {
                expandFilterField(host, String(addFilter.getAttribute("data-add-filter") || ""));
                refresh(def);
                return;
            }
            const removeFilter = fields.contains(target) ? target.closest("[data-remove-filter]") : null;
            if (removeFilter && host) {
                const key = String(removeFilter.getAttribute("data-remove-filter") || "");
                removeFilterField(host, key);

                host.querySelectorAll(`.task-picker-field[data-depends-on="${key}"] [data-option-key]`).forEach((dep) => {
                    resetField(String(dep.getAttribute("data-option-key") || ""));
                });
                refresh(def);
            }
        }, {signal: lifetime.signal});

        document.addEventListener("toggle", (e) => {
            const menu = e.target;
            if (!(menu instanceof HTMLDetailsElement) || !(fields.contains(menu) && menu.matches("[data-add-filter-menu]"))) {
                return;
            }
            filterLayer?.release();
            filterLayer = null;
            releaseAddFilterPosition?.();
            releaseAddFilterPosition = null;
            if (menu.open) {
                const anchor = menu.querySelector("summary");
                const popup = menu.querySelector(".task-picker-add-filter-menu");
                if (anchor instanceof HTMLElement && popup instanceof HTMLElement) {
                    pinPopoverToAnchor(anchor, popup);
                    const stopTracking = trackAnchor(anchor, popup);
                    releaseAddFilterPosition = () => {
                        stopTracking();
                        unpinPopover(popup);
                    };
                }
                // The menu controller closes any other open menu and closes this one on a
                // click outside it.
                filterLayer = openMenu({
                    element: menu,
                    dismiss: () => {
                        menu.open = false;
                        closeMenus();
                    },
                    returnFocus: menu.querySelector("summary"),
                });
            }
        }, {capture: true, signal: lifetime.signal});
    }

    /** Gives each mounted control and its label a distinct id before widget initialization. */
    function scopeControlIds(host) {
        host.querySelectorAll("[id]").forEach((el) => {
            const old = el.id;
            const id = prefix === "" ? old : `${prefix}-${old}`;
            el.id = id;
            host.querySelectorAll("[for]").forEach((label) => {
                if (label.getAttribute("for") === old || label.getAttribute("for") === old + "-input") {
                    label.setAttribute("for", id + (label.getAttribute("for") === old ? "" : "-input"));
                }
            });
            ["aria-controls", "aria-labelledby"].forEach((name) => {
                host.querySelectorAll(`[${name}="${old}"]`).forEach((ref) => ref.setAttribute(name, id));
            });
            if (el.hasAttribute("data-token-field")) {
                try {
                    const config = JSON.parse(el.getAttribute("data-token-field") || "{}");
                    if (config.inputId) {
                        config.inputId = id + "-input";
                        el.setAttribute("data-token-field", JSON.stringify(config));
                    }
                } catch { /* a malformed configuration keeps its own input id */ }
            }
        });
    }

    /** Retains widget instances so disposal cannot reach another editor's replacement controls. */
    function rememberWidgets(host) {
        const widgets = [];
        host.querySelectorAll("[data-combo], [data-token-field]").forEach((el) => {
            const widget = el.hasAttribute("data-combo") ? getComboboxFromElement(el) : getTokenField(el.id);
            if (widget) {
                widgets.push(widget);
            }
        });
        widgetGroups.set(host, widgets);
    }

    /** Releases the instances retained for one editor region, including detached controls. */
    function destroyWidgets(host) {
        widgetGroups.get(host)?.forEach((widget) => widget.destroy());
        widgetGroups.delete(host);
    }

    /**
     * Whether the bar shows another task's presets, as it does until this editor's own arrive, and
     * when a request an earlier editor left running answers late.
     */
    function barIsForeign() {
        const shown = bar?.querySelector("[data-presets]")?.getAttribute("data-task-key") ?? null;
        return shown !== null && shown !== taskKey;
    }

    /**
     * The bar's label alone, which it shows while its presets load, so the row above the options
     * reads Presets rather than standing as an empty band for as long as the request takes.
     */
    function presetLabel() {
        const label = document.createElement("span");
        label.className = "task-picker-preset-label-text";
        label.textContent = "Presets";
        return label;
    }

    /**
     * Loads the server-rendered preset bar and binds only this editor's controls. Edit Tracks'
     * bar opens with `selectedPresetIds` chosen in their order, as Edit Options opens a dry run's.
     * @param {string|number|null} [selectedPresetId]
     * @param {string[]} [selectedPresetIds]
     * @param {{keepOptions?: boolean}} [opening] `keepOptions` is set by Edit Options, whose form
     *     already holds the options of the run the presets come from
     */
    async function loadPresets(selectedPresetId = null, selectedPresetIds = [], {keepOptions = false} = {}) {
        if (!bar || disposed) {
            return;
        }
        const request = ++presetLoad;
        destroyWidgets(bar);
        if (barIsForeign()) {
            bar.replaceChildren(presetLabel());
        }
        let url = "/partials/task-picker-preset-bar?task_key=" + encodeURIComponent(taskKey);
        if (selectedPresetId !== null && String(selectedPresetId) !== "") {
            url += "&selected_preset_id=" + encodeURIComponent(String(selectedPresetId));
        }
        if (selectedPresetIds.length > 0) {
            url += "&selected_preset_ids=" + encodeURIComponent(selectedPresetIds.join(","));
        }
        const settle = (event) => {
            if (!isOwnHtmxRequest(bar, event)) {
                return;
            }
            if (!disposed && barIsForeign()) {
                bar.replaceChildren(presetLabel());
                return;
            }
            bar.removeEventListener("htmx:afterSettle", settle);
            if (disposed || request !== presetLoad) {
                return;
            }
            scopeControlIds(bar);
            initComboboxAuto();
            initTokenFieldsAuto(bar);
            rememberWidgets(bar);
            const combo = bar.querySelector("[data-combo]");
            getCombobox(combo?.id || "")?.subscribe((value) => void selectPreset(value));
            bar.querySelector("[data-token-field]")?.addEventListener("change", () => {
                syncRemovalNote();
                syncPresetConversion();
            });
            syncRemovalNote();
            syncPresetConversion(keepOptions);
            refreshSave();
        };
        bar.addEventListener("htmx:afterSettle", settle, {signal: lifetime.signal});
        try {
            await Promise.resolve(window.htmx.ajax("GET", url, {source: bar, target: bar, swap: "innerHTML"}));
        } catch {
            bar.removeEventListener("htmx:afterSettle", settle);
            if (!disposed && request === presetLoad) {
                toast.error("Could not load task presets.");
            }
        }
    }

    /** Applies the run-mode switch to this editor's hidden checkbox. */
    function setRunMode(dry) {
        const input = fields.querySelector("[data-run-mode]");
        if (input instanceof HTMLInputElement) {
            input.checked = dry;
            refresh(def);
        }
    }

    /** Releases all listeners, menus, timers and registered controls owned by this mount. */
    function destroy() {
        disposed = true;
        lifetime.abort();
        closeMenus();
        timers.forEach((timer) => clearTimeout(timer));
        destroyWidgets(fields);
        destroyWidgets(bar);
        editors.delete(fields);
        runModeHost?.replaceChildren();
        [bar, frame, runModeHost].forEach((host) => {
            if (host && editors.get(host) === api) {
                editors.delete(host);
            }
        });
    }

    const api = {
        fields, def, render: (values = {}) => render(def, values),
        collect, missing, isValid: () => missing() === null, refresh: () => refresh(def), openTab, reveal, isDryRun,
        resetField, loadPresets, presets, selectedPresetId, selectPreset, refreshSave,
        savePreset, newPreset, duplicatePreset, renamePreset, confirmName, cancelName, deletePreset,
        changedCount, presetOptionKeys, setRunMode, closeMenus, destroy,
    };
    editors.set(fields, api);
    [bar, frame, runModeHost].forEach((host) => {
        if (host) {
            editors.set(host, api);
        }
    });
    installFieldEvents();
    if (bar && taskKey !== "" && taskKey === roleKey("editTracks")) {
        // The Edit Presets button beside the presets changes them, so the bar reads them again and
        // keeps the ones chosen.
        ["track-preset-saved", "track-preset-deleted"].forEach((name) => {
            document.addEventListener(name, () => void loadPresets(null, selectedPresetIds()), {signal: lifetime.signal});
        });
    }
    return api;
}

/** Returns the editor mounted on a supplied field or preset host. */
export function getTaskOptionsEditor(host) {
    return editors.get(host) ?? null;
}

/** Finds the editor that owns a delegated preset action. */
function editorFor(element) {
    for (let host = element; host; host = host.parentElement) {
        const editor = getTaskOptionsEditor(host);
        if (editor) {
            return editor;
        }
    }
    return null;
}

registerActions({
    "task-options.open-tab": (el) => editorFor(el)?.openTab(String(el.dataset.optionTab || "")),
    "task-options.set-run-mode": (el) => editorFor(el)?.setRunMode(el.dataset.runModeValue === "dry"),
    "task-options.new-preset": (el) => void editorFor(el)?.newPreset(),
    "task-options.duplicate-preset": (el) => void editorFor(el)?.duplicatePreset(),
    "task-options.rename-preset": (el) => editorFor(el)?.renamePreset(),
    "task-options.save-preset": (el) => void editorFor(el)?.savePreset(),
    "task-options.delete-preset": (el) => void editorFor(el)?.deletePreset(),
    "task-options.confirm-rename": (el) => void editorFor(el)?.confirmName(),
    "task-options.cancel-rename": (el) => editorFor(el)?.cancelName(),
});
