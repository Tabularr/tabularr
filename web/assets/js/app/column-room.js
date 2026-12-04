/**
 * How wide the media table's Auto columns draw for the window's width. It is arithmetic on bases
 * already measured, so a resize measures no cell, and the other columns never enter into it.
 */

/** The window width at and above which an Auto column draws at its whole base. */
export const FULL_WIDTH_WINDOW_PX = 1600;

/** The window width at and below which an Auto column draws at its narrowest. */
export const NARROWEST_WINDOW_PX = 720;

/**
 * The width an Auto column always keeps, so a short value such as "386.46 MB" stays whole. A
 * column whose base is this or less keeps its base at every window width.
 */
export const NARROW_AUTO_COLUMN_PX = 150;

/** The share of an Auto column's width above {@link NARROW_AUTO_COLUMN_PX} it gives up at the narrowest window. */
export const NARROWEST_WINDOW_SHRINK = 0.75;

/**
 * How far the window stands down the scale, from 0 at {@link FULL_WIDTH_WINDOW_PX} and wider to
 * 1 at {@link NARROWEST_WINDOW_PX} and narrower, in a straight line between them.
 *
 * @param {number} windowWidth
 * @returns {number}
 */
export function windowScale(windowWidth) {
    if (!Number.isFinite(windowWidth) || windowWidth <= 0) {
        return 0;
    }
    const scale = (FULL_WIDTH_WINDOW_PX - windowWidth) / (FULL_WIDTH_WINDOW_PX - NARROWEST_WINDOW_PX);

    return Math.min(1, Math.max(0, scale));
}

/**
 * The width an Auto column draws at in a window of the given width, in whole hundredths of a pixel.
 *
 * The part of the base above {@link NARROW_AUTO_COLUMN_PX} shrinks with the window, by
 * {@link NARROWEST_WINDOW_SHRINK} of it at the narrowest, so a wide column such as the filename
 * gives up much more than a narrow one, and a wider base always draws wider. The window's width
 * alone decides it, except that a column with a header width, as a TMDB or TheTVDB column has,
 * never draws narrower than that header, so its whole header shows in a narrow window too. The
 * header never draws a column wider than its base.
 *
 * @param {number} base the column's measured or configured width
 * @param {number} windowWidth the window's inner width
 * @param {number} [headerWidth] the width that shows the column's whole header, 0 for none
 * @returns {number}
 */
export function scaleAutoWidth(base, windowWidth, headerWidth = 0) {
    const width = Math.max(0, Number.isFinite(base) ? base : 0);
    const above = Math.max(0, width - NARROW_AUTO_COLUMN_PX);
    const scaled = width - above * NARROWEST_WINDOW_SHRINK * windowScale(windowWidth);
    const floor = Math.min(width, Math.max(0, Number.isFinite(headerWidth) ? headerWidth : 0));

    return Math.round(Math.max(scaled, floor) * 100) / 100;
}
