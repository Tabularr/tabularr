/**
 * The source and group option ordering, and the icon metadata, the builders share. It
 * exports the option builder and the availability helpers used by preset builders.
 */

import {settingsPath} from "app/core";
import {iconClasses} from "app/icons";
import {setCalloutText} from "app/callout";
import {joinedList} from "app/list-words";
import {mediaServerTypes, metadataProviderTypes, serviceIcon} from "app/service-icons";

const PRIMARY_GROUP_ORDER = ["file", "title", "volume", "entry"];
const SERVICE_GROUP_ORDER = ["file", "title", "volume", "entry"];

/**
 * The groups that live under an "Extra" submenu parent rather than at the top level. They
 * are secondary metadata sources, gathered there to keep the top level menu short. Each
 * group keeps its own icon in the submenu.
 */
const EXTRA_GROUP_ORDER = ["music", "release", "people"];
const EXTRA_GROUPS = new Set(EXTRA_GROUP_ORDER);

/** Labels that are intentionally shorter or clearer in the builder source menu only. */
const SOURCE_MENU_LABELS = {
    release: "Release Info",
    text: "Subtitle",
};

/**
 * A source group as the catalog sends it. `unavailable_title` and `unavailable_until` come with a
 * group that a setting of a connection brings, such as a provider's Details group, and say which
 * setting: the first as the grayed source's sentence, and the second as the clause a builder's
 * warning ends with.
 *
 * @typedef {{group?: string, key?: string, label?: string, available?: boolean, required_connection?: string, needs_nfo_path?: boolean, unavailable_title?: string, unavailable_until?: string, disabled?: boolean, badge?: string, title?: string}} SourceGroup
 */

/**
 * Every submenu family. This declaration drives family detection, icons, child ordering and
 * parent rows. Extra is displayed before Calculated despite its later declaration here.
 *
 * `prefix` is the group-key prefix that assigns a group to the family, or null for `extra`,
 * whose members are listed one by one in {@link EXTRA_GROUPS}. `childIcon` is `family`, where
 * the children repeat the parent's icon as the external sources do, `own`, where a child
 * keeps its own group icon, or `mirror`, where a child borrows the icon of the physical group
 * it mirrors.
 *
 * Media server families follow catalog order, then one family per metadata provider, and none
 * sits at the top level. Their labels,
 * such as "Jellyfin File" and "Plex Title", would read there as duplicates of the local `title`
 * and `file` groups, while they hold satellite metadata from other tables. The bootstrap is
 * read when options are built, because this module can load before the bootstrap exists.
 *
 * @returns {Record<string, {prefix: string | null, label: string, icon: string | {src: string, title: string} | null, iconTitle: string, childIcon: "family" | "own" | "mirror"}>}
 */
function familyMeta() {
    return {
        // The derived values, which are the counts, sums, averages and deviations
        // CalculatedFieldCatalog declares. They mirror the physical groups one level down, so
        // they do not crowd the real columns, which is why the submenu exists.
        calc: {
            prefix: "calc_",
            label: "Calculated",
            icon: "fa-solid fa-calculator",
            iconTitle: "Values computed from other rows",
            childIcon: "mirror",
        },
        servarr: {
            prefix: "mediamanager_",
            label: "Media Manager",
            icon: serviceIcon("servarr"),
            iconTitle: "Media manager metadata",
            childIcon: "family",
        },
        nfo: {
            prefix: "nfo_",
            label: "NFO Files",
            icon: iconClasses("nfo-files"),
            iconTitle: "NFO file metadata",
            childIcon: "family",
        },
        ...Object.fromEntries(mediaServerTypes().map((server) => [server.type, {
            prefix: server.type + "_",
            label: server.label,
            icon: serviceIcon(server.type),
            iconTitle: server.label + " metadata",
            childIcon: "family",
        }])),
        ...Object.fromEntries(metadataProviderTypes().map((provider) => [provider.type, {
            prefix: provider.type + "_",
            label: provider.label,
            icon: serviceIcon(provider.type),
            iconTitle: provider.label + " metadata",
            childIcon: "family",
        }])),
        extra: {
            prefix: null,
            label: "Extra",
            icon: iconClasses("source-other"),
            iconTitle: "Additional metadata sources",
            childIcon: "own",
        },
    };
}

/**
 * @param {string} groupKey
 * @param {ReturnType<typeof familyMeta>} families
 * @returns {string} a key of {@link familyMeta}, or "other" for a top-level group
 */
function sourceFamily(groupKey, families) {
    for (const family of Object.keys(families)) {
        const prefix = families[family].prefix;
        if (prefix !== null && groupKey.startsWith(prefix)) {
            return family;
        }
    }
    if (EXTRA_GROUPS.has(groupKey)) {
        return "extra";
    }
    return "other";
}

/**
 * @param {string} groupKey
 * @param {string} family
 * @param {ReturnType<typeof familyMeta>} families
 * @returns {number}
 */
function serviceGroupOrder(groupKey, family, families) {
    const prefix = families[family].prefix;
    if (prefix === null || sourceFamily(groupKey, families) !== family) {
        return Number.MAX_SAFE_INTEGER;
    }

    const suffix = groupKey.slice(prefix.length);
    const index = SERVICE_GROUP_ORDER.indexOf(suffix);
    return index >= 0 ? index : SERVICE_GROUP_ORDER.length;
}

/**
 * @param {string} groupKey
 * @param {string} groupLabel
 * @param {ReturnType<typeof familyMeta>} families
 * @returns {{icon: string | {src: string, title: string} | null, iconTitle: string}}
 */
function sourceIcon(groupKey, groupLabel, families) {
    const family = sourceFamily(groupKey, families);
    const meta = families[family];
    if (meta && meta.childIcon === "family") {
        return {icon: meta.icon, iconTitle: meta.iconTitle};
    }
    // A calculated subgroup borrows the icon of the physical group it mirrors. Its label
    // keeps the "Calc:" prefix, so the closed combobox stays unambiguous.
    if (meta && meta.childIcon === "mirror" && meta.prefix !== null) {
        return sourceIcon(groupKey.slice(meta.prefix.length), groupLabel.replace(/^Calc: /, ""), families);
    }

    /** @type {Record<string, string>} */
    const iconByGroup = {
        file: "fa-solid fa-file",
        title: iconClasses("title"),
        volume: iconClasses("grouped-items"),
        entry: iconClasses("episode-type"),
        general: iconClasses("source-general"),
        video: iconClasses("track-video"),
        audio: iconClasses("source-audio"),
        text: iconClasses("source-text"),
        music: iconClasses("music"),
        people: "fa-solid fa-users",
        release: iconClasses("release-info"),
        task_result: iconClasses("tasks"),
    };
    /** @type {Record<string, string>} */
    const titleByGroup = {
        file: "File metadata",
        title: "Title metadata",
        volume: `${groupLabel || "Season / Disc"} metadata`,
        entry: `${groupLabel || "Episode / Track"} metadata`,
        general: "Container metadata",
        video: "Video track metadata",
        audio: "Audio track metadata",
        text: "Subtitle track metadata",
        music: "Music tag metadata",
        people: "People credits",
        release: "Release metadata",
        task_result: "Values the task run recorded",
    };
    const icon = iconByGroup[groupKey] || iconClasses("source-fallback");

    return {
        icon,
        iconTitle: titleByGroup[groupKey] || "Media metadata",
    };
}

/** The name a builder's lists and cells call a source by. @param {SourceGroup} group @returns {string} */
export function sourceLabel(group) {
    const key = String(group.group || group.key || "");
    return SOURCE_MENU_LABELS[key] || String(group.label || key);
}

/**
 * Converts one source group into a leaf combobox option, carrying a value, a label and an
 * icon.
 * @param {SourceGroup} group
 * @param {ReturnType<typeof familyMeta>} families
 * @returns {import('app/combobox').ComboboxOption}
 */
function toLeafOption(group, families) {
    const key = String(group.group || group.key);
    const icon = sourceIcon(key, String(group.label || ""), families);
    return {
        value: key,
        label: sourceLabel(group),
        icon: icon.icon,
        iconTitle: icon.iconTitle,
        disabled: group.disabled === true,
        badge: String(/** @type {*} */ (group).badge || ""),
        title: String(/** @type {*} */ (group).title || ""),
    };
}

/**
 * Keeps connected sources and unavailable sources referenced by the current builder buffer.
 *
 * @param {SourceGroup[]} groups
 * @param {Iterable<string>} referencedSources
 * @returns {SourceGroup[]}
 */
export function sourceGroupsForReferences(groups, referencedSources) {
    const referenced = new Set(Array.from(referencedSources, String));

    return groups
        .filter((group) => {
            const key = String(group.group || group.key || "");
            return /** @type {*} */ (group).available !== false || referenced.has(key);
        })
        .map((group) => {
            if (/** @type {*} */ (group).available !== false) {
                return group;
            }
            return {...group, disabled: true, badge: "Unavailable", title: unavailableTitle(group)};
        });
}

/** @param {string} name */
const withArticle = (name) => (/^[aeiou]/i.test(name) ? "an " : "a ") + name;

/**
 * The sentence a grayed source shows, which says what brings it.
 * @param {SourceGroup} group
 * @returns {string}
 */
export function unavailableTitle(group) {
    if (group.unavailable_title) {
        return group.unavailable_title;
    }
    if (group.needs_nfo_path) {
        return "Check Read NFO Files on a library path to use this source.";
    }
    return "Add " + withArticle(String(group.required_connection || "this source")) + " connection to use this source.";
}

/** @param {SourceGroup[]} groups @param {string} source */
export function sourceIsAvailable(groups, source) {
    const group = groups.find((candidate) => String(candidate.group || candidate.key || "") === source);
    return !group || /** @type {*} */ (group).available !== false;
}

/** The longest preset name a save takes, as `PresetLimits::NAME_LENGTH`. */
const MAX_PRESET_NAME_LENGTH = 100;

/**
 * Returns a draft name that does not match an existing preset name.
 *
 * @param {string} name
 * @param {Array<{name?: string}>} presets
 * @returns {string}
 */
export function uniquePresetDraftName(name, presets) {
    const baseName = name.trim();
    const existingNames = new Set(presets.map((preset) => String(preset?.name || "")));
    let candidate = baseName;
    let suffix = 1;
    while (existingNames.has(candidate)) {
        const ending = " (" + suffix + ")";
        candidate = baseName.slice(0, MAX_PRESET_NAME_LENGTH - ending.length) + ending;
        suffix++;
    }

    return candidate;
}

/**
 * Updates the note a builder shows while its preset uses fields of a source that is not set up.
 * The note says first that this preset uses fields from that source, because a shipped preset
 * such as Tabularr Default holds fields of sources a person may never have set up, then what
 * stays empty, matches nothing, or stays inactive, and then what sets each source up, so one
 * note names every source and every step. The Style Preset Builder passes only the sources of a
 * style that reads no column of a source that is set up, so a style such as one over Rating
 * IMDb and its other columns raises no note for it. A filter rule that compares two fields
 * still names its source that is not set up, because that comparison keeps the whole filter
 * from being applied, which the note's last sentence says.
 *
 * @param {"column"|"filter"|"style"} type
 * @param {SourceGroup[]} groups
 * @param {Iterable<string>} referencedSources
 * @param {Iterable<string>} comparedSources the sources a field comparison reads, which the table refuses
 */
export function updateBuilderSourceWarning(type, groups, referencedSources, comparedSources = []) {
    const warning = document.getElementById(type + "-builder-source-warning");
    if (!warning) {
        return;
    }

    const referenced = new Set(Array.from(referencedSources, String));
    const missing = groups.filter((group) => {
        const key = String(group.group || group.key || "");
        return referenced.has(key) && /** @type {*} */ (group).available === false;
    });
    // A group a setting brings is named by its own label, such as TMDB Details, because its
    // connection may already exist.
    /** @param {SourceGroup} group */
    const nameOf = (group) => String(group.unavailable_until ? (group.label || group.group || group.key) : (group.required_connection || "the required"));
    const sources = Array.from(new Set(missing.map(nameOf)));
    if (sources.length === 0) {
        setCalloutText(warning, "");
        warning.hidden = true;
        return;
    }

    // What sets each source up, in the order the sources are named, with every source a
    // connection brings in one clause, because they are all added on the same page. When
    // connections are all the note asks for, the clause says "those connections", because the
    // note has just named them.
    /** @type {string[]} */
    const steps = [];
    /** @type {string[]} */
    const connections = [];
    for (const group of missing) {
        const name = nameOf(group);
        const step = group.unavailable_until
            ? String(group.unavailable_until)
            : group.needs_nfo_path
                ? "Read NFO Files is turned on for a library path in " + settingsPath("Libraries")
                : "";
        if (step === "") {
            if (connections.length === 0) {
                steps.push("");
            }
            if (!connections.includes(name)) {
                connections.push(name);
            }
        } else if (!steps.includes(step)) {
            steps.push(step);
        }
    }
    const added = (connections.length === 1
        ? withArticle(connections[0]) + " connection is added"
        : (steps.length === 1 ? "those" : joinedList(connections)) + " connections are added") + " in " + settingsPath("Connections");
    const until = joinedList(steps.map((step) => step === "" ? added : step));
    const effect = type === "column"
        ? "the columns that show those fields stay empty"
        : type === "filter"
            ? "the filter rules that use those fields match nothing"
            : "the styles that use those fields stay inactive";
    setCalloutText(warning, "This preset uses fields from " + joinedList(sources) + ", so " + effect + " until " + until + ".");
    if (Array.from(comparedSources).some((source) => !sourceIsAvailable(groups, String(source)))) {
        setCalloutText(warning, (warning.textContent || "").trim()
            + " Until then, a comparison of two fields that reads one of them keeps the whole filter from being applied.");
    }
    warning.hidden = false;
}

/**
 * Builds the source and group options for a builder combobox, in one consistent order.
 *
 * The primary groups stay at the top level. A group belonging to a {@link familyMeta} family
 * nests under that family's one submenu parent, so Servarr, Media Server, Plex, Jellyfin and
 * Emby each get one and keep the family icon. Every `calc_*` group nests under a "Calculated"
 * parent whose children repeat the top-level group order, so a derived count sits one level
 * below the real column it is derived from. A secondary metadata group, such as Music Tags,
 * nests under one "Extra" submenu parent alongside the local groups. A separator after Extra
 * divides those local sources from Calculated and the connected-service families.
 *
 * @param {SourceGroup[]} groups
 * @returns {import('app/combobox').ComboboxOption[]}
 */
export function buildSourceOptions(groups) {
    const families = familyMeta();
    const validGroups = groups.filter((group) => {
        const key = String(group.group || group.key || "");
        return key !== "";
    });
    const byKey = new Map(validGroups.map((group) => [String(group.group || group.key), group]));
    const used = new Set();
    /** @type {SourceGroup[]} */
    const topLevelGroups = [];

    for (const key of PRIMARY_GROUP_ORDER) {
        const group = byKey.get(key);
        if (group) {
            topLevelGroups.push(group);
            used.add(key);
        }
    }

    validGroups.forEach((group) => {
        const key = String(group.group || group.key);
        if (!used.has(key) && sourceFamily(key, families) === "other") {
            topLevelGroups.push(group);
            used.add(key);
        }
    });

    /** @type {import('app/combobox').ComboboxOption[]} */
    const options = topLevelGroups.map((group) => toLeafOption(group, families));

    // The Calculated submenu repeats the main menu's order rather than the order the catalog
    // emitted, so it is derived from the top level built above: the position of `file` fixes
    // `calc_file`, and so on. Deriving it puts a new top-level group in the same place in the
    // submenu, with no second list to update.
    /** @type {Map<string, number>} */
    const topLevelRank = new Map(
        topLevelGroups.map((group, index) => [String(group.group || group.key), index]),
    );
    /** @param {string} groupKey */
    const calcRank = (groupKey) => {
        const mirrored = groupKey.slice("calc_".length);
        const rank = topLevelRank.get(mirrored);
        return rank === undefined ? Number.MAX_SAFE_INTEGER : rank;
    };

    // Build one submenu parent per family that has groups. Extra joins the local sources above
    // the divider; Calculated and the connected-service families stay below it.
    /** @type {import('app/combobox').ComboboxOption[]} */
    const localSubmenuParents = [];
    /** @type {import('app/combobox').ComboboxOption[]} */
    const secondarySubmenuParents = [];
    for (const family of Object.keys(families)) {
        const orderOf = family === "calc"
            ? calcRank
            : family === "extra"
                ? (/** @type {string} */ key) => {
                    const rank = EXTRA_GROUP_ORDER.indexOf(key);
                    return rank >= 0 ? rank : EXTRA_GROUP_ORDER.length;
                }
                : (/** @type {string} */ key) => serviceGroupOrder(key, family, families);
        const children = validGroups
            .filter((group) => sourceFamily(String(group.group || group.key), families) === family)
            .sort((a, b) => orderOf(String(a.group || a.key)) - orderOf(String(b.group || b.key)))
            .map((group) => {
                used.add(String(group.group || group.key));
                return toLeafOption(group, families);
            });
        if (children.length === 0) {
            continue;
        }
        const meta = families[family];
        const parent = {
            value: family,
            label: meta.label,
            icon: meta.icon,
            iconTitle: meta.iconTitle,
            children,
        };
        (family === "extra" ? localSubmenuParents : secondarySubmenuParents).push(parent);
    }

    const localOptions = options.concat(localSubmenuParents);
    if (secondarySubmenuParents.length > 0 && localOptions.length > 0) {
        localOptions[localOptions.length - 1].separator = true;
    }

    return localOptions.concat(secondarySubmenuParents);
}
