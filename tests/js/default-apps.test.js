/**
 * Tests for default-apps.js: the Default Apps rule list on Settings → Desktop. A change goes to
 * the server in order, keeps the keyboard's place, and says what happened, and the desktop app
 * names the rules whose app it does not have.
 *
 * Mirrors: web/assets/js/app/default-apps.js
 */

import {afterEach, beforeAll, beforeEach, describe, expect, it, vi} from "vitest";

import {installActionDelegation} from "app/actions";
import {installDefaultApps, openingRules, rulesNamingApp, sendRuleChange} from "app/default-apps";
import {installDesktopShell, resetDesktopShellForTests} from "app/desktop-shell";

/** @type {Record<string, (event: any) => void>} */
let listeners = {};

/** @param {string[]} names */
function fakeShell(names) {
    return {
        core: {
            invoke: (command) => Promise.resolve(command === "list_user_apps"
                ? names.map((name) => ({name, program: `C:/${name}.exe`, missing: false}))
                : null),
        },
        event: {
            listen: (event, handler) => {
                listeners[event] = handler;
                return Promise.resolve(() => {});
            },
        },
    };
}

/** One row as `opening-rules-settings.php` renders it. */
function row(id, rule = {}) {
    const isLast = id === "everything_else";
    const data = {id, group: id, title: id, kind: "preview", browser: "", app: "", isLast, opensNothing: false, ...rule};
    return `<div data-rule-item data-rule-id="${id}"${isLast ? " data-rule-everything-else" : ""} data-opening-rule='${JSON.stringify(data)}'>
        ${isLast ? "" : `<button class="shared-builder-drag-handle" id="opening-rule-${id}-handle"></button><span class="shared-builder-row-num"></span>`}
        <div class="inline-status" data-rule-missing-app></div>
        <button id="opening-rule-${id}-edit"></button>
    </div>`;
}

/** The card, its rows in this order, as the server renders it. */
function cardOf(rows) {
    return `<div id="opening-rules-settings" data-opening-groups="[]" data-on-mount="default-apps.card-mounted"><div data-rule-list>${rows.join("")}</div></div>`;
}

const HEAD = "<div id=\"opening-rules-status\" class=\"inline-status\"></div><button id=\"opening-rules-add\" disabled></button>";
const THREE = [row("video"), row("audio"), row("image"), row("everything_else")];

async function mount(cardHtml) {
    document.body.innerHTML = HEAD + cardHtml;
    document.body.dispatchEvent(new Event("htmx:afterSettle", {bubbles: true}));
    await new Promise((resolve) => setTimeout(resolve, 0));
}

const order = () => [...document.querySelectorAll("[data-rule-item]")].map((item) => item.getAttribute("data-rule-id"));
const status = () => document.getElementById("opening-rules-status")?.textContent ?? "";
const missingLine = (id) => document.querySelector(`[data-rule-id="${id}"] [data-rule-missing-app]`)?.textContent ?? "";

/** A fetch that answers each call in turn, and the calls it was given. */
function answering(...answers) {
    const calls = [];
    vi.stubGlobal("fetch", vi.fn((url, init) => {
        calls.push({url, method: init.method, body: String(init.body)});
        const answer = answers.shift();
        if (answer instanceof Error) {
            return Promise.reject(answer);
        }
        const {status: code = 200, body} = answer;
        return Promise.resolve({ok: code < 400, status: code, text: () => Promise.resolve(body)});
    }));
    return calls;
}

function press(id, key) {
    const handle = document.getElementById(`opening-rule-${id}-handle`);
    handle.focus();
    handle.dispatchEvent(new KeyboardEvent("keydown", {key, altKey: true, bubbles: true, cancelable: true}));
}

beforeAll(() => {
    installActionDelegation();
    installDefaultApps();
});

beforeEach(() => {
    listeners = {};
    resetDesktopShellForTests();
    window.htmx = /** @type {any} */ ({process: vi.fn(), trigger: vi.fn()});
});

afterEach(() => {
    resetDesktopShellForTests();
    vi.unstubAllGlobals();
    document.body.innerHTML = "";
});

describe("the rules", () => {
    it("are read from the rows, in order", async () => {
        await mount(cardOf(THREE));

        expect(openingRules().map((rule) => rule.id)).toEqual(["video", "audio", "image", "everything_else"]);
    });

    it("count the ones that open files with an app", async () => {
        await mount(cardOf([row("video", {kind: "user_app", app: "VLC"}), row("audio", {kind: "preview", app: "VLC"}), row("everything_else")]));

        expect(rulesNamingApp("VLC")).toBe(1);
        expect(rulesNamingApp("MPV")).toBe(0);
    });

    it("let a rule be added once they have loaded", async () => {
        await mount(cardOf(THREE));

        expect(/** @type {HTMLButtonElement} */ (document.getElementById("opening-rules-add")).disabled).toBe(false);
    });
});

describe("a rule whose app is not on this computer", () => {
    const vlc = row("video", {kind: "user_app", app: "VLC", browser: "preview"});

    it("says so, and what its files do instead", async () => {
        installDesktopShell(fakeShell(["MPV"]));
        await mount(cardOf([vlc, row("everything_else")]));

        await vi.waitFor(() => expect(missingLine("video")).toBe("VLC is not on this computer, so here these files open in Preview."));
        expect(document.querySelector("[data-rule-missing-app]")?.classList.contains("inline-status--warning")).toBe(true);
    });

    it("offers Download where the rule names no view", async () => {
        installDesktopShell(fakeShell([]));
        await mount(cardOf([row("video", {kind: "user_app", app: "VLC"}), row("everything_else")]));
        listeners["user-apps-changed"]({payload: []});

        expect(missingLine("video")).toBe("VLC is not on this computer, so here these files offer Download.");
    });

    it("clears the line once an app of that name is added in any window", async () => {
        installDesktopShell(fakeShell(["MPV"]));
        await mount(cardOf([vlc, row("everything_else")]));
        listeners["user-apps-changed"]({payload: [{name: "MPV", program: "C:/mpv.exe", missing: false}]});
        expect(missingLine("video")).not.toBe("");

        listeners["user-apps-changed"]({payload: [{name: "VLC", program: "C:/vlc.exe", missing: false}]});

        expect(missingLine("video")).toBe("");
    });

    it("says nothing on a rule that opens no file", async () => {
        installDesktopShell(fakeShell([]));
        await mount(cardOf([row("video", {kind: "user_app", app: "VLC", opensNothing: true}), row("everything_else")]));
        listeners["user-apps-changed"]({payload: []});

        expect(missingLine("video")).toBe("");
    });

    it("keeps its line on the card a change draws again", async () => {
        installDesktopShell(fakeShell([]));
        const card = cardOf([vlc, row("everything_else")]);
        await mount(card);
        listeners["user-apps-changed"]({payload: []});
        answering({body: card});

        await sendRuleChange("PUT", "/video", new URLSearchParams());

        expect(missingLine("video")).toContain("VLC is not on this computer");
    });
});

describe("a change", () => {
    it("draws the card again, says Saved, and keeps focus on the same control", async () => {
        await mount(cardOf(THREE));
        const calls = answering({body: cardOf([row("video", {kind: "ask"}), ...THREE.slice(1)])});
        document.getElementById("opening-rule-video-edit")?.focus();

        const {ok} = await sendRuleChange("PUT", "/video", new URLSearchParams({kind: "ask"}));

        expect(ok).toBe(true);
        expect(calls[0]).toMatchObject({url: "/ui/settings/opening-rules/video", method: "PUT"});
        expect(openingRules()[0].kind).toBe("ask");
        expect(status()).toBe("Saved");
        expect(document.activeElement?.id).toBe("opening-rule-video-edit");
    });

    it("keeps the card and answers with the server's reason when it is refused", async () => {
        await mount(cardOf(THREE));
        answering({status: 422, body: JSON.stringify({ok: false, error: {message: "Choose an app for One of Your Apps."}})});

        const result = await sendRuleChange("POST", "", new URLSearchParams());

        expect(result).toEqual({ok: false, message: "Choose an app for One of Your Apps."});
        expect(order()).toEqual(["video", "audio", "image", "everything_else"]);
    });

    it("says that the Server did not answer", async () => {
        await mount(cardOf(THREE));
        answering(new TypeError("Failed to fetch"));

        expect(await sendRuleChange("DELETE", "/video", new URLSearchParams())).toEqual({
            ok: false,
            message: "The rule was not saved, because the Server did not answer.",
        });
    });

    it("waits for the one before it, and draws the card once, after the last", async () => {
        await mount(cardOf(THREE));
        const calls = answering({body: cardOf([row("image"), row("everything_else")])}, {body: cardOf([row("audio"), row("everything_else")])});

        const first = sendRuleChange("DELETE", "/video", new URLSearchParams());
        const second = sendRuleChange("DELETE", "/image", new URLSearchParams());
        await first;
        expect(order()).toEqual(["video", "audio", "image", "everything_else"]);
        await second;

        expect(calls.map((call) => call.url)).toEqual(["/ui/settings/opening-rules/video", "/ui/settings/opening-rules/image"]);
        expect(order()).toEqual(["audio", "everything_else"]);
    });

    it("draws what the server accepted when a later change is refused", async () => {
        await mount(cardOf(THREE));
        answering({body: cardOf([row("audio"), row("everything_else")])}, {status: 422, body: "{}"});

        void sendRuleChange("DELETE", "/video", new URLSearchParams());
        await sendRuleChange("DELETE", "/nothing", new URLSearchParams());

        expect(order()).toEqual(["audio", "everything_else"]);
    });
});

describe("Alt and an arrow key on a rule's handle", () => {
    it("moves the rule, sends the order without Everything Else, and keeps focus for the next press", async () => {
        await mount(cardOf(THREE));
        const calls = answering({body: cardOf([row("image"), row("video"), row("audio"), row("everything_else")])}, {body: cardOf([row("image"), row("video"), row("audio"), row("everything_else")])});

        press("image", "ArrowUp");
        expect(document.activeElement?.id).toBe("opening-rule-image-handle");
        press("image", "ArrowUp");

        expect(order()).toEqual(["image", "video", "audio", "everything_else"]);
        expect(document.querySelector("[data-rule-id='image'] .shared-builder-row-num")?.textContent).toBe("1");
        await vi.waitFor(() => expect(calls.length).toBe(2));
        await vi.waitFor(() => expect(status()).toBe("Saved"));
        expect(decodeURIComponent(calls[1].body)).toContain("order[]=image&order[]=video&order[]=audio");
        expect(calls[1].body).not.toContain("everything_else");
        expect(document.activeElement?.id).toBe("opening-rule-image-handle");
    });

    it("stops at Everything Else, and sends nothing", async () => {
        await mount(cardOf(THREE));
        const calls = answering();

        press("image", "ArrowDown");

        expect(order()).toEqual(["video", "audio", "image", "everything_else"]);
        expect(calls).toEqual([]);
    });

    it("puts the rule back when the move is refused, and says why", async () => {
        await mount(cardOf(THREE));
        answering(new TypeError("Failed to fetch"));

        press("image", "ArrowUp");
        expect(order()).toEqual(["video", "image", "audio", "everything_else"]);

        await vi.waitFor(() => expect(status()).toBe("The rule was not saved, because the Server did not answer."));
        expect(order()).toEqual(["video", "audio", "image", "everything_else"]);
        expect(document.activeElement?.id).toBe("opening-rule-image-handle");
    });
});

describe("a card that does not load", () => {
    function fail(name, elt) {
        elt.dispatchEvent(new CustomEvent(name, {bubbles: true, detail: {elt}}));
    }

    for (const name of ["htmx:responseError", "htmx:sendError", "htmx:timeout"]) {
        it(`says so after ${name}, with Try Again`, async () => {
            await mount("<div id=\"opening-rules-settings\">Loading…</div>");
            const card = document.getElementById("opening-rules-settings");

            fail(name, card);

            expect(card.querySelector("[role='alert']")?.textContent).toContain("The rules could not be loaded.");
            /** @type {HTMLElement} */ (card.querySelector("[data-action='default-apps.retry']")).click();
            expect(window.htmx.trigger).toHaveBeenCalledWith(card, "retry");
            expect(card.textContent).toContain("Loading…");
        });
    }

    it("is not taken for another element's failed request", async () => {
        await mount(`${cardOf(THREE)}<div id="other"></div>`);

        fail("htmx:responseError", document.getElementById("other"));
        fail("htmx:responseError", document.getElementById("opening-rule-video-edit"));

        expect(order()).toEqual(["video", "audio", "image", "everything_else"]);
    });
});

describe("a browser tab", () => {
    it("says nothing about a rule's app, because it has no apps of its own", async () => {
        vi.resetModules();
        const fresh = await import("app/default-apps");
        document.body.innerHTML = HEAD + cardOf([row("video", {kind: "user_app", app: "VLC"}), row("everything_else")]);

        expect(fresh.thisComputersApps()).toBeNull();
        expect(fresh.missingAppLine({kind: "user_app", app: "VLC", browser: ""})).toBe("");
    });
});
