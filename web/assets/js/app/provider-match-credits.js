/**
 * The "Candidates from" line of a metadata provider whose terms ask for a credit wherever its
 * data shows. Metadata Matches and the detail panel's Match block each draw one line per such
 * provider, and this shows it while its region lists that provider's candidates, after
 * Search Match fills its results or a decision removes a row.
 */

/**
 * Shows each line whose region lists its provider's candidates and hides the others.
 *
 * @param {ParentNode} root
 */
export function syncCandidateCredits(root = document) {
    for (const line of root.querySelectorAll("[data-candidates-credit]")) {
        if (!(line instanceof HTMLElement)) {
            continue;
        }
        const scope = line.closest("[data-candidates-scope]") ?? root;
        const type = line.dataset.candidatesCredit ?? "";
        const lists = Array.from(scope.querySelectorAll("[data-candidates-from]"));
        line.hidden = !lists.some((list) => list instanceof HTMLElement && list.dataset.candidatesFrom === type);
    }
}

document.addEventListener("htmx:afterSettle", () => syncCandidateCredits());
