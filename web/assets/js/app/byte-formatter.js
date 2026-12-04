/**
 * Formats a byte count as a size string, with the same units, precision and grouping as the
 * server's ByteFormatter: "0 B", "512 B", "1.50 KB", "3.20 GB". Both read the rows in
 * tests/Fixtures/byte-formats.json in their tests, so the two cannot drift apart.
 */
const UNITS = ["B", "KB", "MB", "GB", "TB"];

/** @param {number} bytes @returns {string} */
export function format(bytes) {
    return formatWithPrecision(bytes, 2);
}

/** A compact whole-unit size for bounded stat tiles. @param {number} bytes @returns {string} */
export function formatRounded(bytes) {
    return formatWithPrecision(bytes, 0);
}

/**
 * Whole units below a gigabyte and two decimals from one up, as "645 MB" and "1.86 GB".
 * The Staged Files page writes a size difference this way, so it fits beside its meter.
 *
 * @param {number} bytes
 * @returns {string}
 */
export function formatStaged(bytes) {
    return bytes >= 1024 ** 3 ? format(bytes) : formatRounded(bytes);
}

/** @param {number} bytes @param {number} precision @returns {string} */
function formatWithPrecision(bytes, precision) {
    if (bytes <= 0) {
        return "0 B";
    }
    const power = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), UNITS.length - 1);
    const value = bytes / (1024 ** power);
    const digits = power === 0 ? 0 : precision;
    return new Intl.NumberFormat("en-US", {
        minimumFractionDigits: digits,
        maximumFractionDigits: digits,
    }).format(value) + " " + UNITS[power];
}
