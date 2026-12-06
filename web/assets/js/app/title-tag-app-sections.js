/**
 * The app sections of the title tag editor: one token picker per app connection that reaches
 * the title, holding the tags that app gives it. It exports `createAppTagSection`,
 * `appTagChangesValue` and `servarrTagName`.
 *
 * A section starts on what the app's satellite row says the title carries. Removing a token
 * stages a removal, picking a tag stages an add, and typing a name the app does not hold
 * offers to create it. Save posts every section's staged change as `app_tag_changes`, and the
 * server writes it to the app. docs/TITLE_TAG_SYNC.md "Editing an app's tags on one title"
 * holds the design.
 *
 * A token's value is the app's name for the tag, so the menu finds a tag by that name as well
 * as by the label of the tag here it is linked to. A Servarr tag id would match every digit
 * typed. The app's key is what the payload carries.
 */

import {isolate} from "app/core";
import {setInlineStatus} from "app/inline-status";
import {decorateTagChip} from "app/tag-chip";
import {createTokenField} from "app/token-field";

/** The link direction that writes a tag here to the app and pulls it back. */
const BOTH_WAYS = "bidirectional";

/** Marks a create row whose typed text other rows also match, so it neither ranks nor highlights first. */
const CREATE_MARK = "\u0000";

/**
 * @typedef {{mapping_id: number, tag_id: number, direction: string, enabled: boolean, hidden: boolean}} AppTagLink
 * @typedef {{remote_key: string, remote_name: string, label: string, color: string, icon: string, current: boolean,
 *     linked_tag: number|null, links: AppTagLink[], add_warnings: string[], remove_warnings: string[]}} AppTagOption
 * @typedef {{mapping_id: number, remote_key: string, label: string, color: string, icon: string}} HiddenAppTag
 * @typedef {{connection_id: number, name: string, tag_noun: string, normalize_names: boolean,
 *     options: AppTagOption[], hidden_tags: HiddenAppTag[]}} AppTagSectionConfig
 * @typedef {{connection_id: number, add: string[], remove: string[], create: string[]}} AppTagChange
 */

/**
 * @typedef {Object} AppTagSection
 * @property {number} connectionId
 * @property {() => AppTagChange} change          what Save asks of the app, in remote keys
 * @property {(change: {add?: string[], remove?: string[], create?: string[]}) => void} stage
 * @property {(tagId: number) => AppTagOption|null} bothWaysOption  the option a pick of this tag here moves to
 * @property {(option: AppTagOption) => void} select
 * @property {() => string} name
 * @property {(message: string) => void} showError
 * @property {() => void} destroy
 */

/**
 * The name Sonarr, Radarr and Lidarr store for a typed one, as `ServarrTagName::fromLabel()`
 * builds it: lowercase words joined by dashes, with apostrophes dropped.
 *
 * @param {string} label
 * @returns {string}
 */
export function servarrTagName(label) {
    return String(label).trim().toLowerCase()
        .replace(/['’]/gu, "")
        .replace(/[^\p{L}\p{N}]+/gu, "-")
        .replace(/^-+|-+$/g, "");
}

/**
 * The `app_tag_changes` field's value: the sections that change something, or an empty
 * string, which the server reads as no app change.
 *
 * @param {AppTagSection[]} sections
 * @returns {string}
 */
export function appTagChangesValue(sections) {
    const changes = sections.map((section) => section.change())
        .filter((change) => change.add.length + change.remove.length + change.create.length > 0);

    return changes.length === 0 ? "" : JSON.stringify(changes);
}

/**
 * Builds one app section into the section element the partial renders.
 *
 * @param {AppTagSectionConfig} config
 * @param {HTMLElement} root   the `[data-app-tag-section]` element
 * @param {() => void} onChange
 * @returns {AppTagSection}
 */
export function createAppTagSection(config, root, onChange) {
    const options = Array.isArray(config.options) ? config.options : [];
    const noun = String(config.tag_noun || "tag");
    const appName = String(config.name || "");
    /** @type {Map<string, AppTagOption>} */
    const byValue = new Map(options.map((option) => [String(option.remote_name).toLowerCase(), option]));
    /** @type {Map<string, AppTagOption>} */
    const byKey = new Map(options.map((option) => [String(option.remote_key), option]));
    const hidden = Array.isArray(config.hidden_tags) ? config.hidden_tags : [];

    /** @param {string} value @returns {AppTagOption|undefined} */
    const optionFor = (value) => byValue.get(String(value).toLowerCase());
    /** @param {HiddenAppTag} tag @returns {AppTagOption|undefined} */
    const hiddenOption = (tag) => options.find((option) => option.links.some((link) => link.mapping_id === tag.mapping_id));
    /** @param {string} typed @returns {string} */
    const createdName = (typed) => (config.normalize_names ? servarrTagName(typed) : String(typed).trim());

    /** @type {string[]} */
    let values = options.filter((option) => option.current).map((option) => option.remote_name);

    const pickerHost = /** @type {HTMLElement} */ (root.querySelector("[data-app-tag-picker]"));
    const changesHost = root.querySelector("[data-app-tag-warnings]");
    const statusHost = root.querySelector("[data-app-tag-status]");
    const countHost = root.querySelector("[data-app-tag-count]");

    /** A tag the app still holds keeps its token, muted, with the control that shows it here again. */
    const hiddenByValue = new Map();
    /** A hidden tag the app no longer holds is a fixed token, because there is nothing to remove. */
    const fixedTokens = [];
    hidden.forEach((tag) => {
        const option = hiddenOption(tag);
        if (option?.current) {
            hiddenByValue.set(option.remote_name.toLowerCase(), tag);
            return;
        }
        fixedTokens.push(hiddenToken(tag));
    });

    /**
     * @param {HiddenAppTag} tag
     * @returns {HTMLElement}
     */
    function hiddenToken(tag) {
        const token = document.createElement("span");
        token.className = "token-field-token";
        const label = document.createElement("span");
        label.className = "token-field-label";
        label.textContent = tag.label;
        token.appendChild(label);
        decorateTagChip(token, tag, label);
        markHidden(token, tag);
        return token;
    }

    /**
     * Mutes a token and gives it Show here, which the modal posts with the link's id.
     * @param {HTMLElement} token
     * @param {HiddenAppTag} tag
     */
    function markHidden(token, tag) {
        token.classList.add("title-tag-editor-hidden-token");
        token.dataset.tooltip = `Hidden on this title. ${appName} keeps the ${noun}.`;
        const show = document.createElement("button");
        show.type = "button";
        show.className = "btn btn--link title-tag-editor-show";
        show.dataset.appTagShow = String(tag.mapping_id);
        show.dataset.appTagLabel = tag.label;
        show.textContent = "Show Here";
        // A token ends in its remove control, so Show Here goes before it.
        token.insertBefore(show, token.querySelector(".token-field-remove"));
    }

    /**
     * The menu's rows for the typed text: every tag not chosen, then the create row when the
     * text names none of them.
     * @param {string} query
     * @returns {{value: string, label: string}[]}
     */
    const menuItems = (query) => {
        const taken = new Set(values.map((value) => value.toLowerCase()));
        const items = options
            .filter((option) => !taken.has(option.remote_name.toLowerCase()))
            .map((option) => ({value: option.remote_name, label: option.label}));
        const typed = String(query || "").trim();
        const name = createdName(typed);
        const needle = typed.toLowerCase();
        const named = [needle, name.toLowerCase()];
        const clashes = options.some((option) => named.includes(option.remote_name.toLowerCase()) || option.label.toLowerCase() === needle)
            || named.some((value) => taken.has(value));
        if (typed === "" || name === "" || clashes) {
            return items;
        }
        const others = items.some((item) => item.value.toLowerCase().includes(needle) || item.label.toLowerCase().includes(needle));
        items.push({value: (others ? CREATE_MARK : "") + typed, label: `Create “${isolate(name)}” in ${isolate(appName)}`});
        return items;
    };

    /**
     * Each picked value as the option it names, or as the name Save creates in the app.
     * @param {string[]} next
     * @returns {string[]}
     */
    const resolve = (next) => {
        const seen = new Set();
        const resolved = [];
        next.forEach((raw) => {
            const value = String(raw).replace(CREATE_MARK, "");
            const name = optionFor(value)?.remote_name ?? optionFor(createdName(value))?.remote_name ?? createdName(value);
            if (name !== "" && !seen.has(name.toLowerCase())) {
                seen.add(name.toLowerCase());
                resolved.push(name);
            }
        });
        return resolved;
    };

    /** @param {HTMLElement} chip @param {string} value */
    const decorate = (chip, value) => {
        const option = optionFor(value);
        const label = chip.querySelector(".token-field-label");
        decorateTagChip(chip, option || {}, label);
        const notes = [];
        if (option && option.remote_name !== option.label) {
            notes.push(`${appName} names it ${isolate(option.remote_name)}.`);
        }
        if (!option) {
            notes.push(`Save creates this ${noun} in ${isolate(appName)}.`);
        } else if (!option.current) {
            notes.push(`Save adds this ${noun} to ${isolate(appName)}.`);
        }
        if (!option || !option.current) {
            chip.classList.add("title-tag-editor-staged");
        }
        if (notes.length > 0) {
            chip.dataset.tooltip = notes.join(" ");
        }
        const hiddenTag = hiddenByValue.get(String(value).toLowerCase());
        if (hiddenTag) {
            markHidden(chip, hiddenTag);
        }
    };

    pickerHost.classList.add("ttag-token-picker");
    const box = document.createElement("div");
    box.className = "token-field--stacked";
    pickerHost.replaceChildren(box);
    const placeholder = `Search ${isolate(appName)} ${noun}s…`;
    const field = createTokenField(box, {
        values,
        library: (query) => Promise.resolve({items: menuItems(query)}),
        labelFor: (value) => optionFor(value)?.label || value,
        decorate,
        freeText: false,
        fixedTokens,
        keepPlaceholder: true,
        label: placeholder,
        placeholder,
        onChange: (next) => {
            const resolved = resolve(next);
            values = resolved;
            if (resolved.join("\u0000") !== next.join("\u0000")) {
                field.setValues(resolved);
            }
            settle();
        },
    });

    /** @returns {AppTagChange} */
    const change = () => {
        const chosen = new Set(values.map((value) => value.toLowerCase()));
        return {
            connection_id: Number(config.connection_id),
            add: values.map(optionFor).filter((option) => option && !option.current).map((option) => option.remote_key),
            remove: options.filter((option) => option.current && !chosen.has(option.remote_name.toLowerCase())).map((option) => option.remote_key),
            create: values.filter((value) => !optionFor(value)),
        };
    };

    /** Lists each staged change that has something to say, under the picker. */
    const renderChanges = () => {
        if (!(changesHost instanceof HTMLElement)) {
            return;
        }
        const staged = change();
        const blocks = [];
        staged.remove.forEach((key) => {
            const option = /** @type {AppTagOption} */ (byKey.get(key));
            blocks.push(changeBlock(`Save removes ${isolate(option.label)} from ${isolate(appName)}.`, option.remove_warnings, option));
        });
        staged.add.forEach((key) => {
            const option = /** @type {AppTagOption} */ (byKey.get(key));
            if (option.add_warnings.length > 0) {
                blocks.push(changeBlock(`Save adds ${isolate(option.label)} to ${isolate(appName)}.`, option.add_warnings, null));
            }
        });
        changesHost.replaceChildren(...blocks);
    };

    /**
     * One staged change: what Save does, what the app says about it, and Undo for a removal,
     * whose token is no longer in the field.
     * @param {string} summary
     * @param {string[]} warnings
     * @param {AppTagOption|null} restore
     * @returns {HTMLElement}
     */
    const changeBlock = (summary, warnings, restore) => {
        const block = document.createElement("div");
        block.className = "title-tag-editor-change";
        const head = document.createElement("p");
        head.className = "title-tag-editor-change-head";
        head.textContent = summary;
        if (restore) {
            const undo = document.createElement("button");
            undo.type = "button";
            undo.className = "btn btn--link";
            undo.textContent = "Undo";
            undo.addEventListener("click", () => select(restore));
            head.append(" ", undo);
        }
        block.appendChild(head);
        warnings.forEach((warning) => {
            const line = document.createElement("p");
            setInlineStatus(line, warning, {tone: "warning"});
            line.classList.add("inline-status--sm");
            block.appendChild(line);
        });
        return block;
    };

    const settle = () => {
        renderChanges();
        if (countHost) {
            countHost.textContent = String(values.length);
        }
        onChange();
    };

    /** @param {AppTagOption} option */
    const select = (option) => {
        if (values.some((value) => value.toLowerCase() === option.remote_name.toLowerCase())) {
            return;
        }
        values = [...values, option.remote_name];
        field.setValues(values);
        settle();
    };

    renderChanges();

    return {
        connectionId: Number(config.connection_id),
        change,
        stage(staged) {
            const removed = new Set((staged.remove || []).map((key) => byKey.get(String(key))?.remote_name.toLowerCase()));
            const added = [...(staged.add || []).map((key) => byKey.get(String(key))?.remote_name || ""), ...(staged.create || [])];
            values = resolve([...values.filter((value) => !removed.has(value.toLowerCase())), ...added]);
            field.setValues(values);
            settle();
        },
        bothWaysOption(tagId) {
            return options.find((option) => option.links.some((link) => link.tag_id === tagId
                && link.direction === BOTH_WAYS && link.enabled && !link.hidden)) || null;
        },
        select,
        name: () => appName,
        showError(message) {
            setInlineStatus(statusHost, message, {tone: "error"});
        },
        destroy() {
            field.destroy();
            pickerHost.replaceChildren();
            pickerHost.classList.remove("ttag-token-picker");
        },
    };
}
