/**
 * The styled confirm dialog every confirmation in the app goes through.
 *
 * It replaces `window.confirm()`, which is reserved for a `beforeunload` URL-change guard.
 * `confirmAsk(options)` resolves with the full result and `confirmDialog(options)` with a
 * boolean, and `window.mediaUi` carries both for an HTMX handler or an inline script.
 *
 * A dialog is built from the canonical `.modal-backdrop`, `.modal-content` and
 * `.modal-slide-in` shell rather than a bespoke one, and each call builds its own, so
 * dialogs stack. The variant colors the plain layout's rule and the OK button. `detail` is a
 * string or an array of {text, variant} segments, so part of a sentence can be colored without
 * raw HTML reaching the DOM, and `list` adds a bulleted list of what an action affects.
 *
 * A checkbox can be required and can escalate, which reveals a heavier warning and relabels
 * OK when it is checked. `toggles` adds plain named checkboxes below it, reported by name. `ConfirmEscalation` carries the reasoning. A type-to-confirm input
 * keeps OK disabled until its value matches. Enter submits, Escape cancels, and Tab is
 * trapped inside the dialog. Focus is captured on open and restored to the trigger on close.
 *
 * `helpDialog` draws the dialog's help button in its top corner, and an option's `help` puts
 * a help popover after its label.
 *
 * `task` makes the dialog wait for the work rather than for the click. `submit` starts the
 * request, and with `waitForExternal` set the dialog resolves only once a Mercure event
 * reports success or failure, but a `submit()` that returns `ok: false` shows its error at
 * once, because a refused request sends no event. Without Mercure it resolves from
 * `submit()`'s own return value. A submit posts through `postForm()` rather than a bare `fetch()`, because every
 * `/ui/*` endpoint validates CSRF.
 *
 * `followJob` makes the dialog wait for a job the request queued, for work that runs longer than
 * a request may, such as a purge. `submit` answers the job's ID as `jobId`, and the dialog shows
 * the job's progress under its text until the job ends. Close then leaves the job running, and
 * the result carries the job's ID with no `jobEnd`, so the caller follows the job itself. A
 * submit that answers no job ID closes the dialog as a plain task does, for a dialog that queues
 * a job for one of its choices only, as Delete Library does when its purge is checked.
 *
 * `signal` lets the caller take the question down. Aborting it resolves an open dialog as a
 * cancel, and a signal that has already aborted opens nothing.
 */

import {parsePayload} from "app/json-payload";
import {escapeHtml, extractErrorMessage} from "app/core";
import {countText} from "app/count-formatter";
import {pushLayer} from "app/escape-layers";
import {randomIllustration} from "app/illustrations";
import {iconClasses, iconGlyph} from "app/icons";
import {inlineStatusHtml, setInlineStatus} from "app/inline-status";
import {modalHelpHtml} from "app/modal-chrome";
import {progressHtml, setProgress} from "app/progress";
import {followJob} from "app/restore-job";

// Variant recipe.

/**
 * @typedef {"primary"|"danger"|"warning"|"success"|"info"} ConfirmVariant
 *
 * @typedef {{
 *   label: string,
 *   checked?: boolean,
 *   required?: boolean,
 *   disabled?: boolean,
 *   reason?: string,
 *   help?: string,
 *   escalate?: ConfirmEscalation | null,
 * }} ConfirmCheckbox
 *
 * `help` is the line under the option that says what it does, because a confirm's option
 * widens what the action takes. `disabled` renders the option as a dead row with `reason` as
 * that line, rather than dropping it. A checkbox that vanishes when the app privately decides
 * it is irrelevant is how somebody ends up unable to find a control they were told exists, and
 * the file-operation dialogs show the same option grayed out with its reason under it. A
 * disabled box always reports unchecked, whatever `checked` says, because it is a promise
 * nothing would keep.
 *
 * An option that widens what an action destroys widens the warning with it. A checkbox
 * that turns "delete the library, keep the files" into "delete the library and every
 * scanned record" while the dialog still describes the gentler action misdescribes what
 * happens, so `escalate` reveals the heavier warning at the moment the option is checked and
 * gates OK behind an acknowledgment.
 *
 * The warning is revealed rather than rendered visible from the start, because showing it
 * unconditionally makes the common reversible case look catastrophic and teaches people to
 * click past a list.
 *
 * Unchecking reverts it, the acknowledgment included, so the warning gates the current choice
 * rather than being paid once.
 *
 * A toggle is a plain option with a name, such as which servers to tell about the change.
 * It cannot be required or escalate, and a disabled one follows the checkbox rule above.
 *
 * @typedef {{
 *   name: string,
 *   label: string,
 *   checked?: boolean,
 *   disabled?: boolean,
 *   reason?: string,
 *   help?: string,
 * }} ConfirmToggle
 *
 * @typedef {{
 *   detail?: string | ConfirmDetailSegment[],
 *   list?: string[],
 *   listLabel?: string,
 *   okLabel?: string,
 *   okVariant?: "danger"|"warning",
 *   acknowledge?: {label: string, required?: boolean} | null,
 * }} ConfirmEscalation
 *
 * `value` is the text the input opens with, selected so typing replaces it.
 *
 * @typedef {{
 *   label?: string,
 *   placeholder?: string,
 *   expected?: string,
 *   value?: string,
 * }} ConfirmInput
 *
 * `submit` receives the dialog's live field state with the request id, because it runs
 * before `confirmAsk` resolves and cannot read `res.checkboxChecked`. With `followJob` it answers
 * the queued job's ID, and `jobStarting` is the line the dialog shows until the job's first
 * progress arrives.
 *
 * @typedef {{
 *   submit: (requestId: string, state: {checkboxChecked: boolean, toggles: Record<string, boolean>, inputValue: string, choice: "ok"|"alt"}) => Promise<{ok?: boolean, error?: string, jobId?: string} | null | undefined>,
 *   requestId?: string,
 *   waitForExternal?: boolean,
 *   followJob?: boolean,
 *   jobStarting?: string,
 *   eventName?: string,
 *   parse?: (detail: unknown) => any,
 *   match?: (payload: any, requestId: string) => boolean,
 *   isSuccess?: (payload: any) => boolean,
 *   isFailure?: (payload: any) => boolean,
 *   errorMessage?: (payload: any) => string,
 *   timeoutMs?: number,
 *   spinnerDelayMs?: number,
 * }} ConfirmTask
 *
 * @typedef {{
 *   text: string,
 *   variant?: ConfirmVariant | "option-name",
 *   break?: boolean,
 * }} ConfirmDetailSegment
 *
 * @typedef {{
 *   title?: string,
 *   message: string,
 *   detail?: string | ConfirmDetailSegment[],
 *   list?: string[],
 *   listLabel?: string,
 *   variant?: ConfirmVariant,
 *   icon?: string,
 *   okLabel?: string,
 *   cancelLabel?: string,
 *   okVariant?: "danger"|"warning",
 *   altOk?: ConfirmAltOk | null,
 *   initialFocus?: "ok"|"cancel",
 *   checkbox?: ConfirmCheckbox | null,
 *   toggles?: ConfirmToggle[],
 *   input?: ConfirmInput | null,
 *   confirmText?: string,
 *   size?: "auto"|"sm"|"md",
 *   backdropClose?: boolean,
 *   escapeClose?: boolean,
 *   task?: ConfirmTask | null,
 *   illustration?: boolean | string,
 *   helpDialog?: string,
 *   signal?: AbortSignal | null,
 * }} ConfirmOptions
 *
 * `jobId` and `jobEnd` come from a task with `followJob`: the job the dialog followed, and how it
 * ended, or null when the person closed the dialog while the job ran.
 *
 * @typedef {{
 *   confirmed: boolean,
 *   choice: "ok"|"alt"|"cancel",
 *   checkboxChecked: boolean,
 *   toggles: Record<string, boolean>,
 *   inputValue: string,
 *   jobId?: string,
 *   jobEnd?: {status: string, message: string} | null,
 * }} ConfirmResult
 *
 * A second action button, for a question with two answers where neither is "no". A dropped
 * file's "Move Here", "Copy Here" and "Cancel" is the case it was added for.
 *
 * It is a second button rather than a second dialog. This app has one modal shell, which
 * docs/STYLE_GUIDELINES.md "Modals" states, and a bespoke three-answer popover beside it
 * would be a second surface to drift out of step with it.
 *
 * The alt button is an alternative commit, so it is `secondary`, the light accent wash, and
 * never a second solid button. `danger` is for a second destructive commit, such as Trash All
 * beside Trash Selected. Any other value reads as `secondary`.
 *
 * The alt button resolves at once unless `runsTask` is true. A task-backed alt action sends
 * its choice to `task.submit` and waits for the result. Read `choice` to distinguish actions.
 *
 * @typedef {{
 *   label: string,
 *   variant?: "secondary"|"danger",
 *   runsTask?: boolean,
 * }} ConfirmAltOk
 */

/** Default Font Awesome icon per variant. */
const VARIANT_ICONS = /** @type {Record<ConfirmVariant, string>} */ ({
    primary: iconGlyph("confirm-prompt"),
    danger: iconGlyph("confirm-danger"),
    warning: iconGlyph("status-warning"),
    success: iconGlyph("status-success"),
    info: iconGlyph("status-info"),
});

/**
 * The label the plain dialog shows over its title. An ordinary question carries none,
 * because the rule in the accent color already says what it is.
 */
const VARIANT_LABELS = /** @type {Partial<Record<ConfirmVariant, string>>} */ ({
    warning: "Warning",
    danger: "Danger",
    info: "Info",
});

/** A list item longer than this, such as a file's name, widens the dialog so it fits a line. */
const WIDE_LIST_ITEM_MIN = 60;

/**
 * Builds and shows a confirm dialog, resolving with the full result.
 *
 * Most callers want the boolean shorthand {@link confirmDialog}.
 * @param {ConfirmOptions} options
 * @returns {Promise<ConfirmResult>}
 */
export function confirmAsk(options) {
    const opts = normalizeOptions(options);

    return new Promise((resolve) => {
        if (opts.signal?.aborted) {
            resolve({confirmed: false, choice: "cancel", checkboxChecked: false, toggles: {}, inputValue: ""});

            return;
        }

        /** @type {HTMLElement | null} */
        const previousFocus = /** @type {HTMLElement | null} */ (document.activeElement);
        let settled = false;

        /** @param {ConfirmResult} result */
        function done(result) {
            if (settled) {
                return;
            }
            settled = true;
            cleanup();
            resolve(result);
            // Restore focus on the next frame, after the dialog is gone.
            requestAnimationFrame(() => {
                if (previousFocus && typeof previousFocus.focus === "function") {
                    try {
                        previousFocus.focus();
                    } catch { /* best-effort */
                    }
                }
            });
        }

        // --- Build DOM from the canonical modal shell ---

        const backdrop = document.createElement("div");
        backdrop.className = "modal-backdrop confirm-backdrop";
        backdrop.setAttribute("role", "dialog");
        backdrop.setAttribute("aria-modal", "true");
        backdrop.setAttribute("aria-labelledby", "confirm-title");

        const content = document.createElement("div");
        // The narrow width is the confirm dialog's own, so only the wider widths add a class.
        const size = confirmSize(opts);
        const hasList = Array.isArray(opts.list) && opts.list.length > 0;
        content.className = "modal-content modal-content--confirm confirm-dialog"
            + (size === "sm" ? "" : " confirm-dialog--" + size) + " confirm-dialog--" + opts.variant;
        content.setAttribute("role", "document");

        const iconClass = opts.icon || VARIANT_ICONS[opts.variant];

        // The illustration is a random SVG from the variant's pool in
        // SettingsRegistry::ILLUSTRATION_POOLS. It is an empty string when the variant has
        // no pool, the caller opted out, or Settings turns illustrations off, which empties
        // every pool.
        const illustrationUrl = opts.illustration ? randomIllustration(opts.illustration) : "";
        // A warning or danger confirm with a robot is the centered alert, and every other
        // confirm is the plain dialog. Both put the title in the body.
        const layout = alertLayout(opts.variant, illustrationUrl);
        content.classList.add("confirm-dialog--" + layout);

        // The body is the message and the detail. `detail` is a plain string
        // written as one <p> through textContent, or an array of {text, variant} segments
        // rendered as <span>s inside one <p>, so a caller colors part of a sentence without
        // raw HTML reaching the DOM.
        /** @type {string} */
        let detailHtml = "";
        if (Array.isArray(opts.detail)) {
            if (opts.detail.length > 0) {
                detailHtml = '<p class="confirm-dialog__detail confirm-dialog__detail--rich"></p>';
            }
        } else if (opts.detail) {
            detailHtml = '<p class="confirm-dialog__detail"></p>';
        }

        // The optional bulleted list, such as what an action deletes, in a well with its label.
        /** @type {string} */
        let listHtml = "";
        if (hasList) {
            listHtml = '<div class="confirm-dialog__well">'
                + (opts.listLabel ? '<p class="confirm-dialog__list-label"></p>' : "")
                + '<ul class="confirm-dialog__list"></ul></div>';
        }

        /** @type {string} */
        let checkboxHtml = "";
        if (opts.checkbox) {
            checkboxHtml = optionRowHtml(opts.checkbox, "confirm-checkbox-note");
        }

        // The optional escalation block is built hidden and revealed by the checkbox. It is
        // built up front rather than injected on demand, so the reveal is one `hidden` flip
        // and the acknowledgment input keeps its identity across toggles.
        /** @type {ConfirmEscalation | null} */
        const escalation = opts.checkbox && opts.checkbox.escalate ? opts.checkbox.escalate : null;
        /** @type {string} */
        let escalationHtml = "";
        const hasEscalationDetail = escalation !== null && (Array.isArray(escalation.detail)
            ? escalation.detail.length > 0
            : Boolean(escalation.detail));
        const hasEscalationList = escalation !== null && Array.isArray(escalation.list) && escalation.list.length > 0;
        // An escalation that only repaints OK reveals nothing, so it draws no block.
        if (escalation && (hasEscalationDetail || hasEscalationList || escalation.acknowledge)) {
            escalationHtml = ""
                + '<div class="confirm-dialog__escalation" hidden>'
                + (hasEscalationDetail
                    ? '  <p class="confirm-dialog__detail confirm-dialog__escalation-detail' + (Array.isArray(escalation.detail) ? " confirm-dialog__detail--rich" : "") + '"></p>'
                    : "")
                + (hasEscalationList && escalation.listLabel
                    ? '  <p class="confirm-dialog__list-label confirm-dialog__escalation-list-label"></p>'
                    : "")
                + (hasEscalationList
                    ? '  <ul class="confirm-dialog__list confirm-dialog__escalation-list"></ul>'
                    : "")
                + (escalation.acknowledge
                    ? '  <label class="confirm-dialog__field confirm-dialog__checkbox confirm-dialog__ack">'
                    + '    <input type="checkbox">'
                    + '    <span class="confirm-dialog__checkbox-label"></span>'
                    + "  </label>"
                    : "")
                + "</div>";
        }

        // Toggles come after the escalation, so the warning a checkbox reveals stays under
        // that checkbox. Each row is found again by its `data-toggle-name`.
        const toggles = Array.isArray(opts.toggles) ? opts.toggles.filter((toggle) => toggle && toggle.name) : [];
        const togglesHtml = toggles
            .map((toggle, index) => optionRowHtml(toggle, `confirm-toggle-note-${index}`, toggle.name))
            .join("");

        /** @type {string} */
        let inputHtml = "";
        if (opts.input) {
            inputHtml = ""
                + '<label class="confirm-dialog__field confirm-dialog__input-row">'
                + '  <span class="confirm-dialog__input-label"></span>'
                + '  <input type="text" class="confirm-dialog__input" autocomplete="off">'
                + "</label>";
        }

        const optionsHtml = checkboxHtml + escalationHtml + togglesHtml;
        const tailHtml = ""
            + (opts.confirmText ? '<p class="confirm-dialog__confirm-text"></p>' : "")
            + optionsHtml
            + inputHtml
            + (opts.task?.followJob
                ? '<div class="confirm-dialog__progress" role="status" aria-live="polite" hidden>'
                    + inlineStatusHtml("", {extra: "confirm-dialog__progress-line", tag: "p"})
                    + progressHtml(0)
                    + "</div>"
                : "")
            + (opts.task ? inlineStatusHtml("", {extra: "confirm-dialog__error", role: "alert", tag: "p"}) : "");

        // The title is the dialog's label. Without one the message is, and it takes the
        // title's place and size.
        const titleHtml = opts.title ? '<h2 class="confirm-dialog__title" id="confirm-title"></h2>' : "";
        const variantLabel = VARIANT_LABELS[opts.variant] || "";
        let leadHtml = "";
        if (layout === "alert") {
            leadHtml = '<div class="confirm-dialog__art"><img class="confirm-dialog__illustration" src="'
                + escapeHtml(illustrationUrl) + '" alt="" aria-hidden="true" width="500" height="300"></div>';
        } else if (variantLabel) {
            leadHtml = '<p class="confirm-dialog__label"><i class="fa-solid ' + escapeHtml(iconClass)
                + '" aria-hidden="true"></i>' + escapeHtml(variantLabel) + "</p>";
        }
        const bodyHtml = leadHtml
            + '<div class="confirm-dialog__text">'
            + titleHtml
            + '<p class="confirm-dialog__message"' + (opts.title ? "" : ' id="confirm-title"') + "></p>"
            + detailHtml
            + listHtml
            + "</div>";

        // The help button sits in the top corner, because the dialog has no header to hold it.
        const helpHtml = opts.helpDialog ? modalHelpHtml(opts.helpDialog) : "";
        content.innerHTML = ""
            + (helpHtml ? '<div class="confirm-dialog__help">' + helpHtml + "</div>" : "")
            + '<div class="modal-body confirm-dialog__body">'
            + bodyHtml
            + tailHtml
            + "</div>"
            + '<div class="modal-footer confirm-dialog__footer">'
            + '  <button type="button" class="btn btn--ghost confirm-dialog__cancel"></button>'
            + (opts.altOk
                ? '  <button type="button" class="btn ' + altButtonVariantClass(opts.altOk.variant) + ' confirm-dialog__alt">'
                    + `<i class="${iconClasses("busy-spinner")} fa-spin spinner confirm-dialog__alt-spinner" aria-hidden="true" hidden></i>`
                    + "<span class=\"confirm-dialog__alt-label\"></span>"
                    + "</button>"
                : "")
            + '  <button type="button" class="btn ' + okButtonVariantClass(opts.okVariant) + ' confirm-dialog__ok">'
        + `    <i class="${iconClasses("busy-spinner")} fa-spin spinner confirm-dialog__ok-spinner" aria-hidden="true" hidden></i>`
            + '    <span class="confirm-dialog__ok-label"></span>'
            + "  </button>"
            + "</div>";

        // Text is written through textContent, so no HTML from a caller's string reaches
        // the DOM.
        /** @type {HTMLElement | null} */
        const msgEl = content.querySelector(".confirm-dialog__message");
        if (msgEl) {
            msgEl.textContent = opts.message;
        }
        const titleEl = content.querySelector(".confirm-dialog__title");
        if (titleEl) {
            titleEl.textContent = opts.title;
        }
        fillDetail(content.querySelector(".confirm-dialog__detail"), opts.detail);
        fillList(content.querySelector(".confirm-dialog__list"), opts.list);
        if (hasList && opts.listLabel) {
            content.querySelector(".confirm-dialog__list-label").textContent = opts.listLabel;
        }
        if (escalation) {
            // The selectors are scoped, because the escalation's detail and list carry the
            // same base classes for styling and an unscoped query finds the main ones.
            fillDetail(content.querySelector(".confirm-dialog__escalation-detail"), escalation.detail);
            fillList(content.querySelector(".confirm-dialog__escalation-list"), escalation.list);
            const escalationLabel = content.querySelector(".confirm-dialog__escalation-list-label");
            if (escalationLabel && escalation.listLabel) {
                escalationLabel.textContent = escalation.listLabel;
            }
        }
        if (opts.confirmText) {
            const ct = content.querySelector(".confirm-dialog__confirm-text");
            if (ct) {
                ct.textContent = opts.confirmText;
            }
        }

        const cancelBtn = /** @type {HTMLButtonElement} */ (content.querySelector(".confirm-dialog__cancel"));
        const okBtn = /** @type {HTMLButtonElement} */ (content.querySelector(".confirm-dialog__ok"));
        const okLabelEl = /** @type {HTMLElement} */ (content.querySelector(".confirm-dialog__ok-label"));
        const okSpinnerEl = /** @type {HTMLElement} */ (content.querySelector(".confirm-dialog__ok-spinner"));
        const errorEl = /** @type {HTMLElement | null} */ (content.querySelector(".confirm-dialog__error"));
        const progressEl = /** @type {HTMLElement | null} */ (content.querySelector(".confirm-dialog__progress"));
        const altBtn = /** @type {HTMLButtonElement | null} */ (content.querySelector(".confirm-dialog__alt"));
        const altSpinnerEl = /** @type {HTMLElement | null} */ (content.querySelector(".confirm-dialog__alt-spinner"));
        cancelBtn.textContent = opts.cancelLabel;
        okLabelEl.textContent = opts.okLabel;
        if (altBtn && opts.altOk) {
            const altLabelEl = content.querySelector(".confirm-dialog__alt-label");
            if (altLabelEl) {
                altLabelEl.textContent = opts.altOk.label;
            }
        }

        backdrop.appendChild(content);
        document.body.appendChild(backdrop);

        // --- Wire up elements ---

        /** @type {HTMLInputElement | null} */
        const checkboxEl = opts.checkbox
            ? /** @type {HTMLInputElement | null} */ (content.querySelector(".confirm-dialog__checkbox input"))
            : null;
        /** @type {HTMLLabelElement | null} */
        const checkboxLabelEl = opts.checkbox
            ? /** @type {HTMLLabelElement | null} */ (content.querySelector(".confirm-dialog__checkbox-label"))
            : null;
        /** @type {HTMLInputElement | null} */
        const inputEl = opts.input
            ? /** @type {HTMLInputElement | null} */ (content.querySelector(".confirm-dialog__input"))
            : null;
        /** @type {HTMLSpanElement | null} */
        const inputLabelEl = opts.input
            ? /** @type {HTMLSpanElement | null} */ (content.querySelector(".confirm-dialog__input-label"))
            : null;

        if (checkboxEl && opts.checkbox) {
            checkboxEl.checked = !opts.checkbox.disabled && Boolean(opts.checkbox.checked);
        }
        if (checkboxLabelEl && opts.checkbox) {
            checkboxLabelEl.textContent = opts.checkbox.label;
        }
        /** @type {Map<string, HTMLInputElement>} */
        const toggleEls = new Map();
        for (const toggle of toggles) {
            const row = Array.from(content.querySelectorAll("[data-toggle-name]"))
                .find((el) => el.getAttribute("data-toggle-name") === toggle.name);
            const box = /** @type {HTMLInputElement | null} */ (row?.querySelector("input") ?? null);
            if (!row || !box) {
                continue;
            }
            box.checked = !toggle.disabled && Boolean(toggle.checked);
            const label = row.querySelector(".confirm-dialog__checkbox-label");
            if (label) {
                label.textContent = toggle.label;
            }
            toggleEls.set(toggle.name, box);
        }

        /** @returns {Record<string, boolean>} */
        function toggleState() {
            /** @type {Record<string, boolean>} */
            const state = {};
            toggleEls.forEach((box, name) => {
                state[name] = box.checked;
            });
            return state;
        }

        if (inputEl && opts.input) {
            if (opts.input.placeholder) {
                inputEl.placeholder = opts.input.placeholder;
            }
            if (opts.input.value) {
                inputEl.value = opts.input.value;
            }
        }
        if (inputLabelEl && opts.input && opts.input.label) {
            inputLabelEl.textContent = opts.input.label;
        }

        /** @type {HTMLElement | null} */
        const escalationEl = escalation
            ? /** @type {HTMLElement | null} */ (content.querySelector(".confirm-dialog__escalation"))
            : null;
        /** @type {HTMLInputElement | null} */
        const ackEl = escalation && escalation.acknowledge
            ? /** @type {HTMLInputElement | null} */ (content.querySelector(".confirm-dialog__ack input"))
            : null;
        if (escalation && escalation.acknowledge) {
            const ackLabelEl = content.querySelector(".confirm-dialog__ack .confirm-dialog__checkbox-label");
            if (ackLabelEl) {
                ackLabelEl.textContent = escalation.acknowledge.label;
            }
        }

        // OK button appearance in the un-escalated state, so escalating is reversible.
        const baseOkLabel = opts.okLabel;
        const baseOkClass = okButtonVariantClass(opts.okVariant);

        /** Says whether the escalating checkbox is checked. */
        function isEscalated() {
            return Boolean(escalation && checkboxEl && checkboxEl.checked);
        }

        /**
         * Reveals or hides the escalation and repaints the OK button to match the action
         * about to happen.
         *
         * Leaving the escalation clears the acknowledgment, because it gates the current
         * choice rather than the session. Left checked, a check, an acknowledgment, an uncheck
         * and a second tick arrive back at the heavier action already acknowledged.
         */
        function syncEscalation() {
            if (!escalation) {
                return;
            }
            const on = isEscalated();
            if (escalationEl) {
                escalationEl.hidden = !on;
            }
            if (!on && ackEl) {
                ackEl.checked = false;
            }
            okLabelEl.textContent = on && escalation.okLabel ? escalation.okLabel : baseOkLabel;
            if (escalation.okVariant) {
                // Both classes leave before the current one returns, so unchecking repaints
                // the gentler button too.
                okBtn.classList.remove(baseOkClass, okButtonVariantClass(escalation.okVariant));
                okBtn.classList.add(on ? okButtonVariantClass(escalation.okVariant) : baseOkClass);
            }
        }

        /** Refreshes the OK disabled state from the required-checkbox and expected-input
         * rules. */
        function updateOkState() {
            let enabled = true;
            if (opts.checkbox && opts.checkbox.required && checkboxEl) {
                enabled = enabled && checkboxEl.checked;
            }
            // The acknowledgment gates only while the escalation is showing, so it never
            // blocks the gentler action nobody opted into.
            if (isEscalated() && escalation && escalation.acknowledge
                && escalation.acknowledge.required !== false && ackEl) {
                enabled = enabled && ackEl.checked;
            }
            if (opts.input && typeof opts.input.expected === "string" && inputEl) {
                enabled = enabled && inputEl.value === opts.input.expected;
            }
            okBtn.disabled = !enabled;
        }

        /** A checkbox change rerenders the escalation before regating OK. */
        function onCheckboxChange() {
            syncEscalation();
            updateOkState();
        }

        syncEscalation();
        updateOkState();

        if (checkboxEl) {
            checkboxEl.addEventListener("change", onCheckboxChange);
        }
        if (ackEl) {
            ackEl.addEventListener("change", updateOkState);
        }
        if (inputEl) {
            inputEl.addEventListener("input", updateOkState);
        }

        // --- Actions ---

        // `busy` is true from the moment OK is pressed on a task-backed dialog until the
        // task resolves without waiting for an external signal, or an error or a timeout is
        // reached. It blocks Cancel, Escape and the backdrop, so the dialog cannot be
        // dismissed while its outcome is unknown.
        let busy = false;
        /** @type {number | null} */
        let busySpinnerTimer = null;
        /** @type {((e: Event) => void) | null} */
        let taskEventHandler = null;
        /** @type {number | null} */
        let taskTimeoutHandle = null;
        /** The job a `followJob` task queued, while the dialog follows it. */
        let followedJobId = "";
        /** @type {{jobId: string, end: {status: string, message: string}} | null} A followed job that ended without completing. */
        let failedJob = null;
        /** @type {((e: Event) => void) | null} */
        let jobProgressHandler = null;

        function clearTaskWatchers() {
            if (taskEventHandler) {
                window.removeEventListener(opts.task ? (opts.task.eventName || "task-progress-event") : "task-progress-event", taskEventHandler);
                taskEventHandler = null;
            }
            if (jobProgressHandler) {
                window.removeEventListener("task-progress-event", jobProgressHandler);
                jobProgressHandler = null;
            }
            if (taskTimeoutHandle !== null) {
                window.clearTimeout(taskTimeoutHandle);
                taskTimeoutHandle = null;
            }
        }

        /** @param {string} message */
        function showTaskError(message) {
            busy = false;
            followedJobId = "";
            if (progressEl) {
                progressEl.hidden = true;
            }
            if (busySpinnerTimer !== null) {
                window.clearTimeout(busySpinnerTimer);
                busySpinnerTimer = null;
            }
            setInlineStatus(errorEl, message || "Something went wrong.", {tone: "error"});
            okBtn.hidden = true;
            okSpinnerEl.hidden = true;
            if (altSpinnerEl) {
                altSpinnerEl.hidden = true;
            }
            // The alt action goes with it, because the dialog has become an error report and
            // a second action would offer a way past a failure nobody has read.
            if (altBtn) {
                altBtn.hidden = true;
            }
            cancelBtn.disabled = false;
            cancelBtn.textContent = "Close";
        }

        function enterBusyState(choice) {
            busy = true;
            setInlineStatus(errorEl, "");
            okBtn.disabled = true;
            cancelBtn.disabled = true;
            if (altBtn) {
                altBtn.disabled = true;
            }
            const spinnerDelay = opts.task?.spinnerDelayMs || 0;
            if (spinnerDelay > 0) {
                busySpinnerTimer = window.setTimeout(() => {
                    busySpinnerTimer = null;
                    if (busy) {
                        if (choice === "alt" && altSpinnerEl) {
                            altSpinnerEl.hidden = false;
                        } else {
                            okSpinnerEl.hidden = false;
                        }
                    }
                }, spinnerDelay);
            } else {
                if (choice === "alt" && altSpinnerEl) {
                    altSpinnerEl.hidden = false;
                } else {
                    okSpinnerEl.hidden = false;
                }
            }
            if (checkboxEl) {
                checkboxEl.disabled = true;
            }
            toggleEls.forEach((box) => {
                box.disabled = true;
            });
            // The escalation choice is locked too, because the request is already in flight
            // and letting the checkbox change would misdescribe what is running.
            if (ackEl) {
                ackEl.disabled = true;
            }
            if (inputEl) {
                inputEl.disabled = true;
            }
        }

        /**
         * Builds the result in one place, so every exit reports the same fields.
         *
         * @param {"ok"|"alt"|"cancel"} choice
         * @returns {ConfirmResult}
         */
        function resultFor(choice) {
            return {
                // `alt` is a confirmation. A caller that passes no `altOk` never sees one,
                // and a caller that does asked a two-action question, so reporting its
                // second action as not confirmed would read as a cancel for an action that
                // was chosen.
                confirmed: choice !== "cancel",
                choice,
                checkboxChecked: checkboxEl ? checkboxEl.checked : false,
                toggles: toggleState(),
                inputValue: inputEl ? inputEl.value : "",
            };
        }

        function cancel() {
            if (followedJobId !== "") {
                // Close leaves the job running, and the caller follows it from here.
                const jobId = followedJobId;
                followedJobId = "";
                done({...resultFor("ok"), jobId, jobEnd: null});
                return;
            }
            if (failedJob !== null) {
                // The job ended without completing, and the caller still refreshes what it changed.
                done({...resultFor("ok"), jobId: failedJob.jobId, jobEnd: failedJob.end});
                return;
            }
            if (busy) {
                return;
            }
            done(resultFor("cancel"));
        }

        /**
         * Shows the queued job's progress under the dialog's text, and settles the dialog when
         * the job ends. Close stays open, because the job goes on without the dialog.
         *
         * @param {string} jobId
         * @param {"ok"|"alt"} choice
         */
        function followQueuedJob(jobId, choice) {
            const task = /** @type {ConfirmTask} */ (opts.task);
            followedJobId = jobId;
            busy = false;
            okBtn.hidden = true;
            okSpinnerEl.hidden = true;
            if (altBtn) {
                altBtn.hidden = true;
            }
            cancelBtn.disabled = false;
            cancelBtn.textContent = "Close";
            const line = progressEl?.querySelector(".confirm-dialog__progress-line") || null;
            const bar = progressEl?.querySelector(".progress") || null;
            if (progressEl) {
                progressEl.hidden = false;
            }
            setInlineStatus(line, task.jobStarting || "Waiting for the job to start.", {busy: true});
            jobProgressHandler = /** @type {(e: Event) => void} */ (function (e) {
                const payload = parsePayload(/** @type {CustomEvent} */ (e).detail, {objectOnly: true});
                if (payload === null || String(payload.task_job_id || "") !== jobId) {
                    return;
                }
                const message = String(payload.message || "").trim();
                if (String(payload.status || "") === "running" && message !== "") {
                    setInlineStatus(line, message, {busy: true});
                    setProgress(bar, Number(payload.percent || 0));
                }
            });
            window.addEventListener("task-progress-event", jobProgressHandler);
            followJob(jobId, (end) => {
                if (followedJobId !== jobId) {
                    return;
                }
                clearTaskWatchers();
                if (end.status === "completed") {
                    followedJobId = "";
                    done({...resultFor(choice), jobId, jobEnd: end});
                    return;
                }
                showTaskError(end.message || "The job did not finish.");
                failedJob = {jobId, end};
            });
        }

        /** Confirms a dialog with no task, resolving at once. */
        function confirmPlain() {
            done(resultFor("ok"));
        }

        /**
         * Confirms a dialog that runs a task.
         *
         * The action disables immediately, and `spinnerDelayMs` delays its spinner when set.
         * The dialog settles from the submit result or a matching external event.
         */
        function confirmWithTask(choice) {
            const task = /** @type {ConfirmTask} */ (opts.task);
            enterBusyState(choice);

            const requestId = task.requestId || (String(Date.now()) + "-" + Math.random().toString(36).slice(2));
            const eventName = task.eventName || "task-progress-event";
            const parse = task.parse || parsePayload;
            const isMatch = task.match || function (/** @type {any} */ payload) {
                return Boolean(payload) && payload.request_id === requestId;
            };
            const isSuccess = task.isSuccess || function (/** @type {any} */ payload) {
                return String(payload?.status || "") === "completed";
            };
            // Every terminal status that is not a success belongs here. A status matching
            // neither predicate falls into the branch below that keeps waiting and strands
            // the dialog until the timeout fires, reporting a timeout for a task that has
            // finished. completed_with_errors is the worker's terminal status when an item
            // failed.
            const isFailure = task.isFailure || function (/** @type {any} */ payload) {
                const status = String(payload?.status || "");
                return status === "failed" || status === "completed_with_errors"
                    || status === "canceled";
            };
            const getErrorMessage = task.errorMessage || function (/** @type {any} */ payload) {
                return String(payload?.message || "This action failed.");
            };

            if (task.waitForExternal) {
                taskEventHandler = /** @type {(e: Event) => void} */ (function (e) {
                    const payload = parse(/** @type {CustomEvent} */ (e).detail);
                    if (!isMatch(payload, requestId)) {
                        return;
                    }
                    if (isSuccess(payload)) {
                        clearTaskWatchers();
                        done(resultFor(choice));
                        return;
                    }
                    if (isFailure(payload)) {
                        clearTaskWatchers();
                        showTaskError(getErrorMessage(payload));
                    }
                    // Any other status, such as a later "running", is ignored and the dialog
                    // keeps waiting.
                });
                window.addEventListener(eventName, taskEventHandler);
                // The work these dialogs start runs in the request itself and never shows on
                // the Tasks page, so the timeout sends the reader back to the page they are on,
                // whose counts change once the work is done.
                const timeoutMs = task.timeoutMs || 45000;
                const seconds = Math.max(1, Math.round(timeoutMs / 1000));
                taskTimeoutHandle = window.setTimeout(function () {
                    clearTaskWatchers();
                    showTaskError("Tabularr did not receive the result within " + countText(seconds, "second", "seconds")
                        + ". The work may still be running, so reload the page in a minute to see whether it finished.");
                }, timeoutMs);
            }

            // Snapshot the fields as they stood when OK was pressed. enterBusyState() has
            // already frozen them, so this is what was confirmed.
            const submitState = {
                checkboxChecked: checkboxEl ? checkboxEl.checked : false,
                toggles: toggleState(),
                inputValue: inputEl ? inputEl.value : "",
                choice,
            };

            if (task.followJob) {
                Promise.resolve(task.submit(requestId, submitState)).then(function (result) {
                    const jobId = String(result?.jobId || "");
                    if (!result || result.ok === false) {
                        showTaskError(extractErrorMessage(result, "This action failed."));
                        return;
                    }
                    if (!/^[1-9]\d*$/.test(jobId)) {
                        // The action finished in the request, as a delete without its purge does.
                        done(resultFor(choice));
                        return;
                    }
                    followQueuedJob(jobId, choice);
                }).catch(function (/** @type {*} */ error) {
                    clearTaskWatchers();
                    showTaskError(error instanceof Error ? error.message : String(error || "This action failed."));
                });
                return;
            }

            Promise.resolve(task.submit(requestId, submitState)).then(function (result) {
                // A refused request is shown at once and its timeout is stopped, because a
                // request refused before its work starts, as for an expired sign-in, sends no
                // event, and the timeout would then say that the work may still be running. The
                // event listener stays, so an outcome that arrives after a lost answer still
                // replaces the message.
                if (result && result.ok === false) {
                    if (taskTimeoutHandle !== null) {
                        window.clearTimeout(taskTimeoutHandle);
                        taskTimeoutHandle = null;
                    }
                    showTaskError(extractErrorMessage(result, "This action failed."));
                    return;
                }
                if (!task.waitForExternal) {
                    done(resultFor(choice));
                }
                // With waitForExternal, a request that answered ok has started the work, and
                // the Mercure listener installed above decides the outcome.
            }).catch(function (/** @type {*} */ error) {
                clearTaskWatchers();
                showTaskError(error instanceof Error ? error.message : String(error || "This action failed."));
            });
        }

        function confirm() {
            if (okBtn.disabled) {
                return;
            }
            if (opts.task) {
                confirmWithTask("ok");
                return;
            }
            confirmPlain();
        }

        cancelBtn.addEventListener("click", cancel);
        okBtn.addEventListener("click", confirm);
        if (altBtn) {
            altBtn.addEventListener("click", function () {
                if (busy || altBtn.disabled) {
                    return;
                }
                if (opts.altOk?.runsTask && opts.task) {
                    confirmWithTask("alt");
                    return;
                }
                done(resultFor("alt"));
            });
        }

        // A backdrop click counts only on the backdrop itself and not on the content.
        backdrop.addEventListener("mousedown", /** @param {MouseEvent} e */ function (e) {
            if (e.target === backdrop && opts.backdropClose && !busy) {
                // Defer the cancel to the matching click, so a text selection is not
                // swallowed.
                /** @type {(ev: MouseEvent) => void} */
                const onUp = function (ev) {
                    if (ev.target === backdrop) {
                        cancel();
                    }
                    backdrop.removeEventListener("mouseup", onUp);
                };
                backdrop.addEventListener("mouseup", onUp);
            }
        });

        // Escape cancels through the layer stack. A busy dialog, or one built without
        // `escapeClose`, keeps its layer and still takes the key, so nothing underneath closes.
        const escapeLayer = pushLayer({
            element: backdrop,
            dismiss: () => {
                if (opts.escapeClose) {
                    cancel();
                }
            },
        });

        // Keyboard: Enter confirms and Tab is trapped.
        /** @param {KeyboardEvent} e */
        function onKeydown(e) {
            if (e.key === "Enter") {
                // Enter on a focused Cancel button cancels. Turning it into a confirm would
                // make someone who tabbed to Cancel confirm a destructive action.
                if (document.activeElement === cancelBtn) {
                    e.preventDefault();
                    cancel();
                    return;
                }
                // The second action follows the same rule: Enter on a focused "Move Here"
                // moves rather than running the primary button's copy.
                if (altBtn && document.activeElement === altBtn) {
                    e.preventDefault();
                    altBtn.click();
                    return;
                }
                // Any other button, such as a help button, does its own job on Enter, and
                // confirming would act on the dialog from a control that only explains it.
                if (document.activeElement instanceof HTMLButtonElement && document.activeElement !== okBtn) {
                    return;
                }
                // A dialog that opens on Cancel goes on from its OK button alone, so Enter on a
                // checked box confirms nothing.
                if (opts.initialFocus === "cancel" && document.activeElement !== okBtn) {
                    e.preventDefault();
                    return;
                }
                if (!okBtn.disabled) {
                    // Enter inside the text input is left alone where an expected-value
                    // guard also applies, because updateOkState covers it.
                    e.preventDefault();
                    confirm();
                }
                return;
            }
        }

        backdrop.addEventListener("keydown", onKeydown);

        function onAbort() {
            done(resultFor("cancel"));
        }
        opts.signal?.addEventListener("abort", onAbort, {once: true});

        function cleanup() {
            opts.signal?.removeEventListener("abort", onAbort);
            if (busySpinnerTimer !== null) {
                window.clearTimeout(busySpinnerTimer);
                busySpinnerTimer = null;
            }
            backdrop.removeEventListener("keydown", onKeydown);
            escapeLayer.release();
            if (checkboxEl) {
                checkboxEl.removeEventListener("change", onCheckboxChange);
            }
            if (ackEl) {
                ackEl.removeEventListener("change", updateOkState);
            }
            if (inputEl) {
                inputEl.removeEventListener("input", updateOkState);
            }
            cancelBtn.removeEventListener("click", cancel);
            okBtn.removeEventListener("click", confirm);
            clearTaskWatchers();
            // Fade-out, then remove.
            content.classList.add("confirm-dialog--leaving");
            backdrop.classList.add("confirm-backdrop--leaving");
            window.setTimeout(() => {
                backdrop.remove();
            }, 160);
        }

        // --- Open: animate + focus ---

        // Force reflow so the entrance transition runs.
        void backdrop.offsetWidth;
        backdrop.classList.add("confirm-backdrop--visible");

        // Focus the primary control, or the input when there is one, so a type-to-confirm
        // field is editable at once. A dialog that opens by itself focuses Cancel, so a key
        // meant for the page confirms nothing.
        requestAnimationFrame(() => {
            if (inputEl) {
                inputEl.focus();
                inputEl.select();
            } else if (opts.initialFocus === "cancel") {
                cancelBtn.focus();
            } else {
                okBtn.focus();
            }
        });
    });
}

/**
 * Boolean shorthand for {@link confirmAsk}, resolving `true` only on a confirmation.
 *
 * Use {@link confirmAsk} to read the checkbox and input state.
 * @param {ConfirmOptions} options
 * @returns {Promise<boolean>}
 */
export function confirmDialog(options) {
    return confirmAsk(options).then((r) => r.confirmed);
}

// Helpers.

/**
 * @param {ConfirmOptions} options
 * @returns {Required<Pick<ConfirmOptions, "variant"|"okLabel"|"cancelLabel"|"okVariant"|"size"|"backdropClose"|"escapeClose"|"title"|"detail"|"icon"|"confirmText">> & ConfirmOptions}
 */
function normalizeOptions(options) {
    const variant = options.variant || "primary";
    return Object.assign({}, options, {
        title: options.title || "",
        detail: options.detail || "",
        variant,
        icon: options.icon || "",
        okLabel: options.okLabel || "OK",
        cancelLabel: options.cancelLabel || "Cancel",
        okVariant: options.okVariant || defaultOkVariant(variant),
        // A label is the whole button, so an altOk without one is no button rather than a
        // nameless one.
        altOk: (options.altOk && options.altOk.label)
            ? Object.assign({}, options.altOk, {variant: options.altOk.variant === "danger" ? "danger" : "secondary"})
            : null,
        size: options.size || "auto",
        backdropClose: options.backdropClose !== false,
        escapeClose: options.escapeClose !== false,
        confirmText: options.confirmText || "",
        illustration: resolveIllustration(variant, options.illustration),
    });
}

/**
 * The plain text of a detail, whether it is a string or an array of segments.
 * @param {string | ConfirmDetailSegment[] | undefined} detail
 * @returns {string}
 */
function detailText(detail) {
    return Array.isArray(detail) ? detail.map((segment) => segment.text).join(" ") : detail || "";
}

/**
 * The layout a confirm takes. A warning or danger confirm with an illustration is the
 * centered alert. Every other confirm is the plain dialog, which marks its variant with a
 * rule in its color.
 * @param {ConfirmVariant} variant
 * @param {string} illustrationUrl
 * @returns {"alert"|"plain"}
 */
function alertLayout(variant, illustrationUrl) {
    return (variant === "warning" || variant === "danger") && illustrationUrl ? "alert" : "plain";
}

/**
 * Widens substantial confirmations within the dialog's readable width cap, and a list of long
 * items, such as file names, to the wide width so each item fits a line.
 * @param {ConfirmOptions} options
 * @returns {"sm"|"md"|"wide"}
 */
function confirmSize(options) {
    if (options.size === "sm" || options.size === "md") {
        return options.size;
    }
    const detail = detailText(options.detail);
    const list = options.list || [];
    if (list.some((item) => String(item).length > WIDE_LIST_ITEM_MIN)) {
        return "wide";
    }
    const textLength = (options.message || "").length + detail.length
        + list.join(" ").length + (options.confirmText || "").length
        + (options.checkbox?.label || "").length
        + (options.toggles || []).reduce((sum, toggle) => sum + (toggle?.label || "").length, 0);
    return textLength > 300 || list.length >= 3 ? "md" : "sm";
}

/**
 * Maps a confirm variant to its illustration pool key, reading the caller's `illustration`
 * option.
 *
 * `false` disables the illustration, a string overrides the pool and has to be a key in
 * SettingsRegistry::ILLUSTRATION_POOLS, and `undefined` derives one: warning uses
 * `confirm_warning`, danger uses `confirm_error`, and every other variant shows none. The
 * empty string means no illustration applies.
 * @param {ConfirmVariant} variant
 * @param {boolean | string | undefined} option
 * @returns {string} pool key, or "" for no illustration
 */
function resolveIllustration(variant, option) {
    if (option === false) {
        return "";
    }
    if (typeof option === "string" && option !== "") {
        return option;
    }
    if (variant === "warning") {
        return "confirm_warning";
    }
    if (variant === "danger") {
        return "confirm_error";
    }
    return "";
}

/**
 * @param {ConfirmVariant} variant
 * @returns {"primary"|"danger"|"warning"}
 */
function defaultOkVariant(variant) {
    if (variant === "danger") {
        return "danger";
    }
    if (variant === "warning") {
        return "warning";
    }
    return "primary";
}

/**
 * Renders detail strings or styled segments as text without accepting HTML.
 * @param {Element | null} el
 * @param {string | ConfirmDetailSegment[] | undefined} detail
 */
function fillDetail(el, detail) {
    if (!el || !detail) {
        return;
    }
    if (!Array.isArray(detail)) {
        el.textContent = detail;
        return;
    }
    detail.forEach(/** @param {ConfirmDetailSegment} segment */(segment) => {
        if (segment.break) {
            el.appendChild(document.createElement("br"));
            el.appendChild(document.createElement("br"));
        }
        const span = document.createElement("span");
        if (segment.variant === "option-name") {
            span.className = "option-name";
        } else if (segment.variant) {
            span.className = "confirm-dialog__detail-segment confirm-dialog__detail-segment--" + segment.variant;
        }
        span.textContent = segment.text;
        el.appendChild(span);
    });
}

/**
 * @param {Element | null} el
 * @param {string[] | undefined} items
 */
function fillList(el, items) {
    if (!el || !Array.isArray(items)) {
        return;
    }
    items.forEach((item) => {
        const li = document.createElement("li");
        li.textContent = item;
        el.appendChild(li);
    });
}

/**
 * Returns the solid button class for an OK variant, so a warning and a danger confirm match.
 *
 * @param {"primary"|"danger"|"warning"} okVariant
 * @returns {string}
 */
function okButtonVariantClass(okVariant) {
    if (okVariant === "danger") {
        return "btn--primary-danger";
    }
    if (okVariant === "warning") {
        return "btn--primary-warning";
    }
    return "btn--primary";
}

/**
 * Returns the button class for the alternative action, which is never solid, so the row keeps
 * one solid commit.
 *
 * @param {"secondary"|"danger"|undefined} altVariant
 * @returns {string}
 */
function altButtonVariantClass(altVariant) {
    return altVariant === "danger" ? "btn--danger" : "btn--secondary";
}

/**
 * One option's row and the line under it: why it is off, or what it does. The label's text is
 * written later, through textContent.
 *
 * @param {ConfirmCheckbox | ConfirmToggle} option
 * @param {string} noteId
 * @param {string} [name] a toggle's name
 * @returns {string}
 */
function optionRowHtml(option, noteId, name = "") {
    const disabled = Boolean(option.disabled);
    const note = (disabled ? option.reason || option.help : option.help) || "";

    return '<label class="confirm-dialog__field confirm-dialog__checkbox' + (disabled ? " is-disabled" : "") + '"'
        + (name === "" ? "" : ' data-toggle-name="' + escapeHtml(name) + '"') + ">"
        + '  <input type="checkbox"' + (disabled ? " disabled" : "")
        + (note === "" ? "" : ' aria-describedby="' + noteId + '"') + ">"
        + '  <span class="confirm-dialog__checkbox-label"></span>'
        + "</label>"
        + (note === "" ? "" : '<small class="field-help confirm-dialog__note" id="' + noteId + '">' + escapeHtml(note) + "</small>");
}

