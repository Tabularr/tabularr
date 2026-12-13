/**
 * One app section of the title tag editor: what it stages, what it warns about, and the
 * remote keys Save posts for it.
 */

import {beforeEach, describe, expect, it, vi} from "vitest";

import {appTagChangesValue, createAppTagSection, normalizedTagLabel, servarrTagName} from "app/title-tag-app-sections";

/** @returns {*} a Sonarr Main section with a linked current tag, an unlinked one and an offered one */
function sonarr(overrides = {}) {
    return {
        connection_id: 4,
        name: "Sonarr Main",
        type: "sonarr",
        tag_noun: "tag",
        normalize_names: true,
        hidden_tags: [],
        options: [
            {
                remote_key: "3", remote_name: "dont-dl-x265", label: "Dont DL X265", color: "style-red", icon: "",
                current: true, linked_tag: 12,
                links: [{mapping_id: 30, tag_id: 12, direction: "bidirectional", enabled: true, hidden: false}],
                add_warnings: [],
                remove_warnings: ["Rule NOT X265 adds this tag back while it matches this series.", "Sonarr Main uses this tag for release profile No x265."],
            },
            {
                remote_key: "5", remote_name: "dual-audio-only", label: "dual-audio-only", color: "", icon: "",
                current: true, linked_tag: null, links: [], add_warnings: [], remove_warnings: [],
            },
            {
                remote_key: "8", remote_name: "anime", label: "Anime", color: "style-violet", icon: "",
                current: false, linked_tag: 7,
                links: [{mapping_id: 31, tag_id: 7, direction: "bidirectional", enabled: true, hidden: false}],
                add_warnings: ["Rule Strip removes this tag from series it does not match."], remove_warnings: [],
            },
            {
                remote_key: "9", remote_name: "kids", label: "Kids", color: "", icon: "",
                current: false, linked_tag: 9,
                links: [{mapping_id: 32, tag_id: 9, direction: "inbound", enabled: true, hidden: false}],
                add_warnings: [], remove_warnings: [],
            },
        ],
        ...overrides,
    };
}

/** The markup partials/tags/title-strip.php renders for one section. */
function sectionRoot() {
    document.body.innerHTML = `
        <div data-app-tag-section="4">
          <div data-app-tag-picker="4"></div>
          <div data-app-tag-warnings></div>
          <div class="inline-status inline-status--sm" role="alert" data-app-tag-status></div>
        </div>`;
    return /** @type {HTMLElement} */ (document.querySelector("[data-app-tag-section]"));
}

function tokens() {
    return Array.from(document.querySelectorAll("[data-app-tag-picker] .token-field-token"), (token) => token.querySelector(".token-field-label")?.textContent);
}

/** Types into the section's search and answers the menu's rows once the library has been asked. */
async function menuFor(query) {
    const input = /** @type {HTMLInputElement} */ (document.querySelector("[data-app-tag-picker] .token-field-text"));
    input.value = query;
    input.focus();
    input.dispatchEvent(new Event("input", {bubbles: true}));
    await new Promise((resolve) => {
        setTimeout(resolve, 250);
    });
    return Array.from(document.querySelectorAll("[data-app-tag-picker] [role='option']"));
}

/** @param {Element} row */
function pick(row) {
    row.dispatchEvent(new MouseEvent("mousedown", {bubbles: true, cancelable: true}));
}

function removeToken(label) {
    const token = Array.from(document.querySelectorAll("[data-app-tag-picker] .token-field-token"))
        .find((node) => node.querySelector(".token-field-label")?.textContent === label);
    token?.querySelector(".token-field-remove")?.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true}));
}

beforeEach(() => {
    document.body.replaceChildren();
});

describe("servarrTagName", () => {
    it("builds the lowercase dashed name ServarrTagName stores", () => {
        expect(servarrTagName("  Don't Encode  ")).toBe("dont-encode");
        expect(servarrTagName("Phase Five!")).toBe("phase-five");
        expect(servarrTagName("Ünïcode Tag")).toBe("ünïcode-tag");
        expect(servarrTagName("--")).toBe("");
    });
});

describe("an app section", () => {
    it("starts on the tags the app gives the title and changes nothing", () => {
        const section = createAppTagSection(sonarr(), sectionRoot(), () => {});

        expect(tokens()).toEqual(["Dont DL X265", "dual-audio-only"]);
        expect(section.change()).toEqual({connection_id: 4, add: [], remove: [], create: []});
        expect(appTagChangesValue([section])).toBe("");
    });

    it("names the app's own name for a linked tag in its tooltip", () => {
        createAppTagSection(sonarr(), sectionRoot(), () => {});

        const linked = document.querySelector("[data-app-tag-picker] .token-field-token");
        expect(linked?.getAttribute("data-tooltip")).toBe("Sonarr Main names it \u2068dont-dl-x265\u2069.");
    });

    it("stages a removal with its warnings, and Undo keeps the tag", () => {
        const onChange = vi.fn();
        const section = createAppTagSection(sonarr(), sectionRoot(), onChange);

        removeToken("Dont DL X265");

        expect(section.change().remove).toEqual(["3"]);
        expect(onChange).toHaveBeenCalled();
        const warnings = document.querySelector("[data-app-tag-warnings]");
        expect(warnings?.querySelector(".title-tag-editor-change-head")?.textContent).toContain("Save removes \u2068Dont DL X265\u2069 from \u2068Sonarr Main\u2069.");
        expect(Array.from(warnings?.querySelectorAll(".inline-status--warning") || [], (line) => line.textContent)).toEqual([
            "Rule NOT X265 adds this tag back while it matches this series.",
            "Sonarr Main uses this tag for release profile No x265.",
        ]);

        /** @type {HTMLButtonElement} */ (warnings?.querySelector("button")).click();

        expect(section.change().remove).toEqual([]);
        expect(warnings?.children.length).toBe(0);
        expect(tokens()).toContain("Dont DL X265");
    });

    it("stages a pick as an add by its remote key and shows the add's warnings", async () => {
        const section = createAppTagSection(sonarr(), sectionRoot(), () => {});

        const rows = await menuFor("ani");
        pick(rows[0]);

        expect(section.change()).toEqual({connection_id: 4, add: ["8"], remove: [], create: []});
        expect(document.querySelector("[data-app-tag-warnings]")?.textContent).toContain("Rule Strip removes this tag from series it does not match.");
        const staged = Array.from(document.querySelectorAll("[data-app-tag-picker] .token-field-token")).pop();
        expect(staged?.classList.contains("title-tag-editor-staged")).toBe(true);
        expect(staged?.getAttribute("data-tooltip")).toContain("Save adds this tag to \u2068Sonarr Main\u2069.");
    });

    it("finds a linked tag by the app's name for it", async () => {
        createAppTagSection(sonarr(), sectionRoot(), () => {});

        const rows = await menuFor("kid");

        expect(rows.map((row) => row.textContent)).toEqual(["Kids", "Create “\u2068kid\u2069” in \u2068Sonarr Main\u2069"]);
    });

    it("offers to create a name the app does not hold, under the name the app stores", async () => {
        const section = createAppTagSection(sonarr(), sectionRoot(), () => {});

        const rows = await menuFor("Phase Five");
        expect(rows.map((row) => row.textContent)).toEqual(["Create “\u2068phase-five\u2069” in \u2068Sonarr Main\u2069"]);
        expect(rows[0].classList.contains("is-highlighted")).toBe(true);
        pick(rows[0]);

        // The token shows the name Sonarr stores, and Save gets the name typed, which the tag it
        // makes here takes.
        expect(section.change().create).toEqual(["Phase Five"]);
        expect(tokens()).toContain("phase-five");
        expect(appTagChangesValue([section])).toBe(JSON.stringify([{connection_id: 4, add: [], remove: [], create: ["Phase Five"]}]));
    });

    it("offers no create row for a name the app already holds", async () => {
        createAppTagSection(sonarr(), sectionRoot(), () => {});

        const rows = await menuFor("Dual Audio Only");

        expect(rows.map((row) => row.textContent)).not.toContain("Create “dual-audio-only” in Sonarr Main");
    });

    it("keeps a Plex label as typed", async () => {
        const section = createAppTagSection(sonarr({name: "Plex Main", type: "plex", tag_noun: "label", normalize_names: false, options: []}), sectionRoot(), () => {});

        const rows = await menuFor("Watch Later");
        pick(rows[0]);

        expect(section.change().create).toEqual(["Watch Later"]);
    });

    it("stages what another editor carried: adds, removals and created names", () => {
        const section = createAppTagSection(sonarr(), sectionRoot(), () => {});

        section.stage({add: ["8", "404"], remove: ["5"], create: ["New One", "anime"]});

        expect(section.change()).toEqual({connection_id: 4, add: ["8"], remove: ["5"], create: ["New One"]});
    });

    it("moves a tag picked here only through a Both Ways link that is enabled and shown", () => {
        const config = sonarr();
        config.options[2].links.push({mapping_id: 40, tag_id: 21, direction: "bidirectional", enabled: false, hidden: false});
        config.options[3].links.push({mapping_id: 41, tag_id: 22, direction: "bidirectional", enabled: true, hidden: true});
        const section = createAppTagSection(config, sectionRoot(), () => {});

        expect(section.bothWaysOption(7)?.remote_key).toBe("8");
        expect(section.bothWaysOption(9)).toBeNull();
        expect(section.bothWaysOption(21)).toBeNull();
        expect(section.bothWaysOption(22)).toBeNull();
    });

    it("mutes a hidden tag the app holds and gives a hidden tag it dropped a fixed token", () => {
        const config = sonarr({hidden_tags: [
            {mapping_id: 30, remote_key: "dont-dl-x265", label: "Dont DL X265", color: "", icon: ""},
            {mapping_id: 32, remote_key: "kids", label: "Kids", color: "", icon: ""},
        ]});
        const section = createAppTagSection(config, sectionRoot(), () => {});

        const muted = Array.from(document.querySelectorAll(".title-tag-editor-hidden-token"));
        expect(muted.map((token) => token.querySelector(".token-field-label")?.textContent)).toEqual(["Kids", "Dont DL X265"]);
        expect(muted.map((token) => token.querySelector("[data-app-tag-show]")?.getAttribute("data-app-tag-show"))).toEqual(["32", "30"]);
        expect(muted[1].lastElementChild?.classList.contains("token-field-remove")).toBe(true);
        expect(section.change()).toEqual({connection_id: 4, add: [], remove: [], create: []});
    });

    it("keeps an error in view until the editor is built again", () => {
        const section = createAppTagSection(sonarr(), sectionRoot(), () => {});

        section.showError("Sonarr Main did not answer.");

        expect(document.querySelector("[data-app-tag-status]")?.textContent).toBe("Sonarr Main did not answer.");
        expect(document.querySelector("[data-app-tag-status]")?.classList.contains("inline-status--error")).toBe(true);
    });
});

/** A Plex Main section with no catalog label, and the tags here 4K, Anime and Kids. */
function plexWithLibrary(overrides = {}) {
    return sonarr({connection_id: 4, name: "Plex Main", type: "plex", tag_noun: "label", normalize_names: false, options: [],
        tag_links: [], tag_titles: [{tag_id: 40, titles: 16}], ...overrides});
}

const LIBRARY = {tags: [
    {id: 40, label: "4K", color: "style-blue", icon: ""},
    {id: 7, label: "Anime", color: "style-violet", icon: ""},
], has: []};

describe("a tag here typed in an app section", () => {
    it("matches tag names as the tag catalog does", () => {
        expect(normalizedTagLabel("  Date   Night ")).toBe("date night");
    });

    it("is offered as that tag, and Save links it and says how many titles the link reaches", async () => {
        const section = createAppTagSection(plexWithLibrary(), sectionRoot(), () => {}, LIBRARY);

        const rows = await menuFor("4k");
        expect(rows.map((row) => row.textContent)).toEqual(["Send 4K to \u2068Plex Main\u2069"]);
        expect(rows[0].querySelector(".title-tag-chip")?.textContent).toContain("4K");
        expect(rows[0].classList.contains("is-highlighted")).toBe(true);
        pick(rows[0]);

        expect(tokens()).toEqual(["4K"]);
        expect(section.change()).toEqual({connection_id: 4, add: [], remove: [], create: [], send: [40]});
        expect(document.querySelector("[data-app-tag-warnings]")?.textContent)
            .toBe("Save links \u20684K\u2069 to \u2068Plex Main\u2069, so \u2068Plex Main\u2069 gets it on all 17 titles in \u2068Plex Main\u2069 that have \u20684K\u2069.");
    });

    it("says the next Sync Title Tags run reaches the titles Save does not send to", async () => {
        createAppTagSection(plexWithLibrary({tag_titles: [{tag_id: 40, titles: 1049}], save_sends: 500}), sectionRoot(), () => {}, LIBRARY);

        pick((await menuFor("4K"))[0]);

        expect(document.querySelector("[data-app-tag-warnings]")?.textContent)
            .toBe("Save links \u20684K\u2069 to \u2068Plex Main\u2069, so \u2068Plex Main\u2069 gets it on all 1,050 titles in \u2068Plex Main\u2069 that have \u20684K\u2069."
                + " Save adds it to this title and 500 others, and the next Sync Title Tags run adds it to the rest.");
    });

    it("names no later run when Save sends to every title", async () => {
        createAppTagSection(plexWithLibrary({tag_titles: [{tag_id: 40, titles: 500}], save_sends: 500}), sectionRoot(), () => {}, LIBRARY);

        pick((await menuFor("4K"))[0]);

        expect(document.querySelector("[data-app-tag-warnings]")?.textContent).not.toContain("Sync Title Tags");
    });

    it("counts this title once when it has the tag already", async () => {
        createAppTagSection(plexWithLibrary(), sectionRoot(), () => {}, {...LIBRARY, has: [40]});

        pick((await menuFor("4K"))[0]);

        expect(document.querySelector("[data-app-tag-warnings]")?.textContent).toContain("all 16 titles");
    });

    it("adds a tag that links there already without saying it links", async () => {
        const section = createAppTagSection(plexWithLibrary({tag_links: [{tag_id: 40, remote_name: "4K", both_ways: true, hidden: false}]}), sectionRoot(), () => {}, LIBRARY);

        pick((await menuFor("4K"))[0]);

        expect(section.change().send).toEqual([40]);
        expect(document.querySelector("[data-app-tag-warnings]")?.textContent).toBe("");
    });

    it("is the linked catalog tag's own row when its link names one", async () => {
        createAppTagSection(sonarr(), sectionRoot(), () => {}, LIBRARY);

        const rows = await menuFor("anime");

        expect(rows.map((row) => row.textContent)).toEqual(["Anime"]);
    });

    it("takes the place of an unlinked app tag of the name its link would use", async () => {
        const config = plexWithLibrary({options: [{remote_key: "4k", remote_name: "4K", label: "4K", color: "", icon: "",
            current: false, linked_tag: null, links: [], add_warnings: [], remove_warnings: []}]});
        createAppTagSection(config, sectionRoot(), () => {}, LIBRARY);

        const rows = await menuFor("4K");

        expect(rows.map((row) => row.textContent)).toEqual(["Send 4K to \u2068Plex Main\u2069"]);
    });

    it("is not offered when another tag here links to the app tag of that name", async () => {
        const config = plexWithLibrary({options: [{remote_key: "4k", remote_name: "4K", label: "UHD", color: "", icon: "",
            current: false, linked_tag: 99, links: [{mapping_id: 5, tag_id: 99, direction: "inbound", enabled: true, hidden: false}],
            add_warnings: [], remove_warnings: []}]});
        createAppTagSection(config, sectionRoot(), () => {}, LIBRARY);

        const rows = await menuFor("4K");

        expect(rows.map((row) => row.textContent)).toEqual(["UHD"]);
    });

    it("says a created name also makes a linked tag here", async () => {
        createAppTagSection(sonarr(), sectionRoot(), () => {}, LIBRARY);

        pick((await menuFor("Phase Five"))[0]);

        expect(document.querySelector("[data-app-tag-warnings]")?.textContent)
            .toBe("Save creates \u2068phase-five\u2069 in \u2068Sonarr Main\u2069, and the tag \u2068Phase Five\u2069 here, linked to it.");
    });

    it("moves a top search pick through a Both Ways link whose label no catalog holds yet", () => {
        const section = createAppTagSection(plexWithLibrary({tag_links: [
            {tag_id: 40, remote_name: "4K", both_ways: true, hidden: false},
            {tag_id: 7, remote_name: "Anime", both_ways: false, hidden: false},
        ]}), sectionRoot(), () => {}, LIBRARY);

        expect(section.bothWaysValue(7)).toBeNull();
        const value = /** @type {string} */ (section.bothWaysValue(40));
        section.select(value);

        expect(section.adds(value)).toBe(true);
        expect(section.change().send).toEqual([40]);
    });

    it("stages a send another editor carried", () => {
        const section = createAppTagSection(plexWithLibrary(), sectionRoot(), () => {}, LIBRARY);

        section.stage({send: [40, 404]});

        expect(section.change().send).toEqual([40]);
    });
});
