import {escapeHtml} from "app/core";
import {iconSearchFields, searchIconsByWords} from "app/font-awesome-icons";
import {flagImageUrl} from "app/utf-symbols";

/**
 * The icons a cell's value picks. The icon picker's Automatic tab lists them, and the server
 * draws each one through `App\Web\Services\AutomaticIcon`, which holds the same specs.
 *
 * A sample is a flag's glyph or a Font Awesome class with its color after `-#`.
 *
 * @typedef {{spec: string, label: string, description: string, samples: string[]}} AutomaticIcon
 * @type {AutomaticIcon[]}
 */
export const AUTOMATIC_ICONS = [
    {
        spec: "auto:language-flag",
        label: "Language Flag",
        description: "The flag of the language a value names, such as EN, eng, pt-BR, or English",
        samples: ["🇺🇸", "🇯🇵", "🇫🇷", "🇧🇷"],
    },
    {
        spec: "auto:country-flag",
        label: "Country Flag",
        description: "The flag of the country a two-letter code names, such as US or BR",
        samples: ["🇬🇧", "🇰🇷", "🇲🇽", "🇩🇪"],
    },
    {
        spec: "auto:file-type",
        label: "File Type",
        description: "The File Name column's icon for an extension, such as mkv or srt",
        samples: ["fa-file-video-#00ae9e", "fa-file-audio-#3d9955", "fa-image-#d4785a"],
    },
];

/** @param {string} sample @returns {string} */
export function automaticSampleHtml(sample) {
    const [icon, color] = sample.split("-#");
    return color === undefined
        ? `<img src="${escapeHtml(flagImageUrl(sample))}" alt="" class="utf-flag-img">`
        : `<i class="fa-solid ${escapeHtml(icon)}" style="color:#${escapeHtml(color)}" aria-hidden="true"></i>`;
}

/** @param {string} spec @returns {AutomaticIcon|undefined} */
export function automaticIcon(spec) {
    return AUTOMATIC_ICONS.find((icon) => icon.spec === spec);
}

/**
 * Searches the automatic icons by name and description, and through the shared synonyms.
 *
 * @param {string} query
 * @returns {AutomaticIcon[]} the icons that match, closest first
 */
export function searchAutomaticIcons(query) {
    if (query.trim() === "") {
        return AUTOMATIC_ICONS.slice();
    }
    return searchIconsByWords(AUTOMATIC_ICONS, query, (icon) => iconSearchFields(
        [icon.label, icon.spec],
        [icon.description],
    ));
}
