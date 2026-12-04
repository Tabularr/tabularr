/**
 * Fixture for UiOptionLabelsAreNamesTest's JavaScript string walk.
 *
 * One string per shape the walk has to catch, plus the three it has to let through: a
 * bare em dash placeholder, an em dash inside a comment, and a diagnostic call's text.
 * A walk that reads comments or console arguments fails on this file rather than on the
 * next module somebody writes.
 */

// A comment em dash — this one is not a string and is not a hit.
export const HINTS = {
    emdash: "The scan finished — nothing was indexed.",
    exclamation: "Imported successfully!",
    sure: "Are you sure?",
    banned: "This simply needs a rescan.",
    template: `The folder is missing — check the name.`,
    placeholder: "—",
};

export function report(count) {
    console.warn("[fixture] nothing matched — falling back to the rendered rows");
    diagLog("fixture.sweep.empty — inserting");
    return `${count} rows — none of them indexed.`;
}

/**
 * The length cap's three assignment shapes, one over-cap string each, plus a short one and
 * a string assigned to something that is not a hover. A walk that matches on the quote
 * rather than on what it is assigned to picks up `textContent` here and fails.
 */
export function annotate(row, count) {
    row.title = "Hide the files this run captured no output for. On a task whose no-op files had nothing to say, what is left is what the run did.";
    row.setAttribute("title", "Protect recently modified or actively-processed files. Uncheck to act on a file you added a moment ago.");
    row.dataset.tooltip = `Store the recipe under this preset name so it can be reused later. The ${count} tracks in the editor are not touched.`;
    row.nextElementSibling.dataset.tooltip = "Up one level";
    row.textContent = "Indexed.";
}
