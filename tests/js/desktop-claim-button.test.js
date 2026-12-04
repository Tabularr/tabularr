// @vitest-environment jsdom
import {readFileSync} from "node:fs";
import {resolve} from "node:path";
import {beforeEach, describe, expect, it, vi} from "vitest";

// The shell evaluates this file in the claim page. It is one function in parentheses, so it is a
// value here.
const install = (0, eval)(readFileSync(resolve("desktop/src/claim_button.js"), "utf8"));

const PAGE = "<main><div class=\"card\"><form class=\"auth-form\" method=\"post\" action=\"/claim\">"
    + "<input name=\"code\"><button type=\"submit\">Claim</button></form></div></main>";

function shell(invokeImpl) {
    const invoke = vi.fn(invokeImpl);
    return {tauri: {core: {invoke}}, invoke};
}

const part = () => document.getElementById("shell-claim");
const ask = () => part().querySelector("button");
const note = () => part().querySelector("p").textContent;
const alert = () => part().querySelector("[role=alert]");
const settle = () => new Promise((done) => setTimeout(done, 0));

const NOTE = "Asks for an administrator's password.";

beforeEach(() => {
    document.body.innerHTML = PAGE;
});

describe("the claim page's Enter the Claim Code button", () => {
    it("is put after the form once, and asks nothing by itself", () => {
        const {tauri, invoke} = shell(() => Promise.resolve(null));
        install(tauri);
        install(tauri);

        expect(document.querySelectorAll("#shell-claim")).toHaveLength(1);
        expect(part().previousElementSibling).toBe(document.querySelector("form"));
        expect(ask().textContent).toBe("Enter the Claim Code");
        expect(ask().type).toBe("button");
        expect(note()).toBe(NOTE);
        expect(alert().style.display).toBe("none");
        expect(invoke).not.toHaveBeenCalled();
    });

    it("is on no page but the claim form, and in no browser", () => {
        install(undefined);
        expect(part()).toBeNull();

        document.body.innerHTML = PAGE.replace("/claim", "/login");
        install(shell(() => Promise.resolve(null)).tauri);
        expect(part()).toBeNull();
    });

    it("hands the shell nothing and takes nothing from it", async () => {
        const {tauri, invoke} = shell(() => Promise.resolve("ABCD-EFGH-JKLM-NPQ2"));
        install(tauri);
        ask().click();
        await settle();

        expect(invoke.mock.calls).toEqual([["enter_claim_code"]]);
        expect(document.querySelector("input").value).toBe("");
        expect(document.body.innerHTML).not.toContain("ABCD");
    });

    it("waits without taking the code field, then says why it was not entered", async () => {
        let refuse;
        const {tauri} = shell(() => new Promise((resolve, reject) => {
            refuse = reject;
        }));
        install(tauri);
        ask().click();

        expect(ask().disabled).toBe(true);
        expect(note()).toBe("Waiting for an administrator's password.");
        const field = document.querySelector("input");
        expect(field.disabled).toBe(false);
        field.value = "typed meanwhile";

        refuse({said: "The password prompt was closed.", claimed: false});
        await settle();

        expect(alert().textContent).toBe("The password prompt was closed.");
        expect(alert().style.display).toBe("");
        expect(alert().querySelector("a")).toBeNull();
        expect(ask().disabled).toBe(false);
        expect(note()).toBe(NOTE);
        expect(document.activeElement).toBe(field);
        expect(field.value).toBe("typed meanwhile");
    });

    it("offers to open an install somebody else claimed", async () => {
        const {tauri} = shell(() => Promise.reject({said: "Tabularr was claimed already.", claimed: true}));
        install(tauri);
        ask().click();
        await settle();

        expect(alert().textContent).toBe("Tabularr was claimed already. Open Tabularr");
        expect(alert().querySelector("a").getAttribute("href")).toBe("/");
        expect(document.querySelector("input").disabled).toBe(false);
    });

    it("shows a refusal of the shell itself, which is plain text", async () => {
        install(shell(() => Promise.reject("enter_claim_code not allowed by ACL")).tauri);
        ask().click();
        await settle();

        expect(alert().textContent).toBe("enter_claim_code not allowed by ACL");
    });

    it("takes the last refusal away when it asks again", async () => {
        const {tauri, invoke} = shell(() => Promise.reject("Not this time."));
        install(tauri);
        ask().click();
        await settle();
        invoke.mockImplementation(() => new Promise(() => {}));
        ask().click();

        expect(alert().style.display).toBe("none");
        expect(alert().textContent).toBe("");
    });
});
