/** Filters the read-only Developer settings inventory, leaving the group state alone. */
export function initDeveloperSettings() {
    const input = document.getElementById("developer-settings-search");
    const groups = Array.from(document.querySelectorAll("[data-settings-group]"));
    const empty = document.getElementById("developer-settings-empty");
    if (!(input instanceof HTMLInputElement) || groups.length === 0 || input.dataset.initialized === "1") {
        return;
    }

    input.dataset.initialized = "1";
    input.addEventListener("input", function () {
        const query = input.value.trim().toLowerCase();
        let visibleTotal = 0;
        groups.forEach(function (group) {
            let visibleInGroup = 0;
            group.querySelectorAll("[data-settings-search]").forEach(function (row) {
                const matches = query === "" || (row.getAttribute("data-settings-search") || "").includes(query);
                row.toggleAttribute("hidden", !matches);
                visibleInGroup += matches ? 1 : 0;
            });
            group.toggleAttribute("hidden", visibleInGroup === 0);
            if (query !== "" && visibleInGroup > 0 && group instanceof HTMLDetailsElement) {
                group.open = true;
            }
            visibleTotal += visibleInGroup;
        });
        empty?.toggleAttribute("hidden", visibleTotal !== 0);
    });
}
