/**
 * The helper that picks one illustration from a pool.
 *
 * The server publishes the curated pools from SettingsRegistry::ILLUSTRATION_POOLS to
 * `window.mediaUiBootstrap.illustrations` as `{poolKey: [url, ...]}`. A consumer that needs
 * one random image per display, such as the confirm modal or the media-table overlay, calls
 * {@link randomIllustration} rather than indexing the bootstrap object, so the fallback for a
 * missing or empty pool lives in one place.
 */

/**
 * Picks a random illustration URL from a named pool.
 * @param {string} poolKey one of the keys in SettingsRegistry::ILLUSTRATION_POOLS
 * @returns {string} the full URL, or "" when the pool is missing or empty, which the caller
 *   falls back from
 */
export function randomIllustration(poolKey) {
    const pool = (window.mediaUiBootstrap && window.mediaUiBootstrap.illustrations || {})[poolKey];
    if (!Array.isArray(pool) || pool.length === 0) {
        return "";
    }
    return pool[Math.floor(Math.random() * pool.length)];
}
