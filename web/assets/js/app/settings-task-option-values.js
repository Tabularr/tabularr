/**
 * The lists of each task's value under the run option switches on Settings → Tasks.
 *
 * src/Web/Views/partials/settings/tasks/task-option-values.php renders each list for the
 * value the switch was saved with. A task that follows the switch carries
 * `data-follows-switch`, and the sentence above the list names the switch's state in an
 * element with `data-task-option-switch`. When the switch changes, this module writes the new
 * state into both, so the list shows what each task would run with once the page is saved.
 * Without this file the list still shows the saved values, which is what a reload shows.
 */

/**
 * Writes On or Off into the sentence and into every task that follows the switch.
 *
 * @param {Element} row The settings row that holds the switch and its list.
 * @param {boolean} on
 */
export function applyTaskOptionSwitch(row, on) {
    const word = on ? "On" : "Off";
    row.querySelectorAll("[data-task-option-switch]").forEach((element) => {
        element.textContent = word;
    });
    row.querySelectorAll("tr[data-follows-switch]").forEach((task) => {
        const value = task.querySelector("[data-task-option-value]");
        if (value) {
            value.textContent = word;
        }
        task.querySelector(".state-dot")?.classList.toggle("state-dot--muted", !on);
    });
}

/**
 * Writes a run option's chosen value into the sentence and into every task that follows the
 * picker, for an option with more than two values, such as Finished Output. Its dot stays lit
 * unless the list's `data-dark-values` names the value.
 *
 * @param {Element} row The settings row that holds the picker and its list.
 * @param {string} value
 * @param {string} label
 */
export function applyTaskOptionChoice(row, value, label) {
    const dark = String(row.querySelector("details[data-task-default]")?.getAttribute("data-dark-values") || "").split(" ");
    row.querySelectorAll("[data-task-option-switch]").forEach((element) => {
        element.textContent = label;
    });
    row.querySelectorAll("tr[data-follows-switch]").forEach((task) => {
        const shown = task.querySelector("[data-task-option-value]");
        if (shown) {
            shown.textContent = label;
        }
        task.querySelector(".state-dot")?.classList.toggle("state-dot--muted", dark.includes(value));
    });
}

/**
 * Follows each run option switch or picker that has a list of each task's value.
 *
 * @param {ParentNode} [root]
 */
export function initTaskOptionValues(root = document) {
    root.querySelectorAll("details[data-task-default]").forEach((list) => {
        const row = list.closest(".settings-row");
        const toggle = row?.querySelector('.settings-row-value input[type="checkbox"]');
        if (row && toggle instanceof HTMLInputElement) {
            if (toggle.dataset.taskOptionValuesBound !== "1") {
                toggle.dataset.taskOptionValuesBound = "1";
                toggle.addEventListener("change", () => applyTaskOptionSwitch(row, toggle.checked));
            }
            return;
        }
        const picker = row?.querySelector(".settings-row-value [data-combo]");
        if (!row || !(picker instanceof HTMLElement) || picker.dataset.taskOptionValuesBound === "1") {
            return;
        }
        picker.dataset.taskOptionValuesBound = "1";
        /** @type {Array<{value: string, label: string}>} */
        let choices = [];
        try {
            choices = JSON.parse(picker.getAttribute("data-combo") || "{}").options || [];
        } catch {
            choices = [];
        }
        picker.addEventListener("change", (event) => {
            const input = event.target;
            if (!(input instanceof HTMLInputElement) || input.type !== "hidden") {
                return;
            }
            const choice = choices.find((option) => option.value === input.value);
            applyTaskOptionChoice(row, input.value, choice ? choice.label : input.value);
        });
    });
}
