/**
 * Settings → Metadata: the metadata source priority list and the field orders, whose moves
 * write the hidden order fields that the page's Save button posts.
 *
 * Mirrors: web/assets/js/app/settings-metadata-priority.js
 *
 * The module deliberately knows nothing about which metadata sources exist.
 * The server renders one row per source from the PHP enum and this reorders
 * opaque rows. The previous implementation kept its own copy of the list, which
 * had not been touched since Lidarr, Jellyfin and Emby joined: it filtered a
 * five-source ordering down to two and dropped a click on "Prefer Jellyfin"
 * on the floor. So the tests here use sources the module cannot name, and one
 * that did not exist when it was written.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {initMetadataPriority} from "app/settings-metadata-priority";
import {appState} from "app/state";

const originalStateToken = appState.csrfToken;
const originalBootstrapToken = window.mediaUiBootstrap.csrfToken;

/** Five sources, in the order the server rendered them. */
const SOURCES = ["servarr", "plex", "jellyfin", "emby", "lidarr"];

function rowHtml(source) {
    return `
    <li class="metadata-priority-row" data-metadata-source="${source}">
      <span data-metadata-rank></span>
      <span class="name">${source}</span>
      <button type="button" data-metadata-move="up">↑</button>
      <button type="button" data-metadata-move="down">↓</button>
    </li>`;
}

function mount(sources = SOURCES) {
    document.head.innerHTML = '<meta name="csrf-token" content="tok-123">';
    document.body.innerHTML = `
      <ol id="metadata-priority-list">${sources.map(rowHtml).join("")}</ol>
      <p id="metadata-priority-message"></p>`;
}

const order = () => Array.from(
    document.querySelectorAll(".metadata-priority-row"),
    (row) => row.dataset.metadataSource,
);
const ranks = () => Array.from(
    document.querySelectorAll("#metadata-priority-list [data-metadata-rank]"),
    (node) => node.textContent,
);
const moveButton = (source, direction) => document.querySelector(
    `.metadata-priority-row[data-metadata-source="${source}"] [data-metadata-move="${direction}"]`,
);
beforeEach(() => {
    appState.csrfToken = "";
    window.mediaUiBootstrap.csrfToken = "";
    mount();
    global.fetch = vi.fn();
});

afterEach(() => {
    appState.csrfToken = originalStateToken;
    window.mediaUiBootstrap.csrfToken = originalBootstrapToken;
    document.head.innerHTML = "";
    document.body.innerHTML = "";
    vi.clearAllMocks();
});

describe("stamping the list", () => {
    it("numbers every row from one on init", () => {
        initMetadataPriority();

        expect(ranks()).toEqual(["1", "2", "3", "4", "5"]);
    });

    /** Nothing sits above the first row or below the last. */
    it("deadens the move that would take a row off either end", () => {
        initMetadataPriority();

        expect(moveButton("servarr", "up").disabled).toBe(true);
        expect(moveButton("servarr", "down").disabled).toBe(false);
        expect(moveButton("lidarr", "up").disabled).toBe(false);
        expect(moveButton("lidarr", "down").disabled).toBe(true);
        expect(moveButton("jellyfin", "up").disabled).toBe(false);
    });

    it("deadens both ends of a single-source list", () => {
        mount(["plex"]);

        initMetadataPriority();

        expect(moveButton("plex", "up").disabled).toBe(true);
        expect(moveButton("plex", "down").disabled).toBe(true);
    });

    it("does nothing at all on a page without the list", () => {
        document.body.innerHTML = "";

        expect(() => initMetadataPriority()).not.toThrow();
        expect(global.fetch).not.toHaveBeenCalled();
    });
});

describe("reordering", () => {
    /**
     * The source that broke the previous implementation: a click on a row it
     * could not name matched no branch and was dropped on the floor.
     */
    it("moves a source the module has never heard of", () => {
        mount(["servarr", "plex", "jellyfin"]);
        initMetadataPriority();

        moveButton("jellyfin", "up").click();

        expect(order()).toEqual(["servarr", "jellyfin", "plex"]);
        expect(ranks()).toEqual(["1", "2", "3"]);
    });

    it("moves a row down past its next neighbor", () => {
        initMetadataPriority();

        moveButton("servarr", "down").click();

        expect(order()).toEqual(["plex", "servarr", "jellyfin", "emby", "lidarr"]);
    });

    it("re-stamps the ranks after every move", () => {
        initMetadataPriority();

        moveButton("lidarr", "up").click();

        expect(ranks()).toEqual(["1", "2", "3", "4", "5"]);
    });

    it("re-deadens the ends as rows arrive at them", () => {
        initMetadataPriority();

        moveButton("plex", "up").click();

        expect(moveButton("plex", "up").disabled).toBe(true);
        expect(moveButton("servarr", "up").disabled).toBe(false);
    });

    /**
     * Repeated presses should walk a row up the list, so focus stays on the
     * button that was pressed rather than on whatever the DOM move left it on.
     */
    it("keeps the keyboard on the button that was pressed", () => {
        initMetadataPriority();
        const up = moveButton("lidarr", "up");
        up.focus();

        up.click();

        expect(document.activeElement).toBe(moveButton("lidarr", "up"));
    });

    /**
     * Dispatched rather than `.click()`d: a real click on a disabled button is
     * swallowed by the browser before it reaches the delegated listener, so
     * `.click()` here would assert nothing about the guard at all. What is being
     * pinned is that a click which DOES reach the list. Synthetic, or from a
     * control the server deadened while a save was in flight. Is refused.
     */
    it("refuses a press that reaches it from a deadened move button", () => {
        initMetadataPriority();
        const up = moveButton("jellyfin", "up");
        up.disabled = true;

        up.dispatchEvent(new MouseEvent("click", {bubbles: true}));

        expect(order()).toEqual(SOURCES);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it("leaves a row where it is when there is no neighbor to swap with", () => {
        initMetadataPriority();

        moveButton("servarr", "up").dispatchEvent(new MouseEvent("click", {bubbles: true}));

        expect(order()).toEqual(SOURCES);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it("ignores a click that landed on neither move button", () => {
        initMetadataPriority();

        document.querySelector(".metadata-priority-row .name").click();

        expect(global.fetch).not.toHaveBeenCalled();
    });
});

describe("writing the new order", () => {
    /** The page form around the list, with the hidden field the Save button posts. */
    function mountInForm(sources = SOURCES) {
        document.body.innerHTML = `
          <form id="settings-metadata-form">
            <input type="hidden" name="precedence" data-settings-post-changed data-metadata-order-of="metadata-priority-list" value="${sources.join(",")}">
            <ol id="metadata-priority-list">${sources.map(rowHtml).join("")}</ol>
          </form>`;
    }
    const hidden = () => document.querySelector('input[name="precedence"]');

    it("sends no request, because the order waits for the page's Save button", () => {
        mountInForm();
        initMetadataPriority();

        moveButton("jellyfin", "up").click();

        expect(global.fetch).not.toHaveBeenCalled();
    });

    it("writes the whole order, highest precedence first, into the hidden field", () => {
        mountInForm();
        initMetadataPriority();

        moveButton("jellyfin", "up").click();

        expect(hidden().value).toBe("servarr,jellyfin,plex,emby,lidarr");
    });

    it("tells the page form once per move, so Save lights up", () => {
        mountInForm();
        const changes = vi.fn();
        document.getElementById("settings-metadata-form").addEventListener("change", changes);
        initMetadataPriority();

        moveButton("jellyfin", "up").click();

        expect(changes).toHaveBeenCalledTimes(1);
    });

    /** Moved back, the field holds what the page drew, so the page has no unsaved change. */
    it("gives the hidden field back the drawn order when a row moves back", () => {
        mountInForm();
        initMetadataPriority();

        moveButton("jellyfin", "up").click();
        moveButton("jellyfin", "down").click();

        expect(hidden().value).toBe(SOURCES.join(","));
    });

    it("keeps the new order on screen", () => {
        mountInForm();
        initMetadataPriority();

        moveButton("jellyfin", "up").click();

        expect(order()).toEqual(["servarr", "jellyfin", "plex", "emby", "lidarr"]);
    });
});

describe("a field's own order", () => {
    /** One field row under the main list, inside the section the listener sits on. */
    function mountField({shipsFollowing = false} = {}) {
        document.body.innerHTML = `
          <form>
          <section id="metadata-priority">
            <input type="hidden" name="precedence" data-metadata-order-of="metadata-priority-list" value="servarr,themoviedb">
            <ol id="metadata-priority-list">${["servarr", "themoviedb"].map(rowHtml).join("")}</ol>
            <details data-metadata-field="original_language"${shipsFollowing ? " data-metadata-field-ships-following" : ""}>
              <input type="hidden" name="field_order[original_language]" value="servarr,themoviedb,-">
              <summary><span data-metadata-field-order>Default</span></summary>
              <p data-metadata-field-waits>Same as Metadata Priority until TMDB is connected.</p>
              <ol data-metadata-field-list="original_language">
                ${["servarr", "themoviedb"].map((source) => `
                  <li class="metadata-priority-row" data-metadata-source="${source}">
                    <span data-metadata-rank></span>
                    <span class="metadata-priority-name">${source}</span>
                    <button type="button" data-metadata-move="up">↑</button>
                    <button type="button" data-metadata-move="down">↓</button>
                  </li>`).join("")}
                <li data-metadata-unused>Not Used</li>
              </ol>
              <button type="button" data-metadata-field-reset disabled>Use Metadata Priority</button>
            </details>
          </section>
          </form>`;
    }

    const fieldRow = (source, direction) => document.querySelector(
        `[data-metadata-field-list] [data-metadata-source="${source}"] [data-metadata-move="${direction}"]`,
    );
    const fieldHidden = () => document.querySelector('input[name="field_order[original_language]"]');
    const summary = () => document.querySelector("[data-metadata-field-order]");

    it("writes the field's order, leaves the main list alone, and empties the row's Default", () => {
        mountField();
        initMetadataPriority();

        fieldRow("themoviedb", "up").click();

        expect(fieldHidden().value).toBe("themoviedb,servarr,-");
        expect(document.querySelector('input[name="precedence"]').value).toBe("servarr,themoviedb");
        expect(order().slice(0, 2)).toEqual(["servarr", "themoviedb"]);
        expect(summary().textContent).toBe("");
        expect(document.querySelector("[data-metadata-field-waits]")).toBeNull();
        expect(document.querySelector("[data-metadata-field-reset]").disabled).toBe(false);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it("says Default again when a row moves back to the order the page drew", () => {
        mountField();
        initMetadataPriority();

        fieldRow("themoviedb", "up").click();
        fieldRow("themoviedb", "down").click();

        expect(fieldHidden().value).toBe("servarr,themoviedb,-");
        expect(summary().textContent).toBe("Default");
    });

    /** Use Metadata Priority empties the field, which the save reads as following the main order. */
    it("makes the field follow the main order, in the main order, when reset", () => {
        mountField({shipsFollowing: true});
        initMetadataPriority();
        moveButton("themoviedb", "up").click();
        fieldRow("themoviedb", "down").click();
        const reset = document.querySelector("[data-metadata-field-reset]");
        reset.disabled = false;

        reset.click();

        expect(fieldHidden().value).toBe("");
        expect(Array.from(document.querySelectorAll("[data-metadata-field-list] .metadata-priority-row"), (row) => row.dataset.metadataSource))
            .toEqual(["themoviedb", "servarr"]);
        expect(summary().textContent).toBe("Default");
        expect(reset.disabled).toBe(true);
        expect(global.fetch).not.toHaveBeenCalled();
    });

    it("says nothing on the right of a reset field that ships an order of its own", () => {
        mountField();
        initMetadataPriority();
        const reset = document.querySelector("[data-metadata-field-reset]");
        reset.disabled = false;

        reset.click();

        expect(summary().textContent).toBe("");
    });
});

describe("the sources a field does not use", () => {
    /** @returns {HTMLElement} */
    function mountField() {
        document.body.innerHTML = `
          <section id="field-order">
            <details data-metadata-field="collection">
              <input type="hidden" name="field_order[collection]" value="servarr,themoviedb,-,plex">
              <summary><span data-metadata-field-order></span></summary>
              <ol data-metadata-field-list="collection">
                ${rowHtml("servarr")}${rowHtml("themoviedb")}
                <li data-metadata-unused>Not Used</li>
                ${rowHtml("plex")}
              </ol>
              <button type="button" data-metadata-field-reset></button>
            </details>
          </section>`;
        return document.querySelector("[data-metadata-field-list]");
    }
    const fieldHidden = () => document.querySelector('input[name="field_order[collection]"]');

    it("says which list comes first while the field uses it", () => {
        const list = mountField();
        const note = document.createElement("span");
        note.dataset.metadataFieldNote = "plex";
        document.querySelector("[data-metadata-field] summary").append(note);
        document.body.insertAdjacentHTML("beforeend", `<section id="metadata-priority"><ol id="metadata-priority-list">${["servarr", "plex"].map(rowHtml).join("")}</ol></section>`);
        const mainRow = document.querySelector('#metadata-priority-list [data-metadata-source="plex"]');
        initMetadataPriority();
        expect(note.hidden).toBe(true);

        mainRow.querySelector('[data-metadata-move="up"]').click();
        expect(note.hidden).toBe(true);

        list.querySelector('[data-metadata-source="plex"] [data-metadata-move="up"]').click();
        expect(note.hidden).toBe(false);

        mainRow.querySelector('[data-metadata-move="down"]').click();
        expect(note.hidden).toBe(true);
    });

    it("moves a row across the line and writes the mark where it is", () => {
        const list = mountField();
        initMetadataPriority();

        moveButton("plex", "up").click();

        expect(fieldHidden().value).toBe("servarr,themoviedb,plex,-");
        expect(list.lastElementChild.matches("[data-metadata-unused]")).toBe(true);
        expect(moveButton("plex", "down").disabled).toBe(false);
    });

    it("numbers only the used rows and keeps one of them", () => {
        const list = mountField();
        initMetadataPriority();

        moveButton("themoviedb", "down").click();

        expect(fieldHidden().value).toBe("servarr,-,themoviedb,plex");
        expect(Array.from(list.querySelectorAll("[data-metadata-rank]"), (node) => node.textContent)).toEqual(["1", "", ""]);
        expect(list.querySelector('[data-metadata-source="plex"]').classList.contains("metadata-priority-row--unused")).toBe(true);
        expect(moveButton("servarr", "down").disabled).toBe(true);
        expect(moveButton("plex", "down").disabled).toBe(true);
        expect(moveButton("plex", "up").disabled).toBe(false);
    });
});
