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
 * Follows each run option switch that has a list of each task's value.
 *
 * @param {ParentNode} [root]
 */
export function initTaskOptionValues(root = document) {
    root.querySelectorAll("details[data-task-default]").forEach((list) => {
        const row = list.closest(".settings-row");
        const toggle = row?.querySelector('.settings-row-value input[type="checkbox"]');
        if (!row || !(toggle instanceof HTMLInputElement) || toggle.dataset.taskOptionValuesBound === "1") {
            return;
        }
        toggle.dataset.taskOptionValuesBound = "1";
        toggle.addEventListener("change", () => applyTaskOptionSwitch(row, toggle.checked));
    });
}
