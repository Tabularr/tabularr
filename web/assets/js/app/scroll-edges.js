/**
 * The marks at the edges of a box that scrolls sideways, which say that more lies that way. A
 * scrollbar alone does not, because some systems hide it until it moves.
 */

/** A part of a pixel that rounding leaves. */
const SLACK = 1;

/**
 * Marks the frame around a scroller with the ways it can scroll, now and whenever that changes.
 *
 * @param {HTMLElement} frame the box the marks are drawn in
 * @param {HTMLElement} scroller the box inside it that scrolls
 */
export function wireScrollEdges(frame, scroller) {
    if (frame.dataset.scrollEdges === "1") {
        return;
    }
    frame.dataset.scrollEdges = "1";
    const mark = () => markScrollEdges(frame, scroller);
    scroller.addEventListener("scroll", mark, {passive: true});
    if (typeof ResizeObserver === "function") {
        const observer = new ResizeObserver(mark);
        observer.observe(scroller);
        for (const child of scroller.children) {
            observer.observe(child);
        }
    }
    mark();
}

/**
 * @param {HTMLElement} frame
 * @param {HTMLElement} scroller
 */
export function markScrollEdges(frame, scroller) {
    const left = scroller.scrollLeft;
    frame.classList.toggle("has-more-start", left > SLACK);
    frame.classList.toggle("has-more-end", scroller.scrollWidth - scroller.clientWidth - left > SLACK);
}
