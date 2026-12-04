/**
 * The native titles a test's document ends with, which tests/js/setup.js fails a test for.
 *
 * Help is a `data-tooltip` or a `data-help` popover, and a native `title` is only for a value a
 * reader sees clipped, set through app/value-title, which marks the element with
 * `data-title-value`. A title without the mark is help in the wrong place, whatever it says, so
 * a title a module built at run time from a fixture's server message or a provider's text is
 * caught where the lint rule cannot read it. An SVG `<title>` is an element, not an attribute,
 * and passes.
 */

/**
 * The mark app/value-title writes, spelled here rather than imported, because tests/js/setup.js
 * loads this file before any test sets up `window.appState`, and app/value-title reaches the
 * modules that read it. tests/js/native-title-check.test.js holds the two spellings equal.
 */
export const VALUE_TITLE_MARK = "data-title-value";

const UNMARKED_TITLE = `[title]:not([${VALUE_TITLE_MARK}])`;

/**
 * The opening tag of each element under the root that carries a title without the value mark.
 *
 * @param {ParentNode} root
 * @returns {string[]}
 */
export function unmarkedTitles(root) {
    return Array.from(root.querySelectorAll(UNMARKED_TITLE), (element) => {
        const html = element.outerHTML;

        return html.slice(0, html.indexOf(">") + 1);
    });
}

/**
 * Takes the unmarked titles away, so a test after a failing one starts from a clean document.
 *
 * @param {ParentNode} root
 */
export function clearUnmarkedTitles(root) {
    root.querySelectorAll(UNMARKED_TITLE).forEach((element) => element.removeAttribute("title"));
}
