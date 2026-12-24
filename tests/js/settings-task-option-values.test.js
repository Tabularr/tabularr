import {beforeEach, describe, expect, it} from "vitest";
import {initTaskOptionValues} from "app/settings-task-option-values";

/**
 * The list of each task's value under a run option switch on Settings → Tasks follows the
 * switch: a task that follows it shows the switch's new value, and a task with its own value
 * keeps it, as does the sentence that says what the switch is set to.
 */
describe("Each task's value under a run option switch", () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <div class="settings-row">
                <div class="settings-row-key">
                    <span class="settings-row-desc">2 of the 3 tasks that have this option follow this switch, which is <span data-task-option-switch>On</span> now, and 1 keeps a value of its own.</span>
                    <details data-task-default="check_file_use">
                        <table><tbody>
                            <tr data-task-key="a" data-follows-switch><th>Edit Tracks</th><td><span class="state-dot"></span> <span data-task-option-value>On</span></td><td>This switch</td></tr>
                            <tr data-task-key="b" data-follows-switch><th>Remux</th><td><span class="state-dot"></span> <span data-task-option-value>On</span></td><td>This switch</td></tr>
                            <tr data-task-key="c"><th>Find Mixed Resolution</th><td><span class="state-dot state-dot--muted"></span> <span data-task-option-value>Off</span></td><td>The task</td></tr>
                        </tbody></table>
                    </details>
                </div>
                <div class="settings-row-value">
                    <label class="switch"><input type="checkbox" checked><input type="hidden" name="tasks.default_check_file_use" value="1"></label>
                </div>
            </div>`;
        initTaskOptionValues();
    });

    /** @param {string} key */
    function valueOf(key) {
        const row = document.querySelector(`tr[data-task-key="${key}"]`);
        return {
            word: row?.querySelector("[data-task-option-value]")?.textContent,
            muted: row?.querySelector(".state-dot")?.classList.contains("state-dot--muted"),
        };
    }

    it("shows Off for every task that follows the switch when the switch turns off", () => {
        const toggle = /** @type {HTMLInputElement} */ (document.querySelector('input[type="checkbox"]'));
        toggle.checked = false;
        toggle.dispatchEvent(new Event("change", {bubbles: true}));

        expect(valueOf("a")).toEqual({word: "Off", muted: true});
        expect(valueOf("b")).toEqual({word: "Off", muted: true});
        expect(document.querySelector("[data-task-option-switch]")?.textContent).toBe("Off");
    });

    it("leaves a task with its own value as it is", () => {
        const toggle = /** @type {HTMLInputElement} */ (document.querySelector('input[type="checkbox"]'));
        toggle.checked = false;
        toggle.dispatchEvent(new Event("change", {bubbles: true}));
        toggle.checked = true;
        toggle.dispatchEvent(new Event("change", {bubbles: true}));

        expect(valueOf("a")).toEqual({word: "On", muted: false});
        expect(valueOf("c")).toEqual({word: "Off", muted: true});
    });

    it("binds a switch once when the page initializes again", () => {
        initTaskOptionValues();
        const toggle = /** @type {HTMLInputElement} */ (document.querySelector('input[type="checkbox"]'));

        expect(toggle.dataset.taskOptionValuesBound).toBe("1");
    });
});

/** Finished Output stands on Settings → General with three choices, and the stricter value holds. */
describe("Each task's value under Finished Output", () => {
    /** @param {string} key @param {string} own @param {string} label @param {string} source */
    const row = (key, own, label, source) => `<tr data-task-key="${key}"${own === "" ? " data-follows-switch" : ` data-own-value="${own}"`}><th>${key}</th>
        <td><span class="state-dot"></span> <span data-task-option-value>${label}</span></td><td data-task-option-source>${source}</td></tr>`;

    beforeEach(() => {
        const choices = [["install", "Automatic"], ["wait-when-unsure", "Wait When Unsure"], ["always-wait", "Always Wait"]];
        document.body.innerHTML = `
            <div class="settings-row" data-choice="install">
                <div class="settings-row-key"><details data-task-default="finished_output" data-dark-values="always-wait"><table><tbody>
                    ${row("remux", "", "Automatic", "This setting")}
                    ${row("delay", "wait-when-unsure", "Wait When Unsure", "The task")}
                    ${row("split", "always-wait", "Always Wait", "The task")}
                </tbody></table></details></div>
                <div class="settings-row-value">${choices.map(([value, label]) => `<input type="radio" name="tasks.default_finished_output" id="fo-${value}" value="${value}"><label for="fo-${value}">${label}</label>`).join("")}</div>
            </div>`;
        initTaskOptionValues();
    });

    /** @param {string} value */
    function choose(value) {
        const radio = /** @type {HTMLInputElement} */ (document.getElementById(`fo-${value}`));
        radio.checked = true;
        radio.dispatchEvent(new Event("change", {bubbles: true}));
        return Array.from(document.querySelectorAll("tbody tr")).map((task) => [
            task.querySelector("[data-task-option-value]")?.textContent,
            task.querySelector("[data-task-option-source]")?.textContent,
            task.querySelector(".state-dot")?.classList.contains("state-dot--muted"),
        ]);
    }

    it("gives every task Always Wait", () => {
        expect(choose("always-wait")).toEqual([["Always Wait", "This setting", true], ["Always Wait", "This setting", true], ["Always Wait", "The task", true]]);
    });

    it("leaves a stricter value of a task's own", () => {
        choose("always-wait");
        expect(choose("install")).toEqual([["Automatic", "This setting", false], ["Wait When Unsure", "The task", false], ["Always Wait", "The task", true]]);
        expect(choose("wait-when-unsure")).toEqual([["Wait When Unsure", "This setting", false], ["Wait When Unsure", "The task", false], ["Always Wait", "The task", true]]);
    });
});
