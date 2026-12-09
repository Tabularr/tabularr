/**
 * Whether anything on the Media Table can narrow it: a filter preset, a temporary rule, a
 * search, or a run's results. The server decides whether they do, and nothing else can, so a
 * caller asks the server when this says the table may be narrowed.
 *
 * @returns {boolean}
 */
export function tableMayNarrow() {
    /** @param {string} selector */
    const value = (selector) => {
        const input = document.querySelector(selector);
        return input instanceof HTMLInputElement ? input.value.trim() : "";
    };
    const preset = value("#preset-id");
    const temporary = value("#filter-temp-filters");
    return (preset !== "" && preset !== "__none__")
        || (temporary !== "" && temporary !== "[]")
        || value("#filter-q") !== ""
        || Number(value('input[name="task_result_job_id"]') || 0) > 0;
}
