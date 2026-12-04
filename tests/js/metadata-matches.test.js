import {afterEach, beforeAll, describe, expect, it, vi} from "vitest";
import {installActionDelegation} from "app/actions";
import {initMetadataMatches, openMetadataMatches} from "app/metadata-matches";

const page = {load: vi.fn(), refreshDetail: vi.fn()};

beforeAll(() => {
    // The wiring is delegated to the body, so one registration serves every test.
    installActionDelegation();
    initMetadataMatches(page);
});

afterEach(() => {
    document.body.innerHTML = "";
    vi.clearAllMocks();
});

describe("opening the dialog", () => {
    it("asks for one title, and for none without a title", () => {
        openMetadataMatches(31486);
        openMetadataMatches(0);
        openMetadataMatches(Number.NaN);

        expect(page.load.mock.calls).toEqual([["/partials/ctx-dialog/metadata-matches?title_id=31486"]]);
    });

    it("opens from the Overview's link for its title", () => {
        document.body.innerHTML = '<button data-action="metadata-matches.open" data-title-id="9"></button>';

        document.querySelector('[data-action="metadata-matches.open"]').click();

        expect(page.load).toHaveBeenCalledWith("/partials/ctx-dialog/metadata-matches?title_id=9");
    });
});

describe("a change made in the dialog", () => {
    it("draws the detail panel again while the dialog is open", () => {
        document.body.innerHTML = '<div role="dialog"><h2 id="metadata-matches-heading">Metadata Matches</h2></div>';

        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true}));

        expect(page.refreshDetail).toHaveBeenCalledOnce();
    });

    it("leaves the panel alone when the change came from elsewhere", () => {
        document.body.dispatchEvent(new CustomEvent("provider-matches-changed", {bubbles: true}));

        expect(page.refreshDetail).not.toHaveBeenCalled();
    });
});
