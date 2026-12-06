import {SETTINGS_SAVE_SETTLE_DELAY_MS} from "app/settings-form";
import {initPathTranslation} from "app/settings-path-translation";

/** The server-rendered shape: rows container, Add, and a Save that ships disabled. */
function render(rowsHtml = "") {
    document.body.innerHTML = `
        <div id="path-translation-block">
            <select name="client_filesystem"><option value="windows" selected>Windows</option><option value="posix">POSIX</option></select>
            <div id="path-translation-rows">${rowsHtml}</div>
            <button id="add-path-translation" type="button">Add mapping</button>
            <button id="save-path-translation" type="button" disabled>Save Path Translation</button>
            <span id="path-translation-status"></span>
        </div>
    `;
}

function row(serverPath = "", clientPrefix = "") {
    return `
        <div class="path-mapping-row">
            <input type="text" name="server_path[]" value="${serverPath}" aria-label="Server path">
            <input type="text" name="client_prefix[]" value="${clientPrefix}" aria-label="Client prefix">
            <button type="button" class="path-mapping-remove">x</button>
        </div>
    `;
}

const saveBtn = () => document.getElementById("save-path-translation");
const addBtn = () => document.getElementById("add-path-translation");
const status = () => document.getElementById("path-translation-status");

/** jsdom does not fire input events on programmatic value assignment. */
function type(input, value) {
    input.value = value;
    input.dispatchEvent(new Event("input", {bubbles: true}));
}

describe("General settings path translation", () => {
    beforeEach(() => {
        render();
    });

    it("adds server-first rows and removes them through the delegated handler", () => {
        initPathTranslation();

        addBtn().click();

        const added = document.querySelector(".path-mapping-row");
        const inputs = added.querySelectorAll("input");
        expect(inputs).toHaveLength(2);
        expect(inputs[0].name).toBe("server_path[]");
        expect(inputs[0].getAttribute("aria-label")).toBe("Server path");
        expect(inputs[1].name).toBe("client_prefix[]");
        expect(inputs[1].getAttribute("aria-label")).toBe("Client root");

        added.querySelector(".path-mapping-remove").click();
        expect(document.querySelector(".path-mapping-row")).toBeNull();
    });

    it("adds empty inputs with accessible labels", () => {
        initPathTranslation();
        addBtn().click();
        const inputs = document.querySelector(".path-mapping-row").querySelectorAll("input");
        expect(inputs[0].placeholder).toBe("");
        expect(inputs[1].placeholder).toBe("");
        expect(inputs[0].getAttribute("aria-label")).toBe("Server path");
        expect(inputs[1].getAttribute("aria-label")).toBe("Client root");
    });

    /** A path holds folder names, so it reads in the direction of its own first letter. */
    it("adds inputs that take their direction from the path in them", () => {
        initPathTranslation();
        addBtn().click();
        const inputs = document.querySelector(".path-mapping-row").querySelectorAll("input");
        expect(inputs[0].getAttribute("dir")).toBe("auto");
        expect(inputs[1].getAttribute("dir")).toBe("auto");
    });

    describe("Save button state", () => {
        it("stays disabled on an untouched page", () => {
            render(row("/srv/library/media", "z:"));
            initPathTranslation();

            expect(saveBtn().disabled).toBe(true);
        });

        it("enables when a rendered value is edited, and disables again when reverted", () => {
            render(row("/srv/library/media", "z:"));
            initPathTranslation();

            const input = document.querySelector('input[name="client_prefix[]"]');
            type(input, "x:");
            expect(saveBtn().disabled).toBe(false);

            type(input, "z:");
            expect(saveBtn().disabled).toBe(true);
        });

        it("ignores an empty row: adding one is not a change until it is filled in", () => {
            render(row("/srv/library/media", "z:"));
            initPathTranslation();

            addBtn().click();
            expect(saveBtn().disabled).toBe(true);

            type(document.querySelectorAll('input[name="server_path[]"]')[1], "/mnt/tv");
            expect(saveBtn().disabled).toBe(false);
        });

        it("enables when a persisted row is removed", () => {
            render(row("/srv/library/media", "z:"));
            initPathTranslation();

            document.querySelector(".path-mapping-remove").click();
            expect(saveBtn().disabled).toBe(false);
        });

        it("enables when the client filesystem changes", () => {
            render(row("/srv/library/media", "z:"));
            initPathTranslation();

            const filesystem = document.querySelector('[name="client_filesystem"]');
            filesystem.value = "posix";
            filesystem.dispatchEvent(new Event("change", {bubbles: true}));

            expect(saveBtn().disabled).toBe(false);
        });

        it("re-baselines after a successful save so the button goes quiet again", async () => {
            render(row("/srv/library/media", "z:"));
            initPathTranslation();

            type(document.querySelector('input[name="client_prefix[]"]'), "x:");
            expect(saveBtn().disabled).toBe(false);

            status().innerHTML = '<div class="inline-status inline-status--success inline-status--fade"><span class="inline-status__text">Saved.</span></div>';
            saveBtn().dispatchEvent(new CustomEvent("htmx:afterRequest", {
                detail: {successful: true, target: status()},
            }));
            saveBtn().disabled = false;
            await new Promise((resolve) => setTimeout(resolve, SETTINGS_SAVE_SETTLE_DELAY_MS + 10));
            expect(saveBtn().disabled).toBe(true);
        });

        it("disables while saving and restores the button after a request failure", async () => {
            render(row("/srv/library/media", "z:"));
            initPathTranslation();

            type(document.querySelector('input[name="client_prefix[]"]'), "x:");
            saveBtn().dispatchEvent(new CustomEvent("htmx:beforeRequest"));
            expect(saveBtn().disabled).toBe(true);

            saveBtn().dispatchEvent(new CustomEvent("htmx:afterRequest", {detail: {successful: false}}));
            await new Promise((resolve) => setTimeout(resolve, SETTINGS_SAVE_SETTLE_DELAY_MS + 10));

            expect(saveBtn().disabled).toBe(false);
        });

        it("keeps the edited values retryable after a validation error response", async () => {
            render(row("/srv/library/media", "z:"));
            initPathTranslation();

            type(document.querySelector('input[name="client_prefix[]"]'), "invalid");
            saveBtn().dispatchEvent(new CustomEvent("htmx:beforeRequest"));
            status().innerHTML = '<div class="inline-status inline-status--error"><span class="inline-status__text">Invalid root.</span></div>';
            saveBtn().dispatchEvent(new CustomEvent("htmx:afterRequest", {
                detail: {successful: true, target: status()},
            }));
            await new Promise((resolve) => setTimeout(resolve, SETTINGS_SAVE_SETTLE_DELAY_MS + 10));

            expect(saveBtn().disabled).toBe(false);
        });
    });
});
