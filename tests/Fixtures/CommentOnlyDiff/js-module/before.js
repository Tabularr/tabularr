/**
 * Formats a byte count for the library stats panel.
 *
 * Why this exists: the panel used to print raw byte counts, which nobody could read at a
 * glance, and this was reported in the nightly review on 2026-04-02.
 */
export function formatBytes(bytes) {
    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit += 1;
    }

    // Round to one decimal so a panel column keeps its width.
    return `${value.toFixed(1)} ${units[unit]}`;
}
