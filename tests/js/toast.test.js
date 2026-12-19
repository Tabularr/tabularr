/**
 * Non-blocking toast notifications.
 *
 * Mirrors: web/assets/js/app/toast.js
 *
 * Seven other test files mock this module away; none run it. It is what
 * replaced blocking `alert()` across the app, so the things worth pinning are
 * the ones a silent regression would cost: that the message is set as TEXT and
 * not as markup, that an error is announced as an alert rather than a status,
 * and that a toast actually leaves again.
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {dismissToast, dismissToastsWithin, readingTimeMs, toast} from "app/toast";

const stack = () => document.getElementById("toast-stack");
const toasts = () => Array.from(document.querySelectorAll(".toast"));

beforeEach(() => {
    document.body.innerHTML = "";
    vi.useFakeTimers();
});

// A dialog strip still showing follows its dialog out of the page into the stack, so the next
// test's fresh page would inherit it.
afterEach(() => {
    document.querySelectorAll(".toast").forEach((element) => dismissToast(/** @type {HTMLElement} */ (element)));
    vi.advanceTimersByTime(300);
    vi.useRealTimers();
});

describe("showing a toast", () => {
    it("creates the shared stack once and appends into it", () => {
        toast.info("First");
        toast.info("Second");

        expect(document.querySelectorAll("#toast-stack").length).toBe(1);
        expect(stack().children.length).toBe(2);
        expect(stack().className).toBe("toast-stack");
    });

    it("reuses a stack the page already rendered", () => {
        document.body.innerHTML = '<div id="toast-stack" class="toast-stack"><div class="pre-existing"></div></div>';

        toast.info("Hello");

        expect(document.querySelectorAll("#toast-stack").length).toBe(1);
        expect(stack().children.length).toBe(2);
    });

    it("carries the variant in its class, and hands the element back", () => {
        const element = toast.success("Preset saved.");

        expect(element.classList.contains("toast")).toBe(true);
        expect(element.classList.contains("toast--success")).toBe(true);
        expect(element.querySelector(".toast__msg").textContent).toBe("Preset saved.");
    });

    it("defaults an unnamed variant to info", () => {
        toast.info("Anything");

        expect(toasts()[0].classList.contains("toast--info")).toBe(true);
    });

    /**
     * Toast messages carry server text and file paths. Setting the message as
     * markup would make a filename containing angle brackets render as HTML.
     */
    it("writes the message as text, never as markup", () => {
        toast.error('Could not read <img src=x onerror="boom"> & co.');

        const message = document.querySelector(".toast__msg");
        expect(message.textContent).toBe('Could not read <img src=x onerror="boom"> & co.');
        expect(message.querySelector("img")).toBeNull();
        expect(message.children.length).toBe(0);
    });

    /**
     * A sentence the server sent carries each name it holds between two marks, which a toast, a
     * plain text, shows as the name's words alone, so a copied message carries no hidden characters.
     */
    it("shows a marked name as its words, without the marks", () => {
        toast.error("Press \u2061Install\u2062 beside \u2061Tesseract\u2062.");

        expect(document.querySelector(".toast__msg").textContent).toBe("Press Install beside Tesseract.");
    });

    /**
     * An error interrupts; the other three do not. Announcing everything as an
     * alert makes a screen reader cut the user off for a routine confirmation.
     */
    it("announces an error as an alert and everything else as a status", () => {
        expect(toast.error("Failed.").getAttribute("role")).toBe("alert");
        expect(toast.success("Saved.").getAttribute("role")).toBe("status");
        expect(toast.info("FYI.").getAttribute("role")).toBe("status");
        expect(toast.warning("Careful.").getAttribute("role")).toBe("status");
    });

    it("gives each variant its own icon", () => {
        const icons = ["info", "success", "error", "warning"]
            .map((variant) => toast[variant](variant).querySelector(".toast__icon").className);

        expect(new Set(icons).size).toBe(4);
        icons.forEach((className) => expect(className).toContain("fa-solid"));
    });

    it("offers a dismiss button that names itself", () => {
        toast.info("Hello");

        expect(document.querySelector(".toast__close").getAttribute("aria-label")).toBe("Dismiss");
    });

    /** The enter transition needs the element laid out before the class lands. */
    it("marks the toast visible so its enter transition runs", () => {
        expect(toast.info("Hello").classList.contains("toast--visible")).toBe(true);
    });
});

describe("dismissing", () => {
    it("dismisses a surface's scoped and anchored toasts and cancels their timers", () => {
        document.body.innerHTML = '<div class="modal-content" id="surface"><button id="trigger">Save</button></div>';
        const surface = document.getElementById("surface");
        const trigger = document.getElementById("trigger");
        surface.getBoundingClientRect = () => ({height: 100});
        // An anchor on screen has a height, which jsdom does not give it.
        trigger.getBoundingClientRect = () => ({top: 300, bottom: 330, left: 400, right: 500, width: 100, height: 30, x: 400, y: 300});
        trigger.dispatchEvent(new Event("pointerdown", {bubbles: true}));
        const scoped = toast.info("Saved.", {timeoutMs: 8000});
        const anchored = toast.warning("Check the title.", {anchor: trigger, timeoutMs: 8000});
        const unrelated = toast.info("A background task finished.", {placement: "stack", timeoutMs: 0});

        dismissToastsWithin(surface);

        expect(scoped.classList.contains("toast--leaving")).toBe(true);
        expect(anchored.classList.contains("toast--leaving")).toBe(true);
        expect(unrelated.classList.contains("toast--leaving")).toBe(false);
        vi.advanceTimersByTime(200);
        expect(toasts()).toEqual([unrelated]);
        expect(vi.getTimerCount()).toBe(0);
    });

    it("leaves on its own after the default timeout", () => {
        toast.info("Hello");

        vi.advanceTimersByTime(2999);
        expect(toasts()).toHaveLength(1);

        vi.advanceTimersByTime(1);
        expect(toasts()[0].classList.contains("toast--leaving")).toBe(true);

        vi.advanceTimersByTime(200);
        expect(toasts()).toHaveLength(0);
    });

    it("honors a timeout the caller asked for", () => {
        toast.info("Hello", {timeoutMs: 1000});

        vi.advanceTimersByTime(1000 + 200);

        expect(toasts()).toHaveLength(0);
    });

    /** A zero timeout is a sticky toast, not an instant one. */
    it("stays until dismissed by hand when the timeout is zero", () => {
        toast.error("Something is badly wrong.", {timeoutMs: 0});

        vi.advanceTimersByTime(60000);

        expect(toasts()).toHaveLength(1);
    });

    it("leaves when its close button is pressed", () => {
        toast.info("Hello", {timeoutMs: 0});

        document.querySelector(".toast__close").click();

        expect(toasts()[0].classList.contains("toast--leaving")).toBe(true);
        vi.advanceTimersByTime(200);
        expect(toasts()).toHaveLength(0);
    });

    it("survives being dismissed twice", () => {
        toast.info("Hello", {timeoutMs: 100});
        document.querySelector(".toast__close").click();

        expect(() => vi.advanceTimersByTime(1000)).not.toThrow();
        expect(toasts()).toHaveLength(0);
    });

    it("leaves when dismissed from code, once", () => {
        const el = toast.info("Hello", {timeoutMs: 0});
        dismissToast(el);
        dismissToast(el);

        expect(el.classList.contains("toast--leaving")).toBe(true);
        vi.advanceTimersByTime(200);
        expect(toasts()).toHaveLength(0);
    });
});

describe("how long a toast stays", () => {
    const leaving = (element) => element.classList.contains("toast--leaving");

    /** Edit Tracks' confirmations are this short, and they keep their quick 3 s exit. */
    it("gives a short message the 3 s floor", () => {
        expect(readingTimeMs("Saved.", "success")).toBe(3000);
        expect(readingTimeMs("Marked 1 track for removal", "success")).toBe(3060);
    });

    it("adds reading time for every character of a longer message", () => {
        const message = "That file was moved out of its folder. Run Scan & Update so the library catches up.";

        expect(readingTimeMs(message, "info")).toBe(1500 + 60 * message.length);
        expect(readingTimeMs(message + "!", "info") - readingTimeMs(message, "info")).toBe(60);
    });

    it("caps a very long message at 10 s", () => {
        expect(readingTimeMs("x".repeat(500), "info")).toBe(10000);
        expect(readingTimeMs("x".repeat(500), "error")).toBe(10000);
    });

    /** A failure needs time to take in what went wrong, whatever its length. */
    it("gives an error 2 s more than any other variant", () => {
        const message = "The preset could not be saved.";
        const others = ["info", "success", "warning"].map((variant) => readingTimeMs(message, variant));

        expect(new Set(others)).toEqual(new Set([1500 + 60 * message.length]));
        expect(readingTimeMs(message, "error")).toBe(others[0] + 2000);
        expect(readingTimeMs("No.", "error")).toBe(1500 + 180 + 2000);
    });

    it("leaves a long message up until its reading time is over", () => {
        const message = "That file was moved out of its folder. Run Scan & Update so the library catches up.";
        const element = toast.info(message, {placement: "stack"});
        const due = readingTimeMs(message, "info");

        vi.advanceTimersByTime(due - 1);
        expect(leaving(element)).toBe(false);

        vi.advanceTimersByTime(1);
        expect(leaving(element)).toBe(true);
    });

    it("lets a caller's timeout replace the reading time", () => {
        const element = toast.error("x".repeat(200), {timeoutMs: 1000});

        vi.advanceTimersByTime(1000);

        expect(leaving(element)).toBe(true);
    });
});

describe("how long a toast with a button stays", () => {
    const leaving = (element) => element.classList.contains("toast--leaving");
    const button = {label: "Review", onClick: () => {}};

    /** The toast of one Bazarr download left after 5.8 s, before a reader could reach Review. */
    it("stays at least 10 s, however short its message", () => {
        const message = "Bazarr downloaded English subtitles for Some Show.";
        expect(readingTimeMs(message, "info")).toBeLessThan(10000);
        const element = toast.info(message, {placement: "stack", action: button});

        vi.advanceTimersByTime(9999);
        expect(leaving(element)).toBe(false);

        vi.advanceTimersByTime(1);
        expect(leaving(element)).toBe(true);
    });

    it("stays at least 10 s for every caller, even one that asks for less", () => {
        const undo = toast.success("Removed 2 tracks", {timeoutMs: 3000, action: {label: "Undo", onClick: () => {}}});

        vi.advanceTimersByTime(9999);
        expect(leaving(undo)).toBe(false);

        vi.advanceTimersByTime(1);
        expect(leaving(undo)).toBe(true);
    });

    it("keeps a longer time a caller asks for, and one that stays until dismissed", () => {
        const longer = toast.info("Working", {timeoutMs: 15000, action: button});
        const sticky = toast.info("Working", {timeoutMs: 0, action: {label: "Stop", onClick: () => {}}});

        vi.advanceTimersByTime(14999);
        expect(leaving(longer)).toBe(false);
        vi.advanceTimersByTime(60000);
        expect(leaving(longer)).toBe(true);
        expect(leaving(sticky)).toBe(false);
    });

    /** A refusal by Library Access gets its button without the caller asking, and so the 10 s too. */
    it("gives a button the toast adds by itself the same 10 s", () => {
        const element = toast.error("Rename Files cannot run: Library Access is read only.", {placement: "stack"});
        expect(element.querySelector(".toast__action")).not.toBeNull();

        vi.advanceTimersByTime(9999);
        expect(leaving(element)).toBe(false);
    });

    it("still stays while the pointer or the focus rests on it after its 10 s", () => {
        const pointed = toast.info("Short.", {placement: "stack", action: button});
        const focused = toast.info("Short.", {placement: "stack", action: button});
        pointed.dispatchEvent(new Event("pointerenter"));
        focused.querySelector(".toast__action").focus();

        vi.advanceTimersByTime(60000);

        expect(leaving(pointed)).toBe(false);
        expect(leaving(focused)).toBe(false);
    });

    it("leaves a toast without a button to its reading time", () => {
        const element = toast.info("Saved.", {placement: "stack"});

        vi.advanceTimersByTime(3000);

        expect(leaving(element)).toBe(true);
    });
});

describe("holding a toast", () => {
    const leaving = (element) => element.classList.contains("toast--leaving");
    const enter = (element) => element.dispatchEvent(new Event("pointerenter"));
    const leave = (element) => element.dispatchEvent(new Event("pointerleave"));

    it("stays while the pointer is over it, however long past its time", () => {
        const element = toast.info("Hello");
        vi.advanceTimersByTime(1000);
        enter(element);

        vi.advanceTimersByTime(60000);

        expect(leaving(element)).toBe(false);
    });

    it("leaves a short grace after the pointer leaves once its time is up", () => {
        const element = toast.info("Hello");
        enter(element);
        vi.advanceTimersByTime(5000);
        leave(element);

        vi.advanceTimersByTime(1499);
        expect(leaving(element)).toBe(false);

        vi.advanceTimersByTime(1);
        expect(leaving(element)).toBe(true);
    });

    /** The clock runs while the toast is held, so a brief pass over it buys no extra time. */
    it("keeps the rest of its time when the pointer passes over it early", () => {
        const element = toast.info("Hello");
        vi.advanceTimersByTime(500);
        enter(element);
        vi.advanceTimersByTime(500);
        leave(element);

        vi.advanceTimersByTime(1999);
        expect(leaving(element)).toBe(false);

        vi.advanceTimersByTime(1);
        expect(leaving(element)).toBe(true);
    });

    it("never leaves sooner than the grace once the pointer leaves", () => {
        const element = toast.info("Hello");
        vi.advanceTimersByTime(2900);
        enter(element);
        leave(element);

        vi.advanceTimersByTime(1499);
        expect(leaving(element)).toBe(false);

        vi.advanceTimersByTime(1);
        expect(leaving(element)).toBe(true);
    });

    it("stays while focus is on one of its buttons", () => {
        const element = toast.success("Removed 2 tracks", {action: {label: "Undo", onClick: () => {}}});
        element.querySelector(".toast__action").focus();

        vi.advanceTimersByTime(60000);

        expect(leaving(element)).toBe(false);
    });

    it("stays while focus moves between its own buttons", () => {
        const element = toast.success("Removed 2 tracks", {action: {label: "Undo", onClick: () => {}}});
        element.querySelector(".toast__action").focus();
        element.querySelector(".toast__close").focus();

        vi.advanceTimersByTime(60000);

        expect(leaving(element)).toBe(false);
    });

    it("leaves a short grace after focus leaves once its time is up", () => {
        document.body.innerHTML = '<button id="elsewhere">Elsewhere</button>';
        const element = toast.info("Hello", {placement: "stack"});
        element.querySelector(".toast__close").focus();
        vi.advanceTimersByTime(5000);

        document.getElementById("elsewhere").focus();

        vi.advanceTimersByTime(1499);
        expect(leaving(element)).toBe(false);
        vi.advanceTimersByTime(1);
        expect(leaving(element)).toBe(true);
    });

    it("stays while focus remains after the pointer leaves", () => {
        const element = toast.info("Hello");
        element.querySelector(".toast__close").focus();
        enter(element);
        vi.advanceTimersByTime(5000);

        leave(element);
        vi.advanceTimersByTime(60000);

        expect(leaving(element)).toBe(false);
    });

    it("still leaves at once when its close button is pressed while held", () => {
        const element = toast.info("Hello");
        enter(element);

        element.querySelector(".toast__close").click();

        expect(leaving(element)).toBe(true);
        leave(element);
        vi.advanceTimersByTime(200);
        expect(toasts()).toHaveLength(0);
        expect(vi.getTimerCount()).toBe(0);
    });

    it("holds nothing on a toast that stays until dismissed", () => {
        const element = toast.info("Hello", {timeoutMs: 0});
        enter(element);
        leave(element);

        vi.advanceTimersByTime(60000);

        expect(leaving(element)).toBe(false);
        expect(vi.getTimerCount()).toBe(0);
    });

    /** A replaced strip is gone, so its clock must not go on to fire. */
    it("cancels a replaced dialog strip's clock", () => {
        document.body.innerHTML = '<div class="modal-content"><div class="modal-footer"><button id="save">Save</button></div></div>';
        document.querySelector(".modal-content").getBoundingClientRect = () => ({height: 100});
        document.getElementById("save").dispatchEvent(new Event("pointerdown", {bubbles: true}));

        toast.success("Preset saved.");
        toast.error("The preset could not be saved.");

        expect(vi.getTimerCount()).toBe(1);
    });
});

describe("a toast with an action", () => {
    it("shows the action as a button between the message and the close button", () => {
        toast.success("Removed 2 tracks", {action: {label: "Undo", onClick: () => {}}});
        const parts = [...document.querySelector(".toast").children].map((child) => child.className);

        expect(parts).toEqual(["fa-solid fa-circle-check toast__icon", "toast__msg", "btn btn--sm toast__action", "toast__close"]);
        expect(document.querySelector(".toast__action").textContent).toBe("Undo");
        expect(document.querySelector(".toast__action").type).toBe("button");
    });

    it("runs the action once and leaves when it is pressed", () => {
        const onClick = vi.fn();
        toast.success("Removed 2 tracks", {timeoutMs: 0, action: {label: "Undo", onClick}});
        document.querySelector(".toast__action").click();

        expect(onClick).toHaveBeenCalledTimes(1);
        vi.advanceTimersByTime(200);
        expect(toasts()).toHaveLength(0);
    });

    it("offers no button without an action", () => {
        toast.success("Saved");

        expect(document.querySelector(".toast__action")).toBeNull();
    });
});

// A refusal by Library Access is reported by many callers, and each toast of it offers the
// way to the switch without the caller asking.
describe("a toast that reports a Library Access refusal", () => {
    const refusal = "Rename Files cannot run: Library Access is read only. Change it in Settings → General to allow file changes.";

    it("offers the button that opens the switch", () => {
        const assign = vi.fn();
        vi.stubGlobal("location", {...window.location, assign});
        toast.error(refusal);
        const button = document.querySelector(".toast__action");

        expect(button?.textContent).toBe("Open Library Access");
        button?.click();
        expect(assign).toHaveBeenCalledWith("/settings/general?setting=library_read_only#safety");
        vi.unstubAllGlobals();
    });

    it("keeps an action the caller gave", () => {
        toast.warning(refusal, {action: {label: "Undo", onClick: () => {}}});

        expect(document.querySelector(".toast__action")?.textContent).toBe("Undo");
    });

    it("adds nothing to another message or to a success", () => {
        toast.error("The connection did not answer.");
        toast.success(refusal);

        expect(document.querySelector(".toast__action")).toBeNull();
    });
});

describe("a toast pinned to its trigger", () => {
    /**
     * jsdom reports every measurement as zero, so the geometry is driven
     * explicitly: the trigger's rect and the toast's own size are stubbed, and
     * the assertions are about which side the toast lands on and how it is
     * clamped, not about pixel values jsdom could not have produced.
     */
    function trigger({top, bottom, right}) {
        const button = document.createElement("button");
        document.body.appendChild(button);
        button.getBoundingClientRect = () => ({
            top, bottom, right, left: right - 100, width: 100, height: bottom - top, x: right - 100, y: top,
        });
        return button;
    }

    /** @returns {string[]} the toast's `visibility` at each measurement, in order */
    function sizeToasts({width, height}) {
        const measuredWhile = [];
        Object.defineProperty(HTMLElement.prototype, "offsetWidth", {
            configurable: true,
            get() {
                if (!this.classList?.contains("toast")) {
                    return 0;
                }
                measuredWhile.push(this.style.visibility);
                return width;
            },
        });
        Object.defineProperty(HTMLElement.prototype, "offsetHeight", {
            configurable: true,
            get() { return this.classList?.contains("toast") ? height : 0; },
        });
        return measuredWhile;
    }

    const REAL_INNER_WIDTH = window.innerWidth;
    const REAL_INNER_HEIGHT = window.innerHeight;

    afterEach(() => {
        delete HTMLElement.prototype.offsetWidth;
        delete HTMLElement.prototype.offsetHeight;
        window.innerWidth = REAL_INNER_WIDTH;
        window.innerHeight = REAL_INNER_HEIGHT;
    });

    it("floats on the body rather than joining the shared stack", () => {
        sizeToasts({width: 200, height: 40});
        const anchor = trigger({top: 300, bottom: 330, right: 500});

        const element = toast.warning("Preset name is required.", {anchor});

        expect(element.classList.contains("toast--anchored")).toBe(true);
        expect(element.parentElement).toBe(document.body);
        expect(stack()).toBeNull();
    });

    it("sits just above its trigger when there is room", () => {
        sizeToasts({width: 200, height: 40});
        const anchor = trigger({top: 300, bottom: 330, right: 500});

        const element = toast.warning("Careful.", {anchor});

        expect(element.style.top).toBe(`${300 - 40 - 8}px`);
        expect(element.style.left).toBe(`${500 - 200}px`);
    });

    it("flips below the trigger when there is no room above", () => {
        sizeToasts({width: 200, height: 40});
        const anchor = trigger({top: 4, bottom: 34, right: 500});

        const element = toast.warning("Careful.", {anchor});

        expect(element.style.top).toBe(`${34 + 8}px`);
    });

    it("flips below the trigger rather than sitting across the topbar", () => {
        sizeToasts({width: 200, height: 40});
        const topbar = document.createElement("header");
        topbar.className = "topbar";
        topbar.getBoundingClientRect = () => ({top: 0, bottom: 56, left: 0, right: 1000, width: 1000, height: 56, x: 0, y: 0});
        document.body.appendChild(topbar);
        // 80 - 40 - 8 = 32 is room in the viewport, but it is the topbar's.
        const anchor = trigger({top: 80, bottom: 110, right: 500});

        const element = toast.warning("Careful.", {anchor});

        expect(element.style.top).toBe(`${110 + 8}px`);
    });

    it("is clamped inside the viewport rather than running off either edge", () => {
        sizeToasts({width: 200, height: 40});
        window.innerWidth = 400;

        const offRight = toast.warning("Careful.", {anchor: trigger({top: 300, bottom: 330, right: 900})});
        expect(offRight.style.left).toBe(`${400 - 200 - 8}px`);

        const offLeft = toast.warning("Careful.", {anchor: trigger({top: 300, bottom: 330, right: 50})});
        expect(offLeft.style.left).toBe("8px");
    });

    it("stays inside the window's height when it flips below a trigger near the bottom", () => {
        sizeToasts({width: 200, height: 100});
        window.innerHeight = 400;
        // 50 - 100 - 8 leaves no room above, and 380 + 8 below would end at 488.
        const element = toast.error("The file could not be saved.", {anchor: trigger({top: 50, bottom: 380, right: 500})});

        expect(element.style.top).toBe(`${400 - 100 - 8}px`);
    });

    it("keeps its top in sight when the window is shorter than the toast", () => {
        sizeToasts({width: 200, height: 100});
        window.innerHeight = 90;

        const element = toast.error("The file could not be saved.", {anchor: trigger({top: 40, bottom: 70, right: 500})});

        expect(element.style.top).toBe("8px");
    });

    /** Measured while hidden, then revealed. Never visibly jumping into place. */
    it("is measured out of sight and only then made visible", () => {
        const measuredWhile = sizeToasts({width: 200, height: 40});

        const element = toast.warning("Careful.", {anchor: trigger({top: 300, bottom: 330, right: 500})});

        expect(measuredWhile[0]).toBe("hidden");
        expect(element.style.visibility).toBe("");
    });

    describe("when the window resizes while it shows", () => {
        /**
         * A fixed toast with no width of its own shrinks to the room right of its `left`,
         * down to one letter per line. The stub does the same, so a toast measured at a
         * stale `left` reads 12 px wide instead of its natural 200.
         */
        function shrinkToFit() {
            Object.defineProperty(HTMLElement.prototype, "offsetWidth", {
                configurable: true,
                get() {
                    if (!this.classList?.contains("toast")) {
                        return 0;
                    }
                    const room = window.innerWidth - (parseFloat(this.style.left) || 0);
                    return Math.max(12, Math.min(200, room));
                },
            });
            Object.defineProperty(HTMLElement.prototype, "offsetHeight", {
                configurable: true,
                get() { return this.classList?.contains("toast") ? 40 : 0; },
            });
        }

        function resizeTo(width) {
            window.innerWidth = width;
            window.dispatchEvent(new Event("resize"));
        }

        it("is clamped inside the narrowed viewport at its natural width", () => {
            shrinkToFit();
            window.innerWidth = 1280;
            const anchor = trigger({top: 300, bottom: 330, right: 1200});
            const element = toast.success("Marked 1 track for removal", {anchor});
            expect(element.style.left).toBe(`${1200 - 200}px`);

            resizeTo(812);

            expect(element.style.left).toBe(`${812 - 200 - 8}px`);
            expect(parseFloat(element.style.left) + element.offsetWidth).toBeLessThanOrEqual(812 - 8);
        });

        it("follows its anchor to where the narrower layout put it", () => {
            shrinkToFit();
            window.innerWidth = 1280;
            const anchor = trigger({top: 300, bottom: 330, right: 1200});
            const element = toast.success("Marked 1 track for removal", {anchor});

            anchor.getBoundingClientRect = () => ({
                top: 340, bottom: 370, right: 700, left: 600, width: 100, height: 30, x: 600, y: 340,
            });
            resizeTo(812);

            expect(element.style.left).toBe(`${700 - 200}px`);
            expect(element.style.top).toBe(`${340 - 40 - 8}px`);
        });

        it("stops listening once the toast leaves", () => {
            shrinkToFit();
            const added = vi.spyOn(window, "addEventListener");
            const removed = vi.spyOn(window, "removeEventListener");
            const element = toast.success("Marked 1 track for removal", {
                anchor: trigger({top: 300, bottom: 330, right: 500}),
            });
            const listener = added.mock.calls.find(([type]) => type === "resize")[1];

            dismissToast(element);
            vi.advanceTimersByTime(200);

            expect(removed).toHaveBeenCalledWith("resize", listener);
            added.mockRestore();
            removed.mockRestore();
        });
    });

    /**
     * A hidden or replaced element has an all-zero rect, and a toast placed by it would sit
     * at the window's top left, over whatever is there, such as the task monitor's header.
     */
    describe("when its anchor is hidden or replaced", () => {
        it("joins the shared stack when the anchor it is given is already hidden", () => {
            sizeToasts({width: 200, height: 40});
            const anchor = trigger({top: 300, bottom: 330, right: 500});
            anchor.hidden = true;

            const element = toast.success("Task queued (#7).", {anchor});

            expect(element.classList.contains("toast--anchored")).toBe(false);
            expect(element.parentElement).toBe(stack());
        });

        it("joins the shared stack when the anchor it is given has left the page", () => {
            sizeToasts({width: 200, height: 40});
            const anchor = trigger({top: 300, bottom: 330, right: 500});
            anchor.remove();

            const element = toast.success("Task queued (#7).", {anchor});

            expect(element.parentElement).toBe(stack());
        });

        it("moves to the shared stack when its anchor is hidden while it shows", () => {
            sizeToasts({width: 200, height: 40});
            const anchor = trigger({top: 300, bottom: 330, right: 500});
            const element = toast.success("Task queued (#7).", {anchor});
            expect(element.parentElement).toBe(document.body);

            anchor.hidden = true;
            window.dispatchEvent(new Event("resize"));

            expect(element.parentElement).toBe(stack());
            expect(element.classList.contains("toast--anchored")).toBe(false);
            expect(element.style.top).toBe("");
            expect(element.style.left).toBe("");
        });

        it("moves to the shared stack when its anchor is replaced while it shows, with nothing resized", async () => {
            sizeToasts({width: 200, height: 40});
            const anchor = trigger({top: 300, bottom: 330, right: 500});
            const element = toast.success("Task queued (#7).", {anchor});

            anchor.replaceWith(document.createElement("button"));
            await Promise.resolve();

            expect(element.parentElement).toBe(stack());
        });

        it("moves to the shared stack when the button pressed is hidden while the toast shows", () => {
            sizeToasts({width: 200, height: 40});
            const button = trigger({top: 300, bottom: 330, right: 500});
            button.dispatchEvent(new Event("pointerdown", {bubbles: true}));
            const element = toast.info("Saved.");
            expect(element.classList.contains("toast--anchored")).toBe(true);

            button.hidden = true;
            window.dispatchEvent(new Event("resize"));

            expect(element.parentElement).toBe(stack());
        });
    });

    it("falls back to the shared stack when the anchor is not an element", () => {
        const element = toast.warning("Careful.", {anchor: "#save-button"});

        expect(element.classList.contains("toast--anchored")).toBe(false);
        expect(element.parentElement).toBe(stack());
    });
});

describe("a toast that finds its own host", () => {
    /**
     * jsdom gives every element a zero-height rect, and a host with no height is one the
     * chain skips, so every host in here is given a real one. The nested-host test leaves
     * one without, which is how it proves the skip.
     */
    function withHeight(element, height = 40) {
        element.getBoundingClientRect = () => ({
            top: 0, bottom: height, left: 0, right: 200, width: 200, height, x: 0, y: 0,
        });
        return element;
    }

    /** Records the element as the origin, the way a real press does. */
    function press(element) {
        element.dispatchEvent(new Event("pointerdown", {bubbles: true}));
    }

    function dialog() {
        document.body.innerHTML = '<div class="modal-content">'
            + '<div class="modal-body"><button id="in-body">Body</button></div>'
            + '<div class="modal-footer"><button id="save">Save</button></div>'
            + "</div>";
        return withHeight(document.querySelector(".modal-content"));
    }

    const scoped = () => Array.from(document.querySelectorAll(".toast--scoped"));
    const footer = () => document.querySelector(".modal-footer");

    it("lands in the dialog's footer rather than in the shared stack", () => {
        dialog();
        press(document.getElementById("save"));

        const element = toast.success("Preset saved.");

        expect(element.classList.contains("toast--scoped")).toBe(true);
        expect(element.parentElement).toBe(footer());
        expect(stack()).toBeNull();
    });

    it("skips the hidden folder footer when the configure footer is visible", () => {
        const host = dialog();
        const hidden = document.createElement("div");
        hidden.className = "modal-footer";
        hidden.hidden = true;
        host.prepend(hidden);
        press(document.getElementById("save"));

        const element = toast.success("Preset saved.");

        expect(element.parentElement).toBe(document.getElementById("save").parentElement);
        expect(hidden.querySelector(".toast")).toBeNull();
        vi.advanceTimersByTime(2999);
        expect(element.classList.contains("toast--leaving")).toBe(false);
        vi.advanceTimersByTime(1);
        expect(element.classList.contains("toast--leaving")).toBe(true);
    });

    /** A strip is a status line, and a status line has one value. */
    it("replaces the strip already on the host rather than stacking a second", () => {
        dialog();
        press(document.getElementById("save"));

        toast.success("Preset saved.");
        toast.error("The preset could not be saved.");

        expect(scoped()).toHaveLength(1);
        expect(scoped()[0].querySelector(".toast__msg").textContent).toBe("The preset could not be saved.");
    });

    it("takes the host itself when the host declares no action row", () => {
        document.body.innerHTML = '<div data-toast-host id="bulk"><button id="go">Go</button></div>';
        const host = withHeight(document.getElementById("bulk"));
        press(document.getElementById("go"));

        const element = toast.info("Updated 3 jobs.");

        expect(element.parentElement).toBe(host);
        expect(element.classList.contains("toast--scoped")).toBe(true);
    });

    /** Whichever element carries the strip is the one that has to position it. */
    it("makes the element it appends into the strip's containing block", () => {
        dialog();
        press(document.getElementById("save"));

        toast.success("Preset saved.");

        expect(footer().classList.contains("toast-host")).toBe(true);
    });

    it("pins to the trigger when the press was outside any host", () => {
        document.body.innerHTML = '<button id="loose">Scan</button>';
        withHeight(document.getElementById("loose"), 24);
        press(document.getElementById("loose"));

        const element = toast.info("Scan queued.");

        expect(element.classList.contains("toast--anchored")).toBe(true);
        expect(element.parentElement).toBe(document.body);
        expect(stack()).toBeNull();
    });

    /**
     * The task picker closes by setting `hidden` on its modal, which leaves the button that
     * was pressed connected and measuring zero. Pinned to that rect, the toast answering a
     * preset save landed in the top-left corner of the window.
     */
    it("goes to the shared stack when the pressed element is inside a hidden dialog", () => {
        document.body.innerHTML = '<div id="picker" hidden><button id="save-preset">Save</button></div>';
        press(document.getElementById("save-preset"));
        // jsdom measures nothing, so the `hidden` ancestor is spelled on the origin's rect.
        withHeight(document.getElementById("save-preset"), 0);

        const element = toast.success("Preset saved.");

        expect(element.parentElement).toBe(stack());
        expect(element.classList.contains("toast--anchored")).toBe(false);
    });

    it("goes to the shared stack when nothing was pressed", () => {
        document.body.innerHTML = "";

        const element = toast.info("A scan finished.");

        expect(element.parentElement).toBe(stack());
        expect(element.classList.contains("toast--scoped")).toBe(false);
        expect(element.classList.contains("toast--anchored")).toBe(false);
    });

    /** The dialog closed between the press and the answer. Its strip would never be seen. */
    it("goes to the shared stack when the pressed element left the document", () => {
        dialog();
        press(document.getElementById("save"));
        document.body.innerHTML = "";

        expect(toast.error("The preset could not be saved.").parentElement).toBe(stack());
    });

    /** A collapsed panel inside an open dialog is the case this rung exists for. */
    it("skips a host with no height and takes the one around it", () => {
        dialog();
        const inner = document.createElement("div");
        inner.setAttribute("data-toast-host", "");
        inner.innerHTML = '<button id="inner-go">Go</button>';
        document.querySelector(".modal-body").appendChild(inner);
        press(document.getElementById("inner-go"));

        toast.info("Updated.");

        expect(scoped()[0].parentElement).toBe(footer());
    });

    describe("when its footer or its dialog is replaced while it shows", () => {
        /**
         * The Task Monitor's footer is sent again by the server about once a second while a
         * run works, which replaces the element the strip lives in. The answer to a press in
         * that footer has to outlast the swap, or the reader never gets to read it.
         */
        function replaceFooter() {
            const fresh = document.createElement("div");
            fresh.className = "modal-footer";
            fresh.innerHTML = '<button id="save">Save</button>';
            footer().replaceWith(fresh);
            return fresh;
        }

        it("moves into the footer the server sent in its place, with its clock and its message", async () => {
            dialog();
            press(document.getElementById("save"));
            const element = toast.error("Task #12 cannot run: Library Access is read only.");

            vi.advanceTimersByTime(1000);
            const fresh = replaceFooter();
            await Promise.resolve();

            expect(element.isConnected).toBe(true);
            expect(element.parentElement).toBe(fresh);
            expect(fresh.classList.contains("toast-host")).toBe(true);
            expect(element.querySelector(".toast__msg").textContent).toBe("Task #12 cannot run: Library Access is read only.");
            expect(element.classList.contains("toast--leaving")).toBe(false);
        });

        it("survives a footer replaced again and again, as a working run's footer is", async () => {
            dialog();
            press(document.getElementById("save"));
            const element = toast.success("Retrying 3 files as task #13.");

            for (let swap = 0; swap < 5; swap++) {
                vi.advanceTimersByTime(500);
                replaceFooter();
                await Promise.resolve();
            }

            expect(element.parentElement).toBe(footer());
            expect(scoped()).toHaveLength(1);
        });

        it("still leaves when its time is up after the footer was replaced", async () => {
            dialog();
            press(document.getElementById("save"));
            const element = toast.success("Saved.");

            replaceFooter();
            await Promise.resolve();
            vi.advanceTimersByTime(3000);

            expect(element.classList.contains("toast--leaving")).toBe(true);
        });

        it("moves to the shared stack when its dialog closes while it shows", async () => {
            const host = dialog();
            press(document.getElementById("save"));
            const element = toast.success("Dry run #4 stopped, and task #5 runs it for real.");

            host.remove();
            await Promise.resolve();

            expect(element.parentElement).toBe(stack());
            expect(element.classList.contains("toast--scoped")).toBe(false);
            expect(element.classList.contains("toast--leaving")).toBe(false);
        });

        it("leaves a strip that was dismissed with its dialog where it went", async () => {
            const host = dialog();
            press(document.getElementById("save"));
            const element = toast.success("Saved.");

            dismissToastsWithin(host);
            host.remove();
            await Promise.resolve();

            expect(element.parentElement).not.toBe(stack());
            expect(stack()).toBeNull();
        });
    });

    it("forces the shared stack when the caller asked for it", () => {
        dialog();
        press(document.getElementById("save"));

        const element = toast.info("A scan finished.", {placement: "stack"});

        expect(element.parentElement).toBe(stack());
        expect(scoped()).toHaveLength(0);
    });

    it("lets an explicit anchor beat the host", () => {
        dialog();
        const field = document.createElement("input");
        document.querySelector(".modal-body").appendChild(field);
        field.getBoundingClientRect = () => ({top: 300, bottom: 330, left: 400, right: 500, width: 100, height: 30, x: 400, y: 300});
        press(document.getElementById("save"));

        const element = toast.warning("Enter a preset name.", {anchor: field});

        expect(element.classList.contains("toast--anchored")).toBe(true);
        expect(element.parentElement).toBe(document.body);
        expect(scoped()).toHaveLength(0);
    });

    /**
     * A `<summary>` is not focusable on click in Chrome, and the press lands on the
     * `<details>` around it, so neither the tag names nor focus would have caught it. The
     * affected-files disclosure in the move dialog is one, and a toast fired after pressing
     * it went to the corner.
     */
    it("counts a disclosure control as a press", () => {
        dialog();
        const details = document.createElement("details");
        details.innerHTML = "<summary>1 file</summary><p>one.mp3</p>";
        document.querySelector(".modal-body").appendChild(details);

        press(details.querySelector("summary"));

        expect(toast.success("Preset saved.").parentElement).toBe(footer());
    });

    /** Focus is the keyboard's press: Enter on a focused button fires no pointerdown. */
    it("reads focus as a press, so the keyboard reaches the same host", () => {
        dialog();
        document.getElementById("save").dispatchEvent(new Event("focusin", {bubbles: true}));

        expect(toast.success("Preset saved.").parentElement).toBe(footer());
    });
});

describe("a page's head", () => {
    /**
     * jsdom measures nothing, so the topbar, the page head, and a trigger get the rects a
     * page would give them. A toast in the corner stack or above a trigger must leave the
     * head's buttons free, such as the Task Dashboard's Run Task beside a failed run's toast.
     */
    function box(element, {top, bottom, left = 0, right = 1000}) {
        element.getBoundingClientRect = () => ({top, bottom, left, right, width: right - left, height: bottom - top, x: left, y: top});
        return element;
    }

    function page({headBottom}) {
        const topbar = box(document.createElement("header"), {top: 0, bottom: 56});
        topbar.className = "topbar";
        const head = box(document.createElement("div"), {top: 56, bottom: headBottom});
        head.setAttribute("data-page-head", "");
        head.innerHTML = '<button type="button" id="run-task">Run Task</button>';
        document.body.append(topbar, head);
        return head;
    }

    afterEach(async () => {
        delete HTMLElement.prototype.offsetWidth;
        delete HTMLElement.prototype.offsetHeight;
        // A toast pinned to a trigger stops following it once the page lets the trigger go, which
        // it is told of on the next microtask, so that happens here rather than after the window
        // of the test is gone.
        document.body.innerHTML = "";
        await Promise.resolve();
    });

    it("keeps the corner stack below the head", () => {
        page({headBottom: 140});

        toast.error("Script Tasks failed.", {placement: "stack"});

        expect(stack().style.top).toBe(`${140 + 8}px`);
    });

    it("leaves the stack where its stylesheet puts it once the head has scrolled under the topbar", () => {
        page({headBottom: 40});

        toast.error("Script Tasks failed.", {placement: "stack"});

        expect(stack().style.top).toBe("");
    });

    it("moves the stack with the head when the page scrolls", () => {
        const head = page({headBottom: 140});
        toast.error("Script Tasks failed.", {placement: "stack"});

        box(head, {top: 6, bottom: 90});
        document.dispatchEvent(new Event("scroll"));

        expect(stack().style.top).toBe(`${90 + 8}px`);
    });

    it("flips below a trigger under the head rather than rising across the head's buttons", () => {
        Object.defineProperty(HTMLElement.prototype, "offsetWidth", {configurable: true, get() { return this.classList?.contains("toast") ? 200 : 0; }});
        Object.defineProperty(HTMLElement.prototype, "offsetHeight", {configurable: true, get() { return this.classList?.contains("toast") ? 40 : 0; }});
        page({headBottom: 140});
        const anchor = box(document.createElement("button"), {top: 160, bottom: 190, left: 400, right: 500});
        document.body.appendChild(anchor);

        const element = toast.error("The run did not start.", {anchor});

        expect(element.style.top).toBe(`${190 + 8}px`);
    });

    it("still sits beside a trigger inside the head itself", () => {
        Object.defineProperty(HTMLElement.prototype, "offsetWidth", {configurable: true, get() { return this.classList?.contains("toast") ? 200 : 0; }});
        Object.defineProperty(HTMLElement.prototype, "offsetHeight", {configurable: true, get() { return this.classList?.contains("toast") ? 40 : 0; }});
        const head = page({headBottom: 140});
        const anchor = box(head.querySelector("#run-task"), {top: 70, bottom: 100, left: 400, right: 500});

        const element = toast.error("The run did not start.", {anchor});

        expect(element.style.top).toBe(`${100 + 8}px`);
    });
});

describe("where a toast's button goes", () => {
    /** Lays every message out at `width` pixels, as a browser would. */
    function messagesMeasure(width) {
        return vi.spyOn(HTMLElement.prototype, "getBoundingClientRect").mockImplementation(function () {
            const measured = this.classList.contains("toast__msg") ? width : 0;
            return /** @type {DOMRect} */ ({width: measured, height: measured, top: 0, left: 0, right: measured, bottom: measured, x: 0, y: 0, toJSON: () => ({})});
        });
    }

    it("moves the button under a message that its label squeezes", () => {
        const measure = messagesMeasure(28);
        const element = toast.success("Tabularr is scanning Example Show.", {placement: "stack", action: {label: "Open in Media Table", onClick: () => {}}});
        measure.mockRestore();

        expect(element.classList.contains("toast--action-below")).toBe(true);
    });

    it("keeps the button beside a message with room, and a toast with no button as it is", () => {
        const measure = messagesMeasure(220);
        const beside = toast.success("Removed 2 tracks.", {placement: "stack", action: {label: "Undo", onClick: () => {}}});
        measure.mockRestore();
        const squeezed = messagesMeasure(28);
        const plain = toast.success("Saved.", {placement: "stack"});
        squeezed.mockRestore();

        expect(beside.classList.contains("toast--action-below")).toBe(false);
        expect(plain.classList.contains("toast--action-below")).toBe(false);
    });
});
