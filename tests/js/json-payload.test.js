import {describe, expect, it} from "vitest";
import {parsePayload} from "app/json-payload";
import {extractErrorMessage} from "app/core";

describe("parsePayload", () => {
    it.each([{}, {status: "completed"}, [], null, undefined, 0, false, true])("preserves an already decoded payload: %j", payload => {
        expect(parsePayload(payload)).toBe(payload);
    });

    it.each([{status: "completed"}, [1], null, 0, false, true, "text"])("decodes JSON without excluding primitives: %j", payload => {
        expect(parsePayload(JSON.stringify(payload))).toEqual(payload);
    });

    it.each(["", "{bad", "<html>Error</html>", "undefined"])("returns null for malformed JSON: %s", detail => {
        expect(parsePayload(detail)).toBeNull();
        expect(parsePayload(detail, {objectOnly: true})).toBeNull();
    });

    it.each([{}, {status: "completed"}, []])("keeps objects and arrays with objectOnly: %j", payload => {
        expect(parsePayload(payload, {objectOnly: true})).toBe(payload);
        expect(parsePayload(JSON.stringify(payload), {objectOnly: true})).toEqual(payload);
    });

    it.each([null, undefined, 0, false, true, "text"])("excludes decoded primitives with objectOnly: %j", payload => {
        expect(parsePayload(payload, {objectOnly: true})).toBeNull();
        if (payload !== undefined) {
            expect(parsePayload(JSON.stringify(payload), {objectOnly: true})).toBeNull();
        }
    });

    it.each([
        ['{"error":"Refused."}', "Refused."],
        ['{"error":{"message":"Refused."}}', "Refused."],
        ['{"ok":false,"message":"Refused."}', "Refused."],
        ['{"ok":true,"message":"Ignored."}', "Restore failed."],
        ["<html>Error</html>", "Restore failed."],
        ["null", "Restore failed."],
        [undefined, "Restore failed."],
    ])("uses the existing error-message reader for an HTMX response: %s", (body, expected) => {
        expect(extractErrorMessage(parsePayload(body), "Restore failed.")).toBe(expected);
    });

    it("preserves the fields of a successful HTMX release response", () => {
        expect(parsePayload('{"freed":"16 MB","note":"Done."}')).toEqual({freed: "16 MB", note: "Done."});
    });
});
