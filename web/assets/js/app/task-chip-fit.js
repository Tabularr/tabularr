/**
 * How many task chips the media table's footer shows before a count chip stands for the rest.
 *
 * The chips keep their order, so the oldest runs stay in view. Every chip fits when all of them
 * do, and otherwise the leading chips that fit beside the count chip show.
 */

/**
 * @param {number[]} widths each chip's width, in order
 * @param {number} room the strip's width
 * @param {number} gap the space between two chips
 * @param {number} countWidth the count chip's width
 * @returns {number} how many leading chips show; the rest go behind the count chip
 */
export function visibleChipCount(widths, room, gap, countWidth) {
    const total = widths.reduce((sum, width) => sum + width, 0) + gap * Math.max(0, widths.length - 1);
    if (total <= room) {
        return widths.length;
    }
    let used = countWidth;
    let shown = 0;
    for (const width of widths) {
        if (used + gap + width > room) {
            break;
        }
        used += gap + width;
        shown += 1;
    }

    return shown;
}
