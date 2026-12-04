/** The website of Online Presets, which only a reader's own browser opens from here. */

export const ONLINE_PRESET_HOST = "presets.tabularr.com";

/**
 * A preset's name as the website's address carries it, the way presets/src/Catalog/Slug.php makes it: the name's
 * letters without their accents, in lower case, with a hyphen for every run of anything else, cut at 60 characters,
 * and "preset" for a name that has no Latin letter or digit.
 * @param {string} name
 * @returns {string}
 */
export function presetSlug(name) {
    const slug = name.normalize("NFKD").replace(/\p{M}/gu, "").replace(/[A-Z]/g, (letter) => letter.toLowerCase())
        .replace(/[^a-z0-9]+/g, "-").replace(/^-+|-+$/g, "").slice(0, 60).replace(/-+$/, "");

    return slug === "" ? "preset" : slug;
}

/**
 * A link to a preset's page. With the preset's name the link is the page's own address, so the website has no
 * redirect to make, and without it the website leads from the id to the current name.
 * @param {string} id eight hex digits
 * @param {string} text
 * @param {string} [name] the preset's name, when Tabularr has it
 * @returns {HTMLAnchorElement}
 */
export function onlinePresetLink(id, text, name = "") {
    const link = document.createElement("a");
    link.className = "reference-link";
    link.href = onlinePresetUrl(id, name);
    link.target = "_blank";
    link.rel = "noopener noreferrer";
    link.textContent = text;
    return link;
}

/**
 * The address of a preset's page, with its name when Tabularr has it.
 * @param {string} id eight hex digits
 * @param {string} [name]
 * @returns {string}
 */
export function onlinePresetUrl(id, name = "") {
    const page = `https://${ONLINE_PRESET_HOST}/p/${encodeURIComponent(id)}`;

    return name.trim() === "" ? page : `${page}/${presetSlug(name)}`;
}
