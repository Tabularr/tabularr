// Applies the visitor's saved theme before the first paint. The site opens dark, and the
// policy forbids inline script, so this file loads in the head without defer. It also marks the
// page as scripted before the first paint, so the stylesheet closes the tabs and the phone's menu
// only where site.js can open them.
//
// tabularr.com and presets.tabularr.com are one website, so the choice is a cookie of the domain
// both are under. Any other host, such as a development one, keeps its own. Only the two values
// are read, because any host of the domain can set the cookie.
globalThis.siteTheme = {
    read() {
        return document.cookie.match(/(?:^|; )tabularr-theme=(dark|light)(?:;|$)/)?.[1] ?? null;
    },

    save(theme) {
        const shared = /(?:^|\.)tabularr\.com$/.test(window.location.hostname) ? "; Domain=tabularr.com; Secure" : "";
        document.cookie = "tabularr-theme=" + theme + "; Path=/; Max-Age=31536000; SameSite=Lax" + shared;
    },
};

document.documentElement.dataset.js = "on";
try {
    // A choice kept in this host's own storage, from before the cookie, moves to the cookie once.
    const stored = localStorage.getItem("tabularr-site-theme");
    if (stored !== null) {
        localStorage.removeItem("tabularr-site-theme");
        if (globalThis.siteTheme.read() === null && (stored === "dark" || stored === "light")) {
            globalThis.siteTheme.save(stored);
        }
    }
} catch {
    // A blocked store holds no choice.
}
document.documentElement.dataset.theme = globalThis.siteTheme.read() ?? "dark";
