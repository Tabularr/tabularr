/**
 * The lists of each task's value under the run option switches on Settings → Tasks, and under
 * Finished Output in the Safety section of Settings → General.
 *
 * src/Web/Views/partials/settings/tasks/task-option-values.php renders each list for the
 * value the switch was saved with. A task that follows the switch carries
 * `data-follows-switch`, and the sentence above the list names the switch's state in an
 * element with `data-task-option-switch`. When the switch changes, this module writes the new
 * state into both, so the list shows what each task would run with once the page is saved. A task
 * with a Finished Output of its own carries it in `data-own-value`, and shows the stricter of that
 * value and the chosen one.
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
 * Writes the chosen Finished Output into every task of its list. The choices stand from the least
 * strict to the strictest, so a task's own value holds only while no stricter one is chosen. The
 * dot stays lit unless the list's `data-dark-values` names the value.
 *
 * @param {Element} row The settings row that holds the choices and their list.
 * @param {Array<{value: string, label: string}>} choices
 * @param {string} chosen
 */
export function applyFinishedOutput(row, choices, chosen) {
    const dark = String(row.querySelector("details[data-task-default]")?.getAttribute("data-dark-values") || "").split(" ");
    const strictness = (/** @type {string} */ value) => choices.findIndex((choice) => choice.value === value);
    row.querySelectorAll("tr[data-task-key]").forEach((task) => {
        const own = task.getAttribute("data-own-value") || "";
        const value = strictness(own) >= strictness(chosen) ? own : chosen;
        const shown = task.querySelector("[data-task-option-value]");
        if (shown) {
            shown.textContent = choices.find((choice) => choice.value === value)?.label ?? value;
        }
        const source = task.querySelector("[data-task-option-source]");
        if (source) {
            source.textContent = value === own ? "The task" : "This setting";
        }
        task.toggleAttribute("data-follows-switch", value !== own);
        task.querySelector(".state-dot")?.classList.toggle("state-dot--muted", dark.includes(value));
    });
}

/**
 * Follows each run option switch, and the choices of Finished Output, that have a list of each
 * task's value.
 *
 * @param {ParentNode} [root]
 */
export function initTaskOptionValues(root = document) {
    root.querySelectorAll("details[data-task-default]").forEach((/** @type {HTMLElement} */ list) => {
        const row = list.closest(".settings-row");
        const toggle = row?.querySelector('.settings-row-value input[type="checkbox"]');
        if (row && toggle instanceof HTMLInputElement) {
            if (toggle.dataset.taskOptionValuesBound !== "1") {
                toggle.dataset.taskOptionValuesBound = "1";
                toggle.addEventListener("change", () => applyTaskOptionSwitch(row, toggle.checked));
            }
            return;
        }
        /** @type {HTMLInputElement[]} */
        const radios = Array.from(row?.querySelectorAll('.settings-row-value input[type="radio"]') ?? []);
        if (!row || radios.length === 0 || list.dataset.taskOptionValuesBound === "1") {
            return;
        }
        list.dataset.taskOptionValuesBound = "1";
        const choices = radios.map((radio) => ({
            value: radio.value,
            label: row.querySelector(`label[for="${CSS.escape(radio.id)}"]`)?.textContent ?? radio.value,
        }));
        radios.forEach((radio) => radio.addEventListener("change", () => {
            if (radio.checked) {
                applyFinishedOutput(row, choices, radio.value);
            }
        }));
    });
}
