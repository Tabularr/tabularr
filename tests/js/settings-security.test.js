import {afterEach, describe, expect, it, vi} from "vitest";

vi.mock("app/confirm", () => ({confirmDialog: vi.fn()}));
vi.mock("app/combobox", () => ({getCombobox: vi.fn()}));

const {getCombobox} = await import("app/combobox");
const {confirmDialog} = await import("app/confirm");
const {initSecurityPage, mergeBlockList} = await import("app/settings-security");

/**
 * A stand-in for the page's comboboxes, whose `setValue` fires the bubbling `change` the real
 * hidden input fires.
 *
 * @param {Object<string, string>} values
 */
function fakeComboboxes(values) {
    getCombobox.mockImplementation((id) => id in values
        ? {
            getValue: () => values[id],
            setValue: (value) => {
                values[id] = value;
                document.getElementById("security-auth-form").dispatchEvent(new Event("change", {bubbles: true}));
            },
        }
        : null);
}

describe("Allowed networks fill buttons", () => {
    afterEach(() => {
        document.body.innerHTML = "";
        vi.clearAllMocks();
    });

    function render(serverPreset) {
        document.body.innerHTML = `
            <form id="security-auth-form">
                <input id="allowed_networks" name="allowed_networks" value="">
                <button type="button" id="allowed-networks-server" data-allowed-networks-preset="${serverPreset}"></button>
                <button type="button" id="allowed-networks-tailscale" data-allowed-networks-preset="100.64.0.0/10"></button>
            </form>`;
        fakeComboboxes({authentication_method: "forms", network_access: "local_only"});
        initSecurityPage();
    }

    it("adds each button's blocks to the field without repeating one", () => {
        render("2001:db8:1::/64, 203.0.113.0/24");
        const input = document.getElementById("allowed_networks");
        const events = [];
        input.addEventListener("input", () => events.push("input"));
        input.addEventListener("change", () => events.push("change"));

        document.getElementById("allowed-networks-tailscale").click();
        expect(input.value).toBe("100.64.0.0/10");

        document.getElementById("allowed-networks-server").click();
        document.getElementById("allowed-networks-tailscale").click();
        expect(input.value).toBe("100.64.0.0/10, 2001:db8:1::/64, 203.0.113.0/24");
        expect(events).toEqual(["input", "change", "input", "change", "input", "change"]);
    });

    it("keeps what the user typed", () => {
        render("2001:db8:1::/64");
        const input = document.getElementById("allowed_networks");
        input.value = "10.8.0.0/24 2001:db8:1::/64";

        document.getElementById("allowed-networks-server").click();

        expect(input.value).toBe("10.8.0.0/24, 2001:db8:1::/64");
    });

    it("merges block lists in either separator", () => {
        expect(mergeBlockList("", "")).toBe("");
        expect(mergeBlockList(" a,b ", "b\nc")).toBe("a, b, c");
    });
});

describe("Network access", () => {
    afterEach(() => {
        document.body.innerHTML = "";
        vi.clearAllMocks();
    });

    function render(values) {
        document.body.innerHTML = `
            <form id="security-auth-form">
                <p id="network-access-hint" hidden></p>
            </form>`;
        fakeComboboxes(values);
        initSecurityPage();
    }

    function change() {
        document.getElementById("security-auth-form").dispatchEvent(new Event("change", {bubbles: true}));
    }

    it("moves Anywhere to Local Network Only while authentication is turned off, and back", () => {
        const values = {authentication_method: "forms", network_access: "anywhere"};
        render(values);

        values.authentication_method = "none";
        change();
        expect(values.network_access).toBe("local_only");
        expect(document.getElementById("network-access-hint").hidden).toBe(true);

        values.authentication_method = "basic";
        change();
        expect(values.network_access).toBe("anywhere");
    });

    it("leaves a choice the user made after the move", () => {
        const values = {authentication_method: "forms", network_access: "anywhere"};
        render(values);

        values.authentication_method = "none";
        change();
        values.network_access = "anywhere";
        change();
        expect(values.network_access).toBe("anywhere");
        expect(document.getElementById("network-access-hint").hidden).toBe(false);

        values.authentication_method = "forms";
        change();
        expect(values.network_access).toBe("anywhere");
        expect(document.getElementById("network-access-hint").hidden).toBe(true);
    });

    it("shows the hint for a stored Anywhere with no password", () => {
        render({authentication_method: "none", network_access: "anywhere"});

        expect(document.getElementById("network-access-hint").hidden).toBe(false);
    });

    it("never moves Local Network Only", () => {
        const values = {authentication_method: "forms", network_access: "local_only"};
        render(values);

        values.authentication_method = "none";
        change();

        expect(values.network_access).toBe("local_only");
    });
});

describe("Anywhere over plain HTTP", () => {
    afterEach(() => {
        document.body.innerHTML = "";
        vi.clearAllMocks();
    });

    const SAVE = "/settings/security/save";

    /**
     * The form, with the note the server renders on a plain HTTP page alone.
     *
     * @param {Object<string, string>} values
     * @param {string|null} storedAccess null for a page served over HTTPS, which has no note
     */
    function render(values, storedAccess) {
        const note = storedAccess === null
            ? ""
            : `<p id="security-plain-http-note" data-stored-access="${storedAccess}" hidden></p>`;
        document.body.innerHTML = `<form id="security-auth-form" hx-post="${SAVE}">${note}</form>`;
        fakeComboboxes(values);
        initSecurityPage();
    }

    function note() {
        return document.getElementById("security-plain-http-note");
    }

    /**
     * Sends the form's htmx:confirm, as htmx does before a request, and the configRequest that
     * follows once the request is issued.
     *
     * @param {string} [path]
     * @returns {Promise<{asked: boolean, issued: boolean, parameters: Object<string, string>}>}
     */
    async function save(path = SAVE) {
        const form = document.getElementById("security-auth-form");
        const parameters = {};
        let issued = false;
        const confirm = new CustomEvent("htmx:confirm", {
            bubbles: true,
            cancelable: true,
            detail: {
                path,
                issueRequest: () => {
                    issued = true;
                    form.dispatchEvent(new CustomEvent("htmx:configRequest", {bubbles: true, detail: {path, parameters}}));
                },
            },
        });
        const asked = !form.dispatchEvent(confirm);
        if (!asked) {
            confirm.detail.issueRequest();
        }
        await new Promise((resolve) => setTimeout(resolve, 0));

        return {asked, issued, parameters};
    }

    it("shows its note while the save would turn Anywhere on", () => {
        const values = {authentication_method: "forms", network_access: "local_only"};
        render(values, "local_only");
        expect(note().hidden).toBe(true);

        values.network_access = "anywhere";
        document.getElementById("security-auth-form").dispatchEvent(new Event("change", {bubbles: true}));
        expect(note().hidden).toBe(false);
    });

    it("asks before the save, and a declined dialog sends nothing", async () => {
        confirmDialog.mockResolvedValue(false);
        render({authentication_method: "forms", network_access: "anywhere"}, "local_only");

        const answer = await save();

        expect(answer.asked).toBe(true);
        expect(confirmDialog).toHaveBeenCalledTimes(1);
        expect(confirmDialog.mock.calls[0][0].detail).toContain("unencrypted");
        expect(confirmDialog.mock.calls[0][0].detail).toContain("HTTPS");
        expect(answer.issued).toBe(false);
    });

    it("sends the confirmation with the one save it confirms", async () => {
        confirmDialog.mockResolvedValue(true);
        render({authentication_method: "forms", network_access: "anywhere"}, "local_only");

        const answer = await save();
        expect(answer.issued).toBe(true);
        expect(answer.parameters).toEqual({accept_plain_http: "1"});

        confirmDialog.mockResolvedValue(false);
        const other = await save("/settings/security/tokens");
        expect(other.asked).toBe(false);
        expect(other.parameters).toEqual({});
    });

    it("asks nothing over HTTPS or while Anywhere is stored", async () => {
        render({authentication_method: "forms", network_access: "anywhere"}, null);
        expect((await save()).asked).toBe(false);

        render({authentication_method: "forms", network_access: "anywhere"}, "anywhere");
        expect(note().hidden).toBe(true);
        expect((await save()).asked).toBe(false);
        expect(confirmDialog).not.toHaveBeenCalled();
    });

    it("asks nothing again once a save stored Anywhere", async () => {
        confirmDialog.mockResolvedValue(true);
        render({authentication_method: "forms", network_access: "anywhere"}, "local_only");
        await save();
        const target = document.createElement("span");
        target.innerHTML = '<div class="inline-status inline-status--success">Saved.</div>';
        document.getElementById("security-auth-form").dispatchEvent(new CustomEvent("htmx:afterRequest", {
            bubbles: true,
            detail: {successful: true, target, requestConfig: {path: SAVE}},
        }));

        expect(note().dataset.storedAccess).toBe("anywhere");
        expect((await save()).asked).toBe(false);
        expect(confirmDialog).toHaveBeenCalledTimes(1);
    });
});

describe("Security settings", () => {
    afterEach(() => {
        document.body.innerHTML = "";
        vi.clearAllMocks();
    });

    it("keeps Access Policy visible while authentication is disabled", () => {
        document.body.innerHTML = `
            <form id="security-auth-form">
                <div class="settings-row"><input id="security_username"></div>
                <div class="settings-row"><input id="security_password"></div>
                <div class="settings-row"><input id="security_password_confirmation"></div>
                <section id="security-access-policy"></section>
                <div id="security-disabled-note" hidden></div>
            </form>`;
        getCombobox.mockImplementation((id) => id === "authentication_method"
            ? {getValue: () => "none"}
            : null);

        initSecurityPage();

        expect(document.getElementById("security-access-policy").hidden).toBe(false);
        expect(document.getElementById("security_username").closest(".settings-row").hidden).toBe(true);
        expect(document.getElementById("security-disabled-note").hidden).toBe(false);
    });

    it("shows the local-address warning only until trusted proxies are configured", () => {
        let method = "forms";
        let requirement = "disabled_for_local_addresses";
        document.body.innerHTML = `
            <form id="security-auth-form">
                <div class="settings-row"><input id="security_username"></div>
                <div class="settings-row"><input id="security_password"></div>
                <div class="settings-row"><input id="security_password_confirmation"></div>
                <input id="trusted_proxies">
                <div id="security-local-address-warning" hidden></div>
                <div id="security-disabled-note" hidden></div>
            </form>`;
        getCombobox.mockImplementation((id) => ({
            getValue: () => id === "authentication_method" ? method : requirement,
        }));

        initSecurityPage();
        const warning = document.getElementById("security-local-address-warning");
        expect(warning.hidden).toBe(false);

        const proxies = document.getElementById("trusted_proxies");
        proxies.value = "10.0.0.2";
        proxies.dispatchEvent(new Event("input", {bubbles: true}));
        expect(warning.hidden).toBe(true);

        proxies.value = "";
        requirement = "enabled";
        document.getElementById("security-auth-form").dispatchEvent(new Event("change", {bubbles: true}));
        expect(warning.hidden).toBe(true);

        method = "none";
        requirement = "disabled_for_local_addresses";
        document.getElementById("security-auth-form").dispatchEvent(new Event("change", {bubbles: true}));
        expect(warning.hidden).toBe(true);
    });

    it("says every visitor signs in when the local exemption is chosen under Anywhere", () => {
        let access = "local_only";
        document.body.innerHTML = `
            <form id="security-auth-form">
                <div class="settings-row"><input id="security_username"></div>
                <div class="settings-row"><input id="security_password"></div>
                <div class="settings-row"><input id="security_password_confirmation"></div>
                <input id="trusted_proxies">
                <div id="security-local-address-warning" hidden></div>
                <div id="security-local-exemption-off" hidden></div>
            </form>`;
        getCombobox.mockImplementation((id) => ({
            getValue: () => ({authentication_method: "forms", authentication_required: "disabled_for_local_addresses", network_access: access})[id],
        }));

        initSecurityPage();
        const off = document.getElementById("security-local-exemption-off");
        const warning = document.getElementById("security-local-address-warning");
        expect(off.hidden).toBe(true);
        expect(warning.hidden).toBe(false);

        access = "anywhere";
        document.getElementById("security-auth-form").dispatchEvent(new Event("change", {bubbles: true}));
        expect(off.hidden).toBe(false);
        expect(warning.hidden).toBe(true);
    });
});

describe("A refused host name", () => {
    afterEach(() => {
        document.body.innerHTML = "";
        vi.clearAllMocks();
    });

    /** The form with the notice of two refused names, each with its Add and Dismiss buttons. */
    function render() {
        document.body.innerHTML = `
            <div id="page-scroll">
            <form id="security-auth-form">
                <div class="settings-row" id="row-allowed-host-names">
                    <div class="settings-row-extra" data-settings-form-exclude>
                        <div id="security-refused-host-names"><span>
                            <span class="settings-row-actions"><code>media.lan</code>
                                <button type="button" id="add-1">Add</button><button type="button" id="dismiss-1">Dismiss</button></span>
                            <span class="settings-row-actions"><code>nas.lan</code>
                                <button type="button" id="add-2">Add</button><button type="button" id="dismiss-2">Dismiss</button></span>
                        </span></div>
                    </div>
                    <input type="text" id="allowed_host_names" name="allowed_host_names" value="nas">
                </div>
            </form>
            </div>`;
        fakeComboboxes({authentication_method: "forms", network_access: "local"});
        initSecurityPage();
    }

    /** The event the answer to Add or Dismiss raises on the pressed button. */
    function settle(id, allowed) {
        document.getElementById(id).dispatchEvent(new CustomEvent("host-name-settled", {bubbles: true, detail: {allowed}}));
    }

    it("leaves the notice in place and writes the new list into the field after Add", () => {
        render();
        const kept = document.getElementById("page-scroll");

        settle("add-1", "nas, media.lan");

        expect(document.getElementById("page-scroll")).toBe(kept);
        expect(document.getElementById("add-1")).toBeNull();
        expect(document.getElementById("add-2")).not.toBeNull();
        expect(document.getElementById("allowed_host_names").value).toBe("nas, media.lan");
        expect(document.activeElement).toBe(document.getElementById("add-2"));
    });

    it("keeps an edit of the field and adds the name to it", () => {
        render();
        const field = document.getElementById("allowed_host_names");
        field.value = "nas, office";

        settle("add-1", "nas, media.lan");

        expect(field.value).toBe("nas, office, media.lan");
    });

    it("takes the notice away with its last name after Dismiss, and the field keeps the focus", () => {
        render();
        settle("dismiss-1", null);
        settle("dismiss-2", null);

        expect(document.getElementById("security-refused-host-names")).toBeNull();
        expect(document.getElementById("allowed_host_names").value).toBe("nas");
        expect(document.activeElement).toBe(document.getElementById("allowed_host_names"));
    });
});
