/**
 * Settings → Status. The update card.
 *
 * Mirrors: web/assets/js/app/settings-update.js
 *
 * Two buttons, two tasks, one card. The POST answers in milliseconds; a 45 MB
 * download does not. So the whole module is about not confusing the two. The
 * tests follow the three rules in its header: re-arm on the completion EVENT,
 * refresh only when the run has actually finished, and end on the response when
 * the launch itself was refused.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {installTaskKeys, TASK_KEYS} from "./support/task-keys-fixture.js";

/** @type {any} */ let settingsUpdate;

const CARD = `
<section id="update-card">
  <div id="update-status"></div>
  <button type="button" data-update-action="check">Check now</button>
  <button type="button" data-update-action="apply">Update to 0.2.0</button>
  <button type="button" id="unrelated">Something else</button>
</section>`;

const button = (action) => document.querySelector(`[data-update-action="${action}"]`);
const status = () => document.getElementById("update-status");
const busy = (action) => ({
    disabled: button(action).disabled,
    ariaBusy: button(action).getAttribute("aria-busy"),
});

function beforeRequest(element) {
    document.body.dispatchEvent(new CustomEvent("htmx:beforeRequest", {bubbles: false, detail: {elt: element}}));
}

function afterSwap() {
    document.body.dispatchEvent(new CustomEvent("htmx:afterSwap", {bubbles: false, detail: {}}));
}

function afterSettle() {
    document.body.dispatchEvent(new CustomEvent("htmx:afterSettle", {bubbles: false, detail: {}}));
}

function progress(payload) {
    window.dispatchEvent(new CustomEvent("task-progress", {detail: payload}));
}

/** Deliver a progress event the way main.js does, straight to the handler. */
function emit(payload) {
    settingsUpdate.handleUpdateProgressEvent(
        new CustomEvent("task-progress", {detail: payload}),
    );
}

beforeEach(async () => {
    installTaskKeys();
    // activeRun and the listeners-installed latch live in module scope.
    vi.resetModules();
    document.body.replaceWith(document.createElement("body"));
    document.body.innerHTML = CARD;
    settingsUpdate = await import("app/settings-update");
    settingsUpdate.initUpdateCard();
});

afterEach(() => {
    vi.clearAllMocks();
});

describe("starting a run", () => {
    it("disables both buttons and says which task was started", () => {
        beforeRequest(button("check"));

        expect(busy("check")).toEqual({disabled: true, ariaBusy: "true"});
        expect(busy("apply")).toEqual({disabled: true, ariaBusy: "true"});
        expect(status().textContent).toBe("Checking for updates…");
    });

    it("names the update rather than the check when Update was pressed", () => {
        beforeRequest(button("apply"));

        expect(status().textContent).toBe("Starting the update…");
    });

    it("marks the banner as busy and live so it is announced as it changes", () => {
        beforeRequest(button("check"));

        expect(status().getAttribute("role")).toBe("status");
        expect(status().getAttribute("aria-live")).toBe("polite");
        expect(status().getAttribute("aria-busy")).toBe("true");
        expect(status().className).toBe("callout");
    });

    it("ignores a request from anything that is not one of its buttons", () => {
        beforeRequest(document.getElementById("unrelated"));

        expect(busy("check")).toEqual({disabled: false, ariaBusy: null});
        expect(status().textContent).toBe("");
    });
});

describe("while a run is under way", () => {
    /**
     * The apply task narrates its download in bytes. Showing the task's own
     * words is the only way a 45 MB transfer reads as progress rather than as a
     * hang, which matters most here, because what the user just pressed is the
     * thing that restarts their server.
     */
    it("shows the task's own words rather than a generic spinner label", () => {
        beforeRequest(button("apply"));

        emit({task_key: TASK_KEYS.installUpdate, status: "running", message: "Downloaded 12.4 MB of 45.1 MB"});

        expect(status().textContent).toBe("Downloaded 12.4\u00A0MB of 45.1\u00A0MB");
        expect(status().querySelector("i").className).toContain("fa-spin");
    });

    it("falls back to a working label when the task said nothing", () => {
        beforeRequest(button("apply"));

        emit({task_key: TASK_KEYS.installUpdate, status: "running", message: ""});

        expect(status().textContent).toBe("Working…");
    });

    /** Queued is what the banner already says; re-rendering it would flicker. */
    it("leaves the queued banner alone for a queued event", () => {
        beforeRequest(button("check"));
        const before = status().textContent;

        emit({task_key: TASK_KEYS.updateCheck, status: "queued", message: "Waiting for a worker"});

        expect(status().textContent).toBe(before);
    });

    it("keeps the buttons disabled through a swap that re-rendered them enabled", () => {
        beforeRequest(button("check"));
        document.getElementById("update-card").innerHTML = `
          <div id="update-status"></div>
          <button type="button" data-update-action="check">Check now</button>`;
        expect(button("check").disabled).toBe(false);

        afterSettle();

        expect(button("check").disabled).toBe(true);
    });

    it("leaves the buttons alone on a swap when nothing is running", () => {
        afterSettle();

        expect(busy("check")).toEqual({disabled: false, ariaBusy: null});
    });

    /**
     * Before the status banner is swapped in there is no job id yet, so a
     * task-key match is accepted. Neither task allows a duplicate while
     * running, so there is nothing else either of them could be.
     */
    it("adopts the job id the server put on the banner it swapped in", () => {
        beforeRequest(button("check"));
        status().dataset.taskJobId = "912";
        afterSwap();

        emit({task_key: TASK_KEYS.updateCheck, task_job_id: "999", status: "completed", message: "Someone else's run"});
        expect(busy("check").disabled).toBe(true);

        emit({task_key: TASK_KEYS.updateCheck, task_job_id: "912", status: "completed", message: "Up to date."});
        expect(busy("check")).toEqual({disabled: false, ariaBusy: "false"});
    });

    it("keeps the job id it adopted when a later swap carries none", () => {
        beforeRequest(button("check"));
        status().dataset.taskJobId = "912";
        afterSwap();

        document.getElementById("update-card").innerHTML =
            '<div id="update-status"></div>'
            + '<button type="button" data-update-action="check">Check now</button>';
        afterSwap();
        // The settle is what re-disables the freshly rendered buttons; without
        // it the assertion below would be measuring the swap, not the job id.
        afterSettle();

        emit({task_key: TASK_KEYS.updateCheck, task_job_id: "999", status: "completed", message: "Someone else"});
        expect(busy("check").disabled).toBe(true);

        emit({task_key: TASK_KEYS.updateCheck, task_job_id: "912", status: "completed", message: "Up to date."});
        expect(busy("check").disabled).toBe(false);
    });

    it("accepts a matching task before a job id is known", () => {
        beforeRequest(button("check"));

        emit({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."});

        expect(status().textContent).toBe("Up to date.");
    });

    it("shows an update that installs now as work that goes on", () => {
        beforeRequest(button("check"));

        emit({task_key: TASK_KEYS.installUpdate, status: "completed", message: "Tabularr 9.9 is being installed.", notice_title: "Tabularr is updating"});

        expect(status().textContent).toContain("Tabularr 9.9 is being installed.");
        expect(status().getAttribute("aria-busy")).toBe("true");
        expect(busy("check").disabled).toBe(false);
    });

    it("accepts an event that names a job id before one has been adopted", () => {
        beforeRequest(button("check"));

        emit({task_key: TASK_KEYS.updateCheck, task_job_id: "912", status: "completed", message: "Up to date."});

        expect(status().textContent).toBe("Up to date.");
        expect(busy("check").disabled).toBe(false);
    });

    it("ignores an event from a task it does not own", () => {
        beforeRequest(button("check"));

        emit({task_key: TASK_KEYS.libraryScan, status: "completed", message: "Scan done"});

        expect(busy("check").disabled).toBe(true);
        expect(status().textContent).toBe("Checking for updates…");
    });

    it("ignores every event when nothing is running", () => {
        emit({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."});

        expect(status().textContent).toBe("");
    });

    it("reads a payload the transport delivered as a JSON string", () => {
        beforeRequest(button("check"));

        emit(JSON.stringify({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."}));

        expect(status().textContent).toBe("Up to date.");
    });

    it("survives a payload that is neither an object nor parseable JSON", () => {
        beforeRequest(button("check"));

        expect(() => emit("not json at all")).not.toThrow();
        expect(() => emit(null)).not.toThrow();
        expect(busy("check").disabled).toBe(true);
    });
});

describe("finishing", () => {
    /**
     * Missing a terminal status leaves the buttons disabled forever, because
     * nothing ever finishes.
     */
    it.each([
        ["completed", true],
        ["completed_with_errors", false],
        ["failed", false],
        ["canceled", false],
    ])("re-arms the buttons on %s", (jobStatus, success) => {
        beforeRequest(button("check"));

        emit({task_key: TASK_KEYS.updateCheck, status: jobStatus, message: "Finished"});

        expect(busy("check")).toEqual({disabled: false, ariaBusy: "false"});
        expect(status().className)
            .toContain(success ? "callout--success" : "callout--danger");
    });

    it("stops saying the banner is busy once the run is over", () => {
        beforeRequest(button("check"));
        expect(status().getAttribute("aria-busy")).toBe("true");

        emit({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."});

        expect(status().getAttribute("aria-busy")).toBe("false");
    });

    it("matches a terminal status whatever its case", () => {
        beforeRequest(button("check"));

        emit({task_key: TASK_KEYS.updateCheck, status: "COMPLETED", message: "Up to date."});

        expect(busy("check").disabled).toBe(false);
    });

    it("supplies its own closing words when the task said nothing", () => {
        beforeRequest(button("check"));
        emit({task_key: TASK_KEYS.updateCheck, status: "completed", message: ""});
        expect(status().textContent).toBe("Done.");

        beforeRequest(button("check"));
        emit({task_key: TASK_KEYS.updateCheck, status: "failed", message: ""});
        expect(status().textContent).toBe("That did not finish.");
    });

    /**
     * The state rows the card reads are written at the end of the run, so an
     * earlier refresh would re-render exactly what is already on screen. It is
     * scoped to the card: the About section around it carries the version and
     * schema rows, and re-swapping those is churn for nothing.
     */
    it("re-reads the card, and only the card, once the run has finished", () => {
        const refreshes = [];
        document.getElementById("update-card").addEventListener("refresh", () => refreshes.push("card"));
        beforeRequest(button("check"));

        emit({task_key: TASK_KEYS.updateCheck, status: "running", message: "Reading the feed"});
        expect(refreshes).toEqual([]);

        emit({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."});
        expect(refreshes).toEqual(["card"]);
    });

    it("finishes a run only once", () => {
        const refreshes = [];
        document.getElementById("update-card").addEventListener("refresh", () => refreshes.push("card"));
        beforeRequest(button("check"));

        emit({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."});
        emit({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."});

        expect(refreshes).toEqual(["card"]);
    });
});

describe("a launch that never became a run", () => {
    /**
     * A launch refused outright (CSRF, engine refusal) answers an error banner
     * and no job id. Nothing will ever emit for it, so it has to end on the
     * response or the buttons stay dead until the page is reloaded.
     */
    it("ends on the swapped-in error banner rather than waiting for an event", () => {
        beforeRequest(button("apply"));
        status().dataset.databaseActionState = "error";

        afterSwap();

        expect(busy("apply")).toEqual({disabled: false, ariaBusy: "false"});
    });

    it("stays running for a banner that carries no error state", () => {
        beforeRequest(button("apply"));
        status().dataset.taskJobId = "912";

        afterSwap();

        expect(busy("apply").disabled).toBe(true);
    });

    it.each(["htmx:responseError", "htmx:sendError", "htmx:timeout"])(
        "ends the run and says so on %s",
        (eventName) => {
            beforeRequest(button("apply"));

            document.body.dispatchEvent(new CustomEvent(eventName, {
                bubbles: false,
                detail: {elt: button("apply")},
            }));

            expect(busy("apply")).toEqual({disabled: false, ariaBusy: "false"});
            expect(status().textContent).toBe("That could not be started.");
            expect(status().className).toContain("callout--danger");
        },
    );

    it("does nothing for a transport failure when no run was ever started", () => {
        const refreshes = [];
        document.getElementById("update-card").addEventListener("refresh", () => refreshes.push("card"));

        document.body.dispatchEvent(new CustomEvent("htmx:responseError", {
            bubbles: false,
            detail: {elt: button("apply")},
        }));

        expect(refreshes).toEqual([]);
        expect(status().textContent).toBe("");
    });

    it("ignores a transport failure from anything that is not one of its buttons", () => {
        beforeRequest(button("apply"));

        document.body.dispatchEvent(new CustomEvent("htmx:responseError", {
            bubbles: false,
            detail: {elt: document.getElementById("unrelated")},
        }));

        expect(busy("apply").disabled).toBe(true);
    });
});

describe("wiring", () => {
    it("installs its listeners once, however often the card is initialized", () => {
        const refreshes = [];
        document.getElementById("update-card").addEventListener("refresh", () => refreshes.push("card"));

        settingsUpdate.initUpdateCard();
        settingsUpdate.initUpdateCard();
        beforeRequest(button("check"));
        emit({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."});

        expect(refreshes).toEqual(["card"]);
    });

    it("does not touch a button the card never disabled", () => {
        button("check").disabled = true;

        beforeRequest(button("check"));
        // The apply button is now busy-marked; the check button was already
        // disabled by the server, so re-arming must leave it as it found it.
        document.querySelectorAll("[data-update-action]").forEach((element) => {
            delete element.dataset.updateBusy;
        });
        emit({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."});

        expect(button("check").disabled).toBe(true);
    });

    it("survives a card with no status banner at all", () => {
        status().remove();

        expect(() => beforeRequest(button("check"))).not.toThrow();
        expect(busy("check").disabled).toBe(true);
    });

    it("ignores progress delivered through the window event when nothing started", () => {
        progress({task_key: TASK_KEYS.updateCheck, status: "completed", message: "Up to date."});

        expect(status().textContent).toBe("");
    });
});

/**
 * The silence watchdog.
 *
 * A terminal Mercure event is not guaranteed to exist. The publisher gates task events on
 * presence, so a run whose Status tab is not subscribed at that moment emits no
 * `task.progress` at all and there is nothing to replay afterwards. The card therefore asks
 * the server what the job is doing once it has heard nothing for the silence window, and the
 * job's recorded status is what ends the run.
 */
describe("a run whose terminal event never arrives", () => {
    /** Mirrors SILENCE_MS in the module, which does not export it. */
    const SILENCE_MS = 20000;

    /** The shape GET /ui/tasks/{id} answers with. */
    function jobResponse(job) {
        return {ok: true, status: 200, json: () => Promise.resolve({ok: true, data: {job}})};
    }

    /** Puts a job id on the banner the way the server's swapped-in response does. */
    function adopt(jobId) {
        status().dataset.taskJobId = String(jobId);
        afterSwap();
    }

    beforeEach(() => {
        vi.useFakeTimers();
        global.fetch = vi.fn();
    });

    afterEach(() => {
        vi.useRealTimers();
        delete global.fetch;
    });

    it("asks the server once the silence window has passed", async () => {
        beforeRequest(button("check"));
        adopt(7);
        global.fetch.mockResolvedValue(jobResponse({status: "failed", errorMessage: "Update check failed."}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(global.fetch).toHaveBeenCalledWith("/ui/tasks/7", {cache: "no-store", credentials: "same-origin", method: "GET", headers: {}});
    });

    it("ends the run on the job's recorded failure", async () => {
        beforeRequest(button("check"));
        adopt(7);
        global.fetch.mockResolvedValue(jobResponse({status: "failed", errorMessage: "Update check failed."}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(status().textContent).toBe("Update check failed.");
        expect(status().className).toContain("callout--danger");
        expect(busy("check")).toEqual({disabled: false, ariaBusy: "false"});
    });

    it("ends the run on the job's recorded success", async () => {
        beforeRequest(button("check"));
        adopt(7);
        global.fetch.mockResolvedValue(jobResponse({status: "completed", latestLogLine: "Up to date."}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(status().textContent).toBe("Up to date.");
        expect(status().className).toContain("callout--success");
    });

    it("supplies its own closing words when the job recorded none", async () => {
        beforeRequest(button("check"));
        adopt(7);
        global.fetch.mockResolvedValue(jobResponse({status: "canceled"}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(status().textContent).toBe("That did not finish.");
    });

    it("does not ask before the window has passed", async () => {
        beforeRequest(button("check"));
        adopt(7);

        await vi.advanceTimersByTimeAsync(SILENCE_MS - 1);

        expect(global.fetch).not.toHaveBeenCalled();
    });

    /**
     * The apply task downloads 45 MB. A quiet minute is a slow transfer rather than a lost
     * event, and only a finished job may end the card.
     */
    it("keeps a still-running job running and asks again later", async () => {
        beforeRequest(button("apply"));
        adopt(7);
        global.fetch.mockResolvedValue(jobResponse({status: "running", latestLogLine: "Downloading."}));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(busy("apply").disabled).toBe(true);
        expect(status().textContent).toBe("Starting the update…");

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(global.fetch).toHaveBeenCalledTimes(2);
        expect(busy("apply").disabled).toBe(true);
    });

    it("keeps the run alive when the request fails", async () => {
        beforeRequest(button("check"));
        adopt(7);
        global.fetch.mockRejectedValue(new Error("offline"));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(busy("check").disabled).toBe(true);

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(global.fetch).toHaveBeenCalledTimes(2);
    });

    /** The job is gone, so no status will ever come back and waiting for one is the hang. */
    it("ends the run when the job no longer exists", async () => {
        beforeRequest(button("check"));
        adopt(7);
        global.fetch.mockResolvedValue({ok: false, status: 404, json: () => Promise.resolve({})});

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(status().textContent).toBe("That did not finish.");
        expect(busy("check")).toEqual({disabled: false, ariaBusy: "false"});

        await vi.advanceTimersByTimeAsync(SILENCE_MS * 2);

        expect(global.fetch).toHaveBeenCalledTimes(1);
    });

    it("keeps the run alive when the server refuses the request", async () => {
        beforeRequest(button("check"));
        adopt(7);
        global.fetch.mockResolvedValue({ok: false, status: 500, json: () => Promise.resolve({})});

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(busy("check").disabled).toBe(true);
    });

    it("waits rather than guessing when no job id ever arrived", async () => {
        beforeRequest(button("check"));

        await vi.advanceTimersByTimeAsync(SILENCE_MS);

        expect(global.fetch).not.toHaveBeenCalled();
        expect(busy("check").disabled).toBe(true);
    });

    /** Every event that belongs to the run restarts the window, so a healthy run never polls. */
    it("never asks while progress events keep arriving", async () => {
        beforeRequest(button("apply"));
        adopt(7);

        for (let i = 0; i < 4; i++) {
            await vi.advanceTimersByTimeAsync(SILENCE_MS - 1000);
            emit({task_key: TASK_KEYS.installUpdate, task_job_id: "7", status: "running", message: "Downloading."});
        }

        expect(global.fetch).not.toHaveBeenCalled();
        expect(busy("apply").disabled).toBe(true);
    });

    it("stops asking once an event has finished the run", async () => {
        beforeRequest(button("check"));
        adopt(7);
        emit({task_key: TASK_KEYS.updateCheck, task_job_id: "7", status: "completed", message: "Up to date."});

        await vi.advanceTimersByTimeAsync(SILENCE_MS * 3);

        expect(global.fetch).not.toHaveBeenCalled();
    });

    it("stops asking once the launch was refused outright", async () => {
        beforeRequest(button("check"));
        status().dataset.databaseActionState = "error";
        afterSwap();

        await vi.advanceTimersByTimeAsync(SILENCE_MS * 3);

        expect(global.fetch).not.toHaveBeenCalled();
        expect(busy("check").disabled).toBe(false);
    });
});
