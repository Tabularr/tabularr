/**
 * Follows an address of a settings section or a setting that moved to another page. It exports
 * `followMovedSettings`.
 *
 * layout.php publishes the moves as `mediaUiBootstrap.settingsMoves`, from
 * {@see \App\Web\Config\SettingsMoves}. A setting in the address outranks its section,
 * because an address with both names the setting it wants shown.
 */

/**
 * The address the moves send this one to, or "" when nothing here moved.
 *
 * @param {Record<string, string>} moves
 * @param {{pathname: string, search: string, hash: string}} at
 * @returns {string}
 */
export function movedAddress(moves, at) {
    const path = at.pathname.length > 1 ? at.pathname.replace(/\/+$/, "") : at.pathname;
    const setting = new URLSearchParams(at.search).get("setting") ?? "";
    const moved = setting === "" ? undefined : moves[`${path}?setting=${encodeURIComponent(setting)}`];

    return moved ?? moves[path + at.hash] ?? "";
}

/** Follows the address the page opened with, and one a link on the page leads to. */
export function followMovedSettings() {
    const moves = /** @type {Record<string, string>} */ (window.mediaUiBootstrap?.settingsMoves ?? {});
    const follow = () => {
        const to = movedAddress(moves, window.location);
        if (to !== "") {
            window.location.replace(to);
        }
    };

    follow();
    window.addEventListener("hashchange", follow);
}
