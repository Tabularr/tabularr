/**
 * The rule dialog of Default Apps on Settings → Desktop, which adds a rule and edits or deletes
 * one.
 *
 * The dialog holds one rule as a draft and draws it again after each change: the group's
 * extensions, the App row for One of Your Apps, and In a Browser for a choice only the desktop
 * app can carry out. Save waits for a complete rule that differs from the stored one. A refused
 * save keeps the dialog open with the reason in its footer.
 *
 * A browser has no apps of its own, so it offers the names rules already use, and One of Your
 * Apps is unavailable while there are none.
 */

import {registerActions} from "app/actions";
import {createComboBox} from "app/combobox";
import {confirmDialog} from "app/confirm";
import {optionNameHtml} from "app/core";
import {countText, formatCount} from "app/count-formatter";
import {KIND_USER_APP, missingAppLine, openingGroups, openingRules, ruleOf, sendRuleChange, thisComputersApps} from "app/default-apps";
import {gateCommit, refreshCommit} from "app/dialog-commit";
import {setInlineStatus} from "app/inline-status";
import {joinedList} from "app/list-words";
import {closeModal, openModal, wireModalBackdropClose} from "app/settings-editor-core";

/**
 * The token an extension field writes a group as, such as `@video`, which the Files list shows
 * after the group's title.
 *
 * @param {string} name
 * @returns {string}
 */
export function groupToken(name) {
    return "@" + name;
}

/** How many extensions a line names before it counts them, as `OpeningRuleText` does. */
const NAMED_EXTENSIONS = 5;

/** The kinds every browser can show, which need no browser choice. */
const VIEW_KINDS = ["preview", "subtitle_manager"];

/** @typedef {{id: string, group: string, kind: string, browser: string, app: string, isLast: boolean}} RuleDraft */

/** @type {{draft: RuleDraft, baseline: string, saving: boolean, openerId: string}} */
const dialog = {draft: emptyDraft(), baseline: "", saving: false, openerId: ""};

/** @type {import("app/combobox").ComboboxApi | null} */
let groupBox = null;

/** @type {import("app/combobox").ComboboxApi | null} */
let appBox = null;

/** @type {HTMLElement | null} The dialog the lists above were built in. */
let wired = null;

/** @returns {RuleDraft} */
function emptyDraft() {
    return {id: "", group: "", kind: "preview", browser: "", app: "", isLast: false};
}

/** @returns {HTMLElement | null} */
function modal() {
    return document.getElementById("opening-rule-modal");
}

/** @param {string} id @param {boolean} shown */
function show(id, shown) {
    const element = document.getElementById(id);
    if (element) {
        element.hidden = !shown;
    }
}

/** @param {string} id @param {string} text */
function write(id, text) {
    const element = document.getElementById(id);
    if (element) {
        element.textContent = text;
    }
}

/** @param {string} kind @returns {boolean} */
function isView(kind) {
    return VIEW_KINDS.includes(kind);
}

/**
 * The app names this rule can choose: this computer's in the desktop app, and in a browser the
 * ones rules already use. The rule's own app is always one of them.
 *
 * @returns {string[]}
 */
function appChoices() {
    const names = thisComputersApps()
        ?? openingRules().filter((rule) => rule.kind === KIND_USER_APP && rule.app !== "").map((rule) => rule.app);
    const own = dialog.draft.app === "" ? [] : [dialog.draft.app];

    return [...new Set([...names, ...own])];
}

/**
 * What the draft's group has, what is left of it after the rules above, and which rules took the
 * rest.
 *
 * @returns {{exists: boolean, left: string[], taken: {extension: string, group: string}[]}}
 */
function claimOf() {
    const {draft} = dialog;
    const groups = new Map(openingGroups().map((group) => [group.name, group.extensions]));
    const rules = openingRules();
    const at = draft.id === "" ? rules.length - 1 : rules.findIndex((rule) => rule.id === draft.id);
    /** @type {Map<string, string>} */
    const claimedBy = new Map();
    rules.slice(0, Math.max(0, at)).forEach((rule) => {
        (groups.get(rule.group) ?? []).forEach((extension) => {
            if (!claimedBy.has(extension)) {
                claimedBy.set(extension, rule.group);
            }
        });
    });
    const own = groups.get(draft.group);

    return {
        exists: own !== undefined,
        left: (own ?? []).filter((extension) => !claimedBy.has(extension)),
        taken: (own ?? []).filter((extension) => claimedBy.has(extension))
            .map((extension) => ({extension, group: claimedBy.get(extension) ?? ""})),
    };
}

/** What the draft's files are, as the line under the list of groups. @returns {string} */
function filesLine() {
    const {group} = dialog.draft;
    const {exists, left, taken} = claimOf();
    const named = taken.length > NAMED_EXTENSIONS ? `${formatCount(taken.length)} of its extensions` : joinedList(taken.map((entry) => entry.extension));
    if (!exists) {
        return `Opens nothing. The group ${group} no longer exists.`;
    }
    if (left.length === 0 && taken.length === 0) {
        return `Opens nothing. The group ${group} has no extensions.`;
    }
    if (left.length === 0) {
        const groups = [...new Set(taken.map((entry) => entry.group))];
        const all = taken.length > NAMED_EXTENSIONS ? `all ${named}` : named;

        return `Opens nothing. The ${joinedList(groups)} ${groups.length === 1 ? "rule above opens" : "rules above open"} ${all}.`;
    }

    return `${countText(left.length, "extension", "extensions")}: ${left.join(", ")}.`
        + (taken.length === 0 ? "" : ` Rules above open ${named}.`);
}

/** What the draft still needs before it can be saved, or "". @returns {string} */
function missingPart() {
    const {draft} = dialog;
    if (draft.group === "" && !draft.isLast) {
        return "Choose the files to open.";
    }
    if (draft.kind === KIND_USER_APP && draft.app === "") {
        return appChoices().length === 0 ? "Name an app under Your Apps first." : "Choose an app.";
    }
    return "";
}

/** @returns {boolean} Whether the draft differs from what the dialog opened on. */
function isChanged() {
    return JSON.stringify(dialog.draft) !== dialog.baseline;
}

/** Draws the parts of the dialog that follow the draft. */
function draw() {
    const root = modal();
    if (!root) {
        return;
    }
    const {draft} = dialog;
    show("opening-rule-fixed", draft.isLast);
    show("opening-rule-group", !draft.isLast);
    show("opening-rule-files", !draft.isLast && draft.group !== "");
    show("opening-rule-files-desc", !draft.isLast && draft.group !== "");
    if (!draft.isLast && draft.group !== "") {
        const usedBy = openingGroups().find((group) => group.name === draft.group)?.usedBy ?? [];
        write("opening-rule-extensions", filesLine());
        write("opening-rule-used-by", usedBy.length === 0 ? "" : `Scanning uses this group too, in ${joinedList(usedBy)}.`);
    }

    const names = appChoices();
    root.querySelectorAll("[data-opening-choice]").forEach((choice) => {
        const input = choice.querySelector("input");
        if (!(choice instanceof HTMLElement) || !(input instanceof HTMLInputElement)) {
            return;
        }
        input.checked = input.value === draft.kind;
        const text = choice.querySelector("[data-browser-text]");
        if (input.value !== KIND_USER_APP || !(text instanceof HTMLElement)) {
            return;
        }
        const unavailable = thisComputersApps() === null && names.length === 0 && draft.kind !== KIND_USER_APP;
        input.disabled = unavailable;
        choice.classList.toggle("is-unavailable", unavailable);
        // The effect keeps the marks of the names it holds, which the page wrote, and the browser's
        // sentence is plain text.
        text.dataset.effect ??= text.innerHTML;
        if (unavailable) {
            text.textContent = text.dataset.browserText ?? "";
        } else {
            text.innerHTML = text.dataset.effect;
        }
    });

    show("opening-rule-app-row", draft.kind === KIND_USER_APP);
    appBox?.setOptions(names.map((name) => ({value: name, label: name})), draft.app);
    setInlineStatus(document.getElementById("opening-rule-missing-app"), missingAppLine(draft), {tone: "warning"});

    show("opening-rule-browser-row", !isView(draft.kind));
    root.querySelectorAll("input[name='opening-rule-browser']").forEach((input) => {
        if (input instanceof HTMLInputElement) {
            input.checked = input.value === draft.browser;
        }
    });

    setInlineStatus(document.getElementById("opening-rule-status"), missingPart());
    const scope = root.querySelector(".modal-content");
    if (scope instanceof HTMLElement) {
        refreshCommit(scope);
    }
}

/** Builds the two lists, the backdrop's close, and the Save gate, once per dialog on the page. */
function wire() {
    const root = modal();
    if (!root || root === wired) {
        return;
    }
    wired = root;
    const groupHost = document.getElementById("opening-rule-group");
    const appHost = document.getElementById("opening-rule-app");
    const scope = root.querySelector(".modal-content");
    if (!groupHost || !appHost || !(scope instanceof HTMLElement)) {
        return;
    }
    groupBox = createComboBox({
        container: groupHost,
        options: [],
        selectedValue: "",
        placeholder: "Choose…",
        ariaLabel: "Files",
        registryId: "opening-rule-group-list",
        checkmark: true,
        onChange: (value) => {
            dialog.draft.group = String(value);
            draw();
        },
    });
    appBox = createComboBox({
        container: appHost,
        options: [],
        selectedValue: "",
        placeholder: "Choose…",
        ariaLabel: "App",
        registryId: "opening-rule-app-list",
        checkmark: true,
        emptyMessageHtml: `You have no apps yet. Add one in the ${optionNameHtml("Your Apps")} section on this page.`,
        onChange: (value) => {
            dialog.draft.app = String(value);
            draw();
        },
    });
    wireModalBackdropClose(root, () => void requestClose());
    gateCommit(scope, () => {
        const save = document.getElementById("opening-rule-save");
        return save instanceof HTMLButtonElement ? [save] : [];
    }, () => !dialog.saving && missingPart() === "" && (dialog.draft.id === "" || isChanged()));
}

/**
 * Opens the dialog on a rule, or on a new one.
 *
 * @param {RuleDraft | null} rule
 */
function open(rule) {
    const root = modal();
    if (!root) {
        return;
    }
    wire();
    dialog.draft = rule === null
        ? emptyDraft()
        : {id: rule.id, group: rule.group, kind: rule.kind, browser: rule.browser, app: rule.app, isLast: rule.isLast};
    dialog.baseline = JSON.stringify(dialog.draft);
    dialog.saving = false;
    dialog.openerId = document.activeElement?.id ?? "";

    const isNew = dialog.draft.id === "";
    const heading = root.querySelector(".modal-title");
    heading?.lastChild?.replaceWith(document.createTextNode(isNew ? "Add Rule" : "Edit Rule"));
    write("opening-rule-save", isNew ? "Add" : "Save");
    show("opening-rule-delete", !isNew && !dialog.draft.isLast);
    // Each group shows its token, such as @video, which is how an extension field writes it.
    const groups = openingGroups().map((group) => ({value: group.name, label: group.title, hint: groupToken(group.name)}));
    if (dialog.draft.group !== "" && !dialog.draft.isLast && !groups.some((group) => group.value === dialog.draft.group)) {
        groups.push({value: dialog.draft.group, label: rule === null ? dialog.draft.group : openingRules().find((entry) => entry.id === rule.id)?.title ?? dialog.draft.group});
    }
    groupBox?.setOptions(groups, dialog.draft.isLast ? "" : dialog.draft.group);
    draw();
    openModal(root);
    if (isNew) {
        document.getElementById("opening-rule-group-list-input")?.focus();
    } else {
        const checked = root.querySelector("input[name='opening-rule-kind']:checked");
        if (checked instanceof HTMLElement) {
            checked.focus();
        }
    }
}

/** @param {string} focusId What takes focus once the dialog is gone. */
function close(focusId) {
    const root = modal();
    if (root) {
        closeModal(root);
    }
    document.getElementById(focusId)?.focus();
}

/** Closes the dialog, first asking when it holds changes no save has stored. */
async function requestClose() {
    if (!isChanged() || await confirmDialog({
        title: "Discard Changes",
        message: "This closes the dialog without saving the rule's changes.",
        variant: "warning",
        okLabel: "Discard",
    })) {
        close(dialog.openerId);
    }
}

/**
 * Sends the dialog's change and closes it, or keeps it open with the reason it was refused.
 *
 * @param {() => Promise<{ok: boolean, message: string}>} send
 * @param {() => string} focusId What takes focus after the change, read once the card is redrawn.
 */
async function commit(send, focusId) {
    if (dialog.saving) {
        return;
    }
    dialog.saving = true;
    const root = modal();
    const buttons = root ? [...root.querySelectorAll("#opening-rule-save, #opening-rule-delete")] : [];
    buttons.forEach((button) => {
        if (button instanceof HTMLButtonElement) {
            button.disabled = true;
        }
    });
    const {ok, message} = await send();
    dialog.saving = false;
    buttons.forEach((button) => {
        if (button instanceof HTMLButtonElement) {
            button.disabled = false;
        }
    });
    if (ok) {
        close(focusId());
        return;
    }
    draw();
    setInlineStatus(document.getElementById("opening-rule-status"), message, {tone: "error"});
}

/** Saves the draft, as a new rule or in place of the stored one. */
function save() {
    const {draft} = dialog;
    if (missingPart() !== "") {
        return;
    }
    const before = new Set(openingRules().map((rule) => rule.id));
    const fields = new URLSearchParams({group: draft.group, kind: draft.kind, browser_fallback: draft.browser, user_app_name: draft.app});
    void commit(
        () => draft.id === ""
            ? sendRuleChange("POST", "", fields)
            : sendRuleChange("PUT", `/${encodeURIComponent(draft.id)}`, fields),
        () => {
            const id = draft.id === "" ? openingRules().find((rule) => !before.has(rule.id))?.id ?? "" : draft.id;
            return id === "" ? "opening-rules-add" : `opening-rule-${id}-edit`;
        },
    );
}

registerActions({
    "opening-rule.add": () => open(null),
    "opening-rule.edit": (element) => {
        const rule = ruleOf(element);
        if (rule) {
            open(rule);
        }
    },
    "opening-rule.close": () => void requestClose(),
    "opening-rule.kind-changed": (element) => {
        if (!(element instanceof HTMLInputElement) || !element.checked) {
            return;
        }
        const {draft} = dialog;
        const was = draft.kind;
        draft.kind = element.value;
        // A view every browser shows becomes the browser's choice once a program opens the file.
        if (isView(draft.kind)) {
            draft.browser = "";
        } else if (isView(was)) {
            draft.browser = was;
        }
        draft.app = draft.kind === KIND_USER_APP ? draft.app : "";
        draw();
    },
    "opening-rule.browser-changed": (element) => {
        if (element instanceof HTMLInputElement && element.checked) {
            dialog.draft.browser = element.value;
            draw();
        }
    },
    "opening-rule.save": () => save(),
    "opening-rule.delete": () => {
        const {id} = dialog.draft;
        void commit(() => sendRuleChange("DELETE", `/${encodeURIComponent(id)}`, new URLSearchParams()), () => "opening-rules-add");
    },
});
