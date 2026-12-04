/**
 * Formats a byte count for the library stats panel.
 *
 * The largest unit that keeps the value at or above one is used.
 */
export function formatBytes(bytes) {
    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let unit = 0;

    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit += 1;
    }

    // One decimal keeps the panel column at a fixed width.
    return `${value.toFixed(1)} ${units[unit]}`;
}
