/**
 * The language field: a free-text code with the language's name beside it, and one shared
 * picker that the caret of every field opens.
 *
 * A field is `.lang-field` holding a `.lang-field-input`, a `.lang-field-name` and a
 * `.lang-field-pick` caret. The picker lists the buttons of the dialog's
 * `<template data-lang-options>`, and the names come from the dialog's
 * `<script type="application/json" data-lang-names>`, which holds a code-to-name map or an
 * object whose `languageNames` is one, with the names of the regional tags, such as
 * `English (United States)` for en-US, in its `regionalNames`. A pick writes the input and fires `input` and
 * `change` on it. Edit Tracks and Edit Subtitles' Label table use it.
 */
import {openMenu} from "app/menu-controller";
import {searchFieldHtml} from "app/search-field";
import {languageName} from "app/title-template";

/** @type {HTMLElement | null} */
let languagePopover = null;
/** The template the picker's list was copied from. @type {HTMLTemplateElement | null} */
let listSource = null;
/** The config element the cached names were read from. @type {Element | null} */
let languageNamesSource = null;
/** @type {Record<string, string>} */
let languageNames = {};
/** @type {HTMLInputElement | null} */
let languageTarget = null;
/** @type {import("app/menu-controller").MenuHandle|null} */
let languageMenu = null;
/** @type {((event: Event) => void) | null} */
let languageScrollHandler = null;
let installed = false;

/**
 * The language names the open dialog carries, read once per dialog.
 *
 * @returns {Record<string, string>}
 */
function dialogLanguageNames() {
    const element = document.querySelector("script[data-lang-names]");
    if (element !== languageNamesSource) {
        languageNamesSource = element;
        try {
            const parsed = JSON.parse(element?.textContent || "{}");
            const names = parsed && typeof parsed.languageNames === "object" ? parsed.languageNames : parsed;
            const regional = parsed && typeof parsed.regionalNames === "object" ? parsed.regionalNames : {};
            languageNames = names && typeof names === "object" ? {...names, ...regional} : {};
        } catch {
            languageNames = {};
        }
    }
    return languageNames;
}

/**
 * A language code's display name, or "" for no language and for a code the map does not
 * know, so the field never repeats the code as its own name.
 *
 * @param {string} code @returns {string}
 */
export function languageDisplayName(code) {
    const value = String(code || "").trim();
    const name = languageName(dialogLanguageNames(), value);
    return name.toLowerCase() === value.toLowerCase() ? "" : name;
}

/**
 * A language tag written in the casing tags are written in, whatever casing it came in: the
 * language in lowercase, a script with a capital, and a region in capitals, such as `en-US`,
 * `zh-Hant`, and `es-419`. A place that shows a tag without its name writes it so, the same as
 * the picker does.
 *
 * @param {string} code @returns {string}
 */
export function languageTagText(code) {
    return String(code || "").trim().split("-").map((part, index) => {
        if (index > 0 && /^[a-z]{4}$/i.test(part)) {
            return part.charAt(0).toUpperCase() + part.slice(1).toLowerCase();
        }
        return index > 0 && part.length === 2 ? part.toUpperCase() : part.toLowerCase();
    }).join("-");
}

/**
 * Shows the name of the language a field holds beside its code, and gives the input the
 * length of its code, or of its placeholder while empty, as `--lang-field-chars`. The
 * stylesheet sizes the input from it where the browser has no `field-sizing`.
 *
 * @param {HTMLElement} field  the `.lang-field`
 */
export function syncLanguageName(field) {
    const input = field.querySelector(".lang-field-input");
    const name = field.querySelector(".lang-field-name");
    if (!(input instanceof HTMLInputElement) || !(name instanceof HTMLElement)) {
        return;
    }
    const code = input.value.trim();
    if (name.dataset.code === code) {
        return;
    }
    name.dataset.code = code;
    name.textContent = languageDisplayName(code);
    input.style.setProperty("--lang-field-chars", String(Math.max(2, (code === "" ? input.placeholder : code).length)));
}

/** Whether the shared picker is on screen. */
export function languagePickerOpen() {
    return languagePopover instanceof HTMLElement && !languagePopover.hidden;
}

function closeLanguagePopover() {
    languageMenu?.release();
    languageMenu = null;
    if (languagePopover) {
        languagePopover.hidden = true;
    }
    languageTarget = null;
    if (languageScrollHandler) {
        window.removeEventListener("scroll", languageScrollHandler, true);
        languageScrollHandler = null;
    }
}

/** @param {string} value */
function applyLanguage(value) {
    if (languageTarget instanceof HTMLInputElement && value) {
        languageTarget.value = value;
        languageTarget.dispatchEvent(new Event("input", {bubbles: true}));
        languageTarget.dispatchEvent(new Event("change", {bubbles: true}));
        languageTarget.focus();
    }
    closeLanguagePopover();
}

/** Every option the filter leaves on screen, in list order. @returns {HTMLElement[]} */
function visibleLanguageOptions() {
    return languagePopover ? Array.from(languagePopover.querySelectorAll(".lang-field-opt:not([hidden])")) : [];
}

/**
 * Highlights one option and scrolls it into view.
 *
 * `.is-highlighted` is both the picker's keyboard cursor and the marker for the field's
 * current language, so Enter never picks blind.
 *
 * @param {Element|null} option
 */
function setActiveLanguageOption(option) {
    if (!languagePopover) {
        return;
    }
    languagePopover.querySelectorAll(".lang-field-opt.is-highlighted").forEach((el) => el.classList.remove("is-highlighted"));
    if (option instanceof HTMLElement) {
        option.classList.add("is-highlighted");
        option.scrollIntoView({block: "nearest"});
    }
}

/** Moves the keyboard cursor by `step`, wrapping at both ends. @param {number} step */
function moveActiveLanguageOption(step) {
    const options = visibleLanguageOptions();
    if (options.length === 0) {
        return;
    }
    const at = options.findIndex((option) => option.classList.contains("is-highlighted"));
    const next = at === -1
        ? (step > 0 ? 0 : options.length - 1)
        : (at + step + options.length) % options.length;
    setActiveLanguageOption(options[next]);
}

/** @returns {HTMLElement} */
function buildLanguagePopover() {
    const popover = document.createElement("div");
    popover.className = "menu menu--sm menu--fixed lang-field-menu";
    popover.hidden = true;
    // The list holds every language, so it is capped at a menu's height rather than the
    // viewport's that `menu--fixed` allows, and it scrolls under the filter.
    popover.style.maxHeight = "320px";
    popover.innerHTML = '<div class="menu-search">' + searchFieldHtml({small: true, fill: true, attributes: {
        class: "lang-field-filter", placeholder: "Filter…", spellcheck: "false", autocomplete: "off", "aria-label": "Filter languages",
    }}) + '</div><div class="menu-scroll lang-field-list"></div>';
    document.body.appendChild(popover);
    const filter = /** @type {HTMLInputElement} */ (popover.querySelector(".lang-field-filter"));
    filter.addEventListener("input", () => {
        const query = filter.value.trim().toLowerCase();
        popover.querySelectorAll(".lang-field-opt").forEach((element) => {
            const option = /** @type {HTMLElement} */ (element);
            const text = `${option.textContent || ""} ${option.getAttribute("data-value") || ""}`.toLowerCase();
            option.hidden = query !== "" && !text.includes(query);
        });
        popover.querySelectorAll(".lang-field-sep").forEach((separator) => {
            /** @type {HTMLElement} */ (separator).hidden = query !== "";
        });
        // Filtering can hide the cursor, so it lands on the first option left and Enter picks
        // what the list is showing.
        const options = visibleLanguageOptions();
        if (!options.some((option) => option.classList.contains("is-highlighted"))) {
            setActiveLanguageOption(options[0] || null);
        }
    });
    filter.addEventListener("keydown", (event) => {
        if (event.key === "ArrowDown" || event.key === "ArrowUp") {
            event.preventDefault();
            moveActiveLanguageOption(event.key === "ArrowDown" ? 1 : -1);
        } else if (event.key === "Enter") {
            event.preventDefault();
            const active = popover.querySelector(".lang-field-opt.is-highlighted:not([hidden])")
                || popover.querySelector(".lang-field-opt:not([hidden])");
            if (active) {
                applyLanguage(active.getAttribute("data-value") || "");
            }
        }
    });
    popover.querySelector(".lang-field-list")?.addEventListener("click", (event) => {
        const option = event.target instanceof Element ? event.target.closest(".lang-field-opt") : null;
        if (option) {
            applyLanguage(option.getAttribute("data-value") || "");
        }
    });
    return popover;
}

/**
 * The options template of the dialog that holds `field`, else the first on the page.
 *
 * @param {Element} field @returns {HTMLTemplateElement|null}
 */
function optionsTemplate(field) {
    const scope = field.closest("[role='dialog'], .modal") || document;
    const template = scope.querySelector("template[data-lang-options]") || document.querySelector("template[data-lang-options]");
    return template instanceof HTMLTemplateElement ? template : null;
}

/** @param {HTMLElement} button */
function openLanguagePopover(button) {
    // Retargeting an open popover, which the caret of another field does, stacks no second
    // scroll listener on the first.
    if (languageScrollHandler) {
        window.removeEventListener("scroll", languageScrollHandler, true);
        languageScrollHandler = null;
    }
    const popover = languagePopover ??= buildLanguagePopover();
    const list = popover.querySelector(".lang-field-list");
    const template = optionsTemplate(button);
    if (list && template && template !== listSource) {
        listSource = template;
        list.replaceChildren(...template.content.cloneNode(true).childNodes);
    }
    const input = button.closest(".lang-field")?.querySelector(".lang-field-input");
    languageTarget = input instanceof HTMLInputElement ? input : null;
    const filter = /** @type {HTMLInputElement} */ (popover.querySelector(".lang-field-filter"));
    filter.value = "";
    filter.dispatchEvent(new Event("input"));
    popover.hidden = false;
    // The cursor starts on the language the field holds. It runs after the reveal, because
    // scrollIntoView otherwise runs against a hidden list.
    const current = String(languageTarget?.value || "").trim().toLowerCase();
    setActiveLanguageOption(current === ""
        ? null
        : Array.from(popover.querySelectorAll(".lang-field-opt"))
            .find((option) => (option.getAttribute("data-value") || "").toLowerCase() === current) || null);
    const bounds = button.getBoundingClientRect();
    const left = Math.max(4, bounds.right - popover.offsetWidth);
    let top = bounds.bottom + 4;
    if (top + popover.offsetHeight > window.innerHeight - 4) {
        top = Math.max(4, bounds.top - popover.offsetHeight - 4);
    }
    popover.style.left = `${left}px`;
    popover.style.top = `${top}px`;
    filter.focus();
    // The menu controller closes any other open menu and closes the picker on a click outside
    // it and the caret. Escape closes the picker alone and returns focus to the field it was
    // opened for.
    languageMenu = openMenu({element: popover, anchor: button, dismiss: closeLanguagePopover, returnFocus: () => languageTarget});
    languageScrollHandler = (event) => {
        if (!(event.target instanceof Node) || !popover.contains(event.target)) {
            closeLanguagePopover();
        }
    };
    window.addEventListener("scroll", languageScrollHandler, true);
}

/** Installs the document listeners every language field shares. It runs once. */
export function installLanguageField() {
    if (installed) {
        return;
    }
    installed = true;
    document.body.addEventListener("click", (event) => {
        // The name beside the code is part of the field, so a click on it focuses the input.
        const name = event.target instanceof Element ? event.target.closest(".lang-field-name") : null;
        if (name) {
            const input = name.closest(".lang-field")?.querySelector(".lang-field-input");
            if (input instanceof HTMLInputElement) {
                input.focus();
            }
        }
        const button = event.target instanceof Element ? event.target.closest(".lang-field-pick") : null;
        if (button instanceof HTMLElement) {
            event.preventDefault();
            const field = button.closest(".lang-field")?.querySelector(".lang-field-input") || null;
            if (languagePickerOpen() && languageTarget === field) {
                closeLanguagePopover();
            } else {
                openLanguagePopover(button);
            }
        }
    });
}
