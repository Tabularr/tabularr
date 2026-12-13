/**
 * The app sections of the title tag editor: one token picker per app connection that reaches
 * the title, holding the tags that app gives it. It exports `createAppTagSection`,
 * `appTagChangesValue` and `servarrTagName`.
 *
 * A section starts on what the app's satellite row says the title carries. Removing a token
 * stages a removal, and picking a tag stages an add. Typing the name of a tag here, as the tag
 * catalog matches names, offers that tag, drawn as its chip, and Save sends it, linking it to
 * the app first when no link does. Typing a name that is no tag here and that the app does not
 * hold offers to create it, and Save also makes a tag here of that name, linked to it. Save posts
 * every section's staged change as `app_tag_changes`, and the server writes it to the app.
 * docs/TITLE_TAG_SYNC.md "Editing an app's tags on one title" holds the design.
 *
 * A token's value is the app's name for the tag, so the menu finds a tag by that name as well
 * as by the label of the tag here it is linked to. A Servarr tag id would match every digit
 * typed. The app's key is what the payload carries.
 */

import {isolate} from "app/core";
import {formatCount} from "app/count-formatter";
import {setInlineStatus} from "app/inline-status";
import {buildTagChip, decorateTagChip} from "app/tag-chip";
import {createTokenField} from "app/token-field";

/** The link direction that writes a tag here to the app and pulls it back. */
const BOTH_WAYS = "bidirectional";

/** Marks a create row whose typed text other rows also match, so it neither ranks nor highlights first. */
const CREATE_MARK = "\u0000";

/** Starts the value of a tag here that Save sends to the app, followed by the tag's id. */
const SEND_MARK = "\u0001send:";

/**
 * @typedef {{mapping_id: number, tag_id: number, direction: string, enabled: boolean, hidden: boolean}} AppTagLink
 * @typedef {{remote_key: string, remote_name: string, label: string, color: string, icon: string, current: boolean,
 *     linked_tag: number|null, links: AppTagLink[], add_warnings: string[], remove_warnings: string[]}} AppTagOption
 * @typedef {{mapping_id: number, remote_key: string, label: string, color: string, icon: string}} HiddenAppTag
 * @typedef {{tag_id: number, remote_name: string, both_ways: boolean, hidden: boolean}} AppTagLinkOfTag
 * @typedef {{tag_id: number, titles: number}} AppTagTitles
 * @typedef {{connection_id: number, name: string, tag_noun: string, normalize_names: boolean,
 *     options: AppTagOption[], hidden_tags: HiddenAppTag[], tag_links?: AppTagLinkOfTag[], tag_titles?: AppTagTitles[],
 *     save_sends?: number}} AppTagSectionConfig  `save_sends` is how many other titles Save sends a new link's tag to
 * @typedef {{id: number, label: string, color?: string, icon?: string}} LibraryTag
 * @typedef {{tags: LibraryTag[], has: number[]}} SectionLibrary  the tags here, and those the title has
 * @typedef {{connection_id: number, add: string[], remove: string[], create: string[], send?: number[]}} AppTagChange
 */

/**
 * @typedef {Object} AppTagSection
 * @property {number} connectionId
 * @property {() => AppTagChange} change          what Save asks of the app, in remote keys
 * @property {(change: {add?: string[], remove?: string[], create?: string[], send?: number[]}) => void} stage
 * @property {(tagId: number) => AppTagOption|null} bothWaysOption  the catalog option a pick of this tag here moves to
 * @property {(tagId: number) => string|null} bothWaysValue  the value a pick of this tag here moves to, with or without a catalog option
 * @property {(value: string) => boolean} adds  whether Save adds the value to the app
 * @property {(option: AppTagOption|string) => void} select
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
        .filter((change) => change.add.length + change.remove.length + change.create.length + (change.send || []).length > 0);

    return changes.length === 0 ? "" : JSON.stringify(changes);
}

/**
 * A tag label as the tag catalog compares it, with its spaces collapsed and its case folded, as
 * `TitleTagService::normalizeLabel()` does.
 *
 * @param {string} label
 * @returns {string}
 */
export function normalizedTagLabel(label) {
    return String(label).trim().replace(/\s+/gu, " ").toLowerCase();
}

/**
 * Builds one app section into the section element the partial renders.
 *
 * @param {AppTagSectionConfig} config
 * @param {HTMLElement} root   the `[data-app-tag-section]` element
 * @param {() => void} onChange
 * @param {SectionLibrary} [library]  the tags here a typed name is offered as
 * @returns {AppTagSection}
 */
export function createAppTagSection(config, root, onChange, library = {tags: [], has: []}) {
    const options = Array.isArray(config.options) ? config.options : [];
    const libraryTags = Array.isArray(library.tags) ? library.tags : [];
    const titleHas = new Set((Array.isArray(library.has) ? library.has : []).map(Number));
    const tagLinks = Array.isArray(config.tag_links) ? config.tag_links : [];
    /** @type {Map<number, number>} */
    const tagTitles = new Map((Array.isArray(config.tag_titles) ? config.tag_titles : []).map((entry) => [Number(entry.tag_id), Number(entry.titles)]));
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

    /** @param {string} value @returns {boolean} */
    const isSend = (value) => String(value).startsWith(SEND_MARK);
    /** @param {number} tagId @returns {string} */
    const sendValue = (tagId) => SEND_MARK + String(tagId);
    /** @param {string} value @returns {LibraryTag|undefined} */
    const sentTag = (value) => libraryTags.find((tag) => sendValue(Number(tag.id)) === String(value));
    /** @param {string} typed @returns {LibraryTag|undefined} */
    const tagNamed = (typed) => libraryTags.find((tag) => normalizedTagLabel(tag.label) === normalizedTagLabel(typed));
    /** @param {number} tagId @returns {AppTagOption|undefined} the catalog option a link of this tag names */
    const optionOfTag = (tagId) => options.find((option) => option.links.some((link) => link.tag_id === tagId));
    /** @param {number} tagId @returns {AppTagLinkOfTag|undefined} */
    const linkOfTag = (tagId) => tagLinks.find((link) => link.tag_id === tagId);
    /**
     * The app's name a send of the tag adds: its link's, or the one a new link uses.
     * @param {LibraryTag} tag
     * @returns {string}
     */
    const sentName = (tag) => linkOfTag(Number(tag.id))?.remote_name || createdName(tag.label);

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
        const tag = typed === "" ? undefined : tagNamed(typed);
        if (tag) {
            return sendItems(tag, items, taken);
        }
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
     * The menu's rows for a typed name that is a tag here. A tag whose link names a catalog tag
     * already has that tag's row, and an app tag of that name another tag here links to keeps
     * its own row. Otherwise the tag is offered as itself, sent to the app, in place of an
     * unlinked app tag of the name its link would use.
     * @param {LibraryTag} tag
     * @param {{value: string, label: string}[]} items
     * @param {Set<string>} taken
     * @returns {{value: string, label: string}[]}
     */
    const sendItems = (tag, items, taken) => {
        const id = Number(tag.id);
        if (taken.has(sendValue(id).toLowerCase()) || optionOfTag(id)) {
            return items;
        }
        const name = sentName(tag).toLowerCase();
        if (options.some((option) => option.remote_name.toLowerCase() === name && option.linked_tag !== null && option.linked_tag !== id)) {
            return items;
        }
        // The row is named by the tag, so the typed name ranks it first and Enter takes it, and
        // decorateRow draws it as Send, the tag's chip, and the app.
        return [
            {value: sendValue(id), label: tag.label},
            ...items.filter((item) => !(item.value.toLowerCase() === name && optionFor(item.value)?.linked_tag === null)),
        ];
    };

    /**
     * Each picked value as the option it names, or as the name typed for Save to create in the app.
     * @param {string[]} next
     * @returns {string[]}
     */
    const resolve = (next) => {
        const seen = new Set();
        const resolved = [];
        next.forEach((raw) => {
            const value = String(raw).replace(CREATE_MARK, "");
            if (isSend(value)) {
                // A sent tag whose link names a catalog tag is that tag's pick.
                const tag = sentTag(value);
                const option = tag ? optionOfTag(Number(tag.id)) : undefined;
                const kept = option ? option.remote_name : value;
                if (tag && !seen.has(kept.toLowerCase())) {
                    seen.add(kept.toLowerCase());
                    resolved.push(kept);
                }
                return;
            }
            // A created name keeps the spelling typed, which the tag Save makes here takes, and
            // its token shows the name the app stores.
            const option = optionFor(value) ?? optionFor(createdName(value));
            const name = option ? option.remote_name : String(value).trim();
            const key = (option ? option.remote_name : createdName(value)).toLowerCase();
            if (key !== "" && !seen.has(key)) {
                seen.add(key);
                resolved.push(name);
            }
        });
        return resolved;
    };

    /** @param {HTMLElement} chip @param {string} value */
    const decorate = (chip, value) => {
        const label = chip.querySelector(".token-field-label");
        const tag = sentTag(value);
        if (tag) {
            decorateTagChip(chip, tag, label);
            chip.classList.add("title-tag-editor-staged");
            chip.dataset.tooltip = `Save adds this ${noun} to ${isolate(appName)}.`;
            return;
        }
        const option = optionFor(value);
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
        labelFor: (value) => sentTag(value)?.label || optionFor(value)?.label || createdName(value),
        decorate,
        decorateRow: (row, item) => {
            const tag = sentTag(item.value);
            const label = row.querySelector(".menu-item-label");
            if (tag && label) {
                label.replaceChildren("Send ", buildTagChip({label: tag.label, color: tag.color || "", icon: tag.icon || ""}), ` to ${isolate(appName)}`);
            }
        },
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
        const send = values.filter(isSend).map((value) => Number(String(value).slice(SEND_MARK.length)));
        // `send` rides along only when it holds a tag, so a change without one reads as before.
        return {
            connection_id: Number(config.connection_id),
            add: values.map(optionFor).filter((option) => option && !option.current).map((option) => option.remote_key),
            remove: options.filter((option) => option.current && !chosen.has(option.remote_name.toLowerCase())).map((option) => option.remote_key),
            create: values.filter((value) => !isSend(value) && !optionFor(value)),
            ...(send.length > 0 ? {send} : {}),
        };
    };

    /**
     * What Save does with a tag here sent to an app it has no link to, with the titles the new
     * link sends it to: those of the app that have the tag, and this one.
     * @param {LibraryTag} tag
     * @returns {string}
     */
    const linkSummary = (tag) => {
        const id = Number(tag.id);
        const titles = (tagTitles.get(id) || 0) + (titleHas.has(id) ? 0 : 1);
        const label = isolate(tag.label);
        const app = isolate(appName);
        if (titles <= 1) {
            return `Save links ${label} to ${app}, so ${app} gets it on this title and on every title in ${app} that gets ${label} later.`;
        }
        // Save writes this title and sends to at most `save_sends` others, and the queue keeps the
        // rest for the next Sync Title Tags run.
        const sends = Number(config.save_sends) || 0;
        const later = sends > 0 && titles - 1 > sends
            ? ` Save adds it to this title and ${formatCount(sends)} others, and the next Sync Title Tags run adds it to the rest.`
            : "";
        return `Save links ${label} to ${app}, so ${app} gets it on all ${formatCount(titles)} titles in ${app} that have ${label}.${later}`;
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
        (staged.send || []).forEach((tagId) => {
            const tag = libraryTags.find((entry) => Number(entry.id) === tagId);
            if (tag && !linkOfTag(tagId)) {
                blocks.push(changeBlock(linkSummary(tag), [], null));
            }
        });
        staged.create.forEach((typed) => {
            const name = createdName(typed);
            blocks.push(changeBlock(name === typed
                ? `Save creates ${isolate(name)} in ${isolate(appName)}, and a tag of that name here, linked to it.`
                : `Save creates ${isolate(name)} in ${isolate(appName)}, and the tag ${isolate(typed)} here, linked to it.`, [], null));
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

    /** @param {AppTagOption|string} option  a catalog option, or a value such as a sent tag's */
    const select = (option) => {
        const value = typeof option === "string" ? option : option.remote_name;
        if (values.some((held) => held.toLowerCase() === value.toLowerCase())) {
            return;
        }
        values = [...values, value];
        field.setValues(values);
        settle();
    };

    /** @param {number} tagId @returns {AppTagOption|null} */
    const bothWaysOption = (tagId) => options.find((option) => option.links.some((link) => link.tag_id === tagId
        && link.direction === BOTH_WAYS && link.enabled && !link.hidden)) || null;

    renderChanges();

    return {
        connectionId: Number(config.connection_id),
        change,
        stage(staged) {
            const removed = new Set((staged.remove || []).map((key) => byKey.get(String(key))?.remote_name.toLowerCase()));
            const added = [...(staged.add || []).map((key) => byKey.get(String(key))?.remote_name || ""), ...(staged.create || []),
                ...(staged.send || []).map((tagId) => sendValue(Number(tagId)))];
            values = resolve([...values.filter((value) => !removed.has(value.toLowerCase())), ...added]);
            field.setValues(values);
            settle();
        },
        bothWaysOption,
        bothWaysValue(tagId) {
            const option = bothWaysOption(tagId);
            if (option) {
                return option.remote_name;
            }
            // A Both Ways link whose app tag is in no catalog yet, as a Plex label no item carries,
            // moves the pick as the tag here, which Save writes to the app at once.
            const linked = tagLinks.some((link) => link.tag_id === tagId && link.both_ways && !link.hidden)
                && libraryTags.some((tag) => Number(tag.id) === tagId);
            return linked ? sendValue(tagId) : null;
        },
        adds(value) {
            const held = values.some((entry) => entry.toLowerCase() === value.toLowerCase());
            return held && (isSend(value) || optionFor(value)?.current === false);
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
