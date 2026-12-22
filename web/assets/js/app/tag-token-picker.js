/**
 * One control for every field that chooses a set of tags. It exports
 * `createTagTokenPicker`.
 *
 * A checkbox chip per catalog entry is readable at ten tags and a wall to scroll at two
 * hundred, and four places need this control: the rule outputs, the policy guards, the export
 * scope and the single-title editor. A token input with autosuggest costs one row until
 * something is picked, and the picking is typing.
 *
 * It is a token field from `app/token-field` whose values are tag ids. The menu offers the
 * tags by name, a typed name adds nothing until it is picked, and each token is painted with
 * the tag's own chip color and icon.
 *
 * A locked token is the second half of the idea. A title carries tags it did not get by hand,
 * from a rule or from an integration mapping, and here they are tokens like any other,
 * naming their source in a tooltip and carrying the action that removes them, when there is
 * one. They post nothing, because they are not part of the manual set this control edits.
 *
 * With `sections` the field keeps only its search, and the chosen and locked tokens are drawn
 * under it in one section per source: the tags you added, a rule's, each app's, and the ones
 * several sources assign. The single-title editor draws its tags this way, and each heading
 * says once where its tags came from.
 */

import {isolate, plainText} from "app/core";
import {iconClasses} from "app/icons";
import {serviceIcon} from "app/service-icons";
import {logoElement} from "app/logo";
import {buildTagChip, decorateTagChip} from "app/tag-chip";
import {createTokenField} from "app/token-field";

/**
 * @typedef {Object} TagTokenOption
 * @property {number} id
 * @property {string} label
 * @property {string} [color]
 * @property {string} [icon]
 * @property {boolean} [archived]
 * @property {string} [tooltip]   the chosen token's tooltip, such as the tag's last change
 */

/**
 * @typedef {Object} TagTokenLock
 * @property {number} id
 * @property {string} reason        the token's tooltip, such as "Rule: Anime titles"
 * @property {() => void} [onRemove] when it is absent the token carries no remove control
 * @property {string|null} [origin]  `rule`, an app's connection type such as `plex`, or null for
 *     a tag several sources assign, which picks its section
 * @property {string} [originLabel]  the app's name for an app origin, such as "Plex"
 */

/**
 * @typedef {Object} TagTokenSections
 * @property {HTMLElement} host      takes the sections of the tags you added and a rule's
 * @property {HTMLElement} [after]   takes each app's locked section and the several-source one,
 *     which follow the host's own app sections, or the host when it is absent
 */

/**
 * @typedef {Object} TagTokenPickerConfig
 * @property {HTMLElement} host                an empty container. The picker owns its children.
 * @property {string} name                     the hidden input's name, such as "tag_ids[]"
 * @property {TagTokenOption[]} options
 * @property {number[]} [selected]
 * @property {boolean} [includeArchived=false]
 * @property {TagTokenLock[]} [locked]
 * @property {string} [placeholder]
 * @property {boolean} [showPlaceholderWithTags]
 * @property {boolean} [separateSearch]        the search sits on its own line under the tokens
 * @property {TagTokenSections} [sections]     draws the tokens in one section per source, under the search
 * @property {string} [sectionTitle]           the heading of the chosen tags' section, "Added by you" when absent
 * @property {() => void} [onChange]
 */

/**
 * @typedef {Object} TagTokenPicker
 * @property {() => number[]} getSelected
 * @property {(options: TagTokenOption[], selected?: number[]) => void} setOptions
 * @property {(selected: number[]) => void} setSelected
 * @property {() => void} destroy
 */

/**
 * @param {TagTokenPickerConfig} config
 * @returns {TagTokenPicker}
 */
export function createTagTokenPicker(config) {
    const host = config.host;
    const name = config.name;
    const placeholder = config.placeholder || "Add a tag…";
    let options = Array.isArray(config.options) ? config.options.slice() : [];
    let selected = uniqueIds(config.selected || []);
    const includeArchived = config.includeArchived === true;
    const locked = Array.isArray(config.locked) ? config.locked.slice() : [];
    const separateSearch = config.separateSearch === true;
    const sections = config.sections || null;
    const sectionTitle = typeof config.sectionTitle === "string" && config.sectionTitle !== "" ? config.sectionTitle : "Added by you";

    host.classList.add("ttag-token-picker");

    /** @type {import("app/token-field").TokenField | null} */
    let field = null;
    /** @type {HTMLElement} */
    let valueBox;

    /** @param {number} id @returns {TagTokenOption|undefined} */
    const optionFor = (id) => options.find((option) => Number(option.id) === Number(id));

    /** The tags that may still be picked: not chosen, not locked, and live unless archived ones were asked for. */
    const available = (query) => {
        const lockedIds = new Set(locked.map((lock) => Number(lock.id)));
        const chosen = new Set(selected.map(Number));
        const needle = String(query || "").trim().toLowerCase();

        return options.filter((option) => {
            if (chosen.has(Number(option.id)) || lockedIds.has(Number(option.id))) {
                return false;
            }
            if (option.archived && !includeArchived) {
                return false;
            }
            return needle === "" || String(option.label).toLowerCase().includes(needle);
        });
    };

    /** One hidden input per chosen tag, outside the field, so the form posts the ids as a list. */
    const syncValues = () => {
        valueBox.replaceChildren(...selected.map((id) => {
            const input = document.createElement("input");
            input.type = "hidden";
            input.name = name;
            input.value = String(id);
            return input;
        }));
    };

    /** @param {TagTokenLock} lock @returns {HTMLElement} */
    function lockedToken(lock) {
        const option = optionFor(lock.id);
        const token = document.createElement("span");
        token.className = "token-field-token";
        const label = document.createElement("span");
        label.className = "token-field-label";
        label.textContent = option?.label || String(lock.id);
        token.appendChild(label);
        decorateTagChip(token, option || {}, label);
        // The detail-panel lane's class for a tag nobody applied by hand. The section heading
        // says where it came from, so the token carries no wand.
        token.classList.add("is-automatic");
        token.dataset.tooltip = plainText(lock.reason);
        if (typeof lock.onRemove !== "function") {
            return token;
        }
        const remove = document.createElement("button");
        remove.type = "button";
        remove.className = "token-field-remove";
        remove.tabIndex = -1;
        remove.setAttribute("aria-label", plainText(lock.reason));
        remove.textContent = "×";
        remove.addEventListener("click", (event) => {
            event.preventDefault();
            lock.onRemove?.();
        });
        token.appendChild(remove);

        return token;
    }

    /**
     * A chosen tag's token in its section, which removes the tag from the set.
     * @param {number} id
     * @returns {HTMLElement}
     */
    function chosenToken(id) {
        const option = optionFor(id);
        const name = option?.label || String(id);
        const token = document.createElement("span");
        token.className = "token-field-token";
        const label = document.createElement("span");
        label.className = "token-field-label";
        label.textContent = name;
        token.appendChild(label);
        decorateTagChip(token, option || {}, label);
        if (typeof option?.tooltip === "string" && option.tooltip !== "") {
            token.dataset.tooltip = plainText(option.tooltip);
        }
        const remove = document.createElement("button");
        remove.type = "button";
        remove.className = "token-field-remove";
        remove.setAttribute("aria-label", `Remove ${isolate(name)}`);
        remove.textContent = "×";
        // A pointer press keeps focus where it was, as the field's own × does.
        remove.addEventListener("mousedown", (event) => event.preventDefault());
        remove.addEventListener("click", (event) => {
            event.preventDefault();
            const index = selected.indexOf(id);
            const focused = document.activeElement === remove;
            selected = selected.filter((value) => value !== id);
            changed();
            if (focused) {
                // The redraw dropped the focused ×, so focus moves to the next tag's, else the search.
                const removes = sections?.host.querySelectorAll('[data-ttag-source="manual"] .token-field-remove') || [];
                const next = removes[Math.min(index, removes.length - 1)];
                if (next instanceof HTMLElement) {
                    next.focus();
                } else {
                    field?.focus();
                }
            }
        });
        token.appendChild(remove);

        return token;
    }

    /**
     * One source's section: its heading with the count and the aside, then its tokens.
     * @param {{lead: HTMLElement, title: string, aside?: string, locked?: boolean, source: string}} head
     * @param {HTMLElement[]} tokens
     * @returns {HTMLElement}
     */
    function section(head, tokens) {
        const block = document.createElement("section");
        block.className = "title-tag-editor-source";
        block.dataset.ttagSource = head.source;
        const heading = document.createElement("div");
        heading.className = "title-tag-editor-source-head";
        head.lead.classList.add("title-tag-editor-source-icon");
        const title = document.createElement("span");
        title.className = "title-tag-editor-source-title";
        title.textContent = head.title;
        const count = document.createElement("span");
        count.className = "title-tag-editor-source-count";
        count.textContent = String(tokens.length);
        heading.append(head.lead, title, count);
        if (head.aside) {
            const aside = document.createElement("span");
            aside.className = "title-tag-editor-source-aside";
            if (head.locked) {
                aside.appendChild(glyph("locked"));
            }
            aside.append(head.aside);
            heading.appendChild(aside);
        }
        const chips = document.createElement("div");
        chips.className = "title-tag-editor-source-chips";
        chips.append(...tokens);
        block.append(heading, chips);

        return block;
    }

    /** Draws every section that holds a token, in the order you, rule, each app, several. */
    function renderSections() {
        if (!sections) {
            return;
        }
        const first = [];
        const later = [];
        if (selected.length > 0) {
            first.push(section({lead: glyph("manual-tags"), title: sectionTitle, source: "manual"}, selected.map(chosenToken)));
        }
        const rule = locked.filter((lock) => lock.origin === "rule");
        if (rule.length > 0) {
            first.push(section({
                lead: glyph("automatic-rule"),
                title: "Assigned by a rule",
                aside: "Remove a tag to keep its rule off this title",
                source: "rule",
            }, rule.map(lockedToken)));
        }
        /** @type {Map<string, TagTokenLock[]>} */
        const byApp = new Map();
        locked.forEach((lock) => {
            if (typeof lock.origin === "string" && lock.origin !== "" && lock.origin !== "rule") {
                byApp.set(lock.origin, [...(byApp.get(lock.origin) || []), lock]);
            }
        });
        byApp.forEach((locks, origin) => {
            const app = locks[0].originLabel || origin;
            later.push(section({
                lead: serviceMark(origin),
                title: `From ${app}`,
                aside: `Changed in ${app}`,
                locked: true,
                source: origin,
            }, locks.map(lockedToken)));
        });
        const several = locked.filter((lock) => typeof lock.origin !== "string" || lock.origin === "");
        if (several.length > 0) {
            later.push(section({
                lead: glyph("grouped-items"),
                title: "From several sources",
                aside: "Changed in each source",
                locked: true,
                source: "several",
            }, several.map(lockedToken)));
        }
        if (sections.after) {
            sections.host.replaceChildren(...first);
            sections.after.replaceChildren(...later);
        } else {
            sections.host.replaceChildren(...first, ...later);
        }
    }

    /** The manual set changed: post it, redraw the sections, and tell the host. */
    function changed() {
        syncValues();
        renderSections();
        config.onChange?.();
    }

    function render() {
        field?.destroy();
        host.replaceChildren();
        const box = document.createElement("div");
        if (separateSearch) {
            box.className = "token-field--stacked";
        }
        valueBox = document.createElement("span");
        valueBox.className = "ttag-token-picker-values";
        valueBox.hidden = true;
        host.append(box, valueBox);

        field = createTokenField(box, {
            // With sections the field is the search alone, and a pick joins the set below it.
            values: sections ? [] : selected.map(String),
            library: (query) => Promise.resolve({
                items: available(query).map((option) => ({value: String(option.id), label: option.label})),
            }),
            labelFor: (value) => optionFor(Number(value))?.label || null,
            decorate: (chip, value) => decorateTagChip(chip, optionFor(Number(value)) || {}, chip.querySelector(".token-field-label")),
            decorateRow: (row, item) => {
                const option = optionFor(Number(item.value));
                const label = row.querySelector(".menu-item-label");
                if (option && label) {
                    label.replaceChildren(buildTagChip({label: option.label, color: option.color, icon: option.icon}));
                }
            },
            freeText: false,
            fixedTokens: sections ? [] : locked.map(lockedToken),
            keepPlaceholder: config.showPlaceholderWithTags === true,
            label: placeholder,
            placeholder: placeholder,
            onChange: (values) => {
                if (sections) {
                    if (values.length === 0) {
                        return;
                    }
                    selected = uniqueIds([...selected, ...values]);
                    field?.setValues([]);
                } else {
                    selected = uniqueIds(values);
                }
                changed();
            },
        });
        syncValues();
        renderSections();
    }

    render();

    return {
        getSelected: () => selected.slice(),
        setOptions(nextOptions, nextSelected) {
            options = Array.isArray(nextOptions) ? nextOptions.slice() : [];
            if (nextSelected !== undefined) {
                selected = uniqueIds(nextSelected);
            }
            render();
        },
        // The field keeps its text and focus, so a handler of the field's own change can call it.
        setSelected(nextSelected) {
            selected = uniqueIds(nextSelected);
            if (!sections) {
                field?.setValues(selected.map(String));
            }
            syncValues();
            renderSections();
        },
        destroy() {
            field?.destroy();
            field = null;
            host.replaceChildren();
            host.classList.remove("ttag-token-picker");
            sections?.host.replaceChildren();
            sections?.after?.replaceChildren();
        },
    };
}

/** @param {Array<number|string>} ids @returns {number[]} */
function uniqueIds(ids) {
    const seen = new Set();
    const out = [];
    (Array.isArray(ids) ? ids : []).forEach((id) => {
        const value = Number(id);
        // A negative id is a tag the host makes on save, such as a starter's new tag.
        if (!Number.isInteger(value) || value === 0 || seen.has(value)) {
            return;
        }
        seen.add(value);
        out.push(value);
    });

    return out;
}

/**
 * A cataloged icon as an element.
 * @param {string} name
 * @returns {HTMLElement}
 */
function glyph(name) {
    const icon = document.createElement("i");
    icon.className = iconClasses(name);
    icon.setAttribute("aria-hidden", "true");

    return icon;
}

/**
 * An app's mark, as `App\Web\Presenters\ServiceMark` draws it: its logo, or a letter tile.
 * @param {string} type the connection type, such as `plex`
 * @returns {HTMLElement}
 */
function serviceMark(type) {
    const mark = document.createElement("span");
    mark.className = "settings-mark settings-mark--sm";
    mark.setAttribute("aria-hidden", "true");
    const icon = serviceIcon(type);
    if (icon) {
        mark.appendChild(logoElement(icon.logo, {className: "settings-mark__logo"}));
    } else {
        mark.classList.add("settings-mark--letter");
        mark.textContent = type.slice(0, 1).toUpperCase();
    }

    return mark;
}
