/**
 * A tag set that Send to My Tabularr sent: the media table hands it to the Title Tags page, whose Tag Sets
 * review reads and shows it, and nothing is imported before that review's Add.
 *
 * The media table already asked the website, so it leaves the answer in this tab's session storage for
 * the page it opens, which asks again only when that storage cannot be read. Every page that an address
 * opens on what was sent asks through {@link askForSent}, which asks the person first while Online Presets
 * is off.
 */
import {confirmDialog} from "app/confirm";
import {requestJson} from "app/json-request";
import {ONLINE_PRESET_HOST} from "app/online-preset-link";
import {openReview} from "app/settings-title-tags-sets";
import {toast} from "app/toast";

/** What the media table puts after the `#` of the Title Tags page's address, with the set's id. */
const ARRIVAL = /^#tag-set-review=([0-9a-f]{8})$/;

/** The key of the answer the media table leaves for the Title Tags page. */
const KEPT = "tabularr.sent-tag-set";

/** The id the address held when the page loaded. */
let arrived = ARRIVAL.exec(globalThis.location?.hash ?? "")?.[1] ?? "";

/** What the question calls each thing an address can send, in its title. */
const SENT_TITLE = {preset: "Preset", collection: "Collection", "tag set": "Tag Set"};

/**
 * Asks for what an address sent. Any page can open such an address, so this server is first asked whether
 * Online Presets is off, which asks the website nothing, and while it is off the person is asked before
 * the website is. With Online Presets on the website is asked at once.
 *
 * @param {string} url this server's address that asks the website
 * @param {string} link the link on the website of what was sent
 * @param {"preset"|"collection"|"tag set"} what
 * @returns {Promise<Awaited<ReturnType<typeof requestJson>>|null>} the website's answer, or null when the person declined
 */
export async function askForSent(url, link, what) {
    const first = await requestJson(url, {form: {link, arrival: "1"}, headers: {"HX-Request": "true"}});
    if (!first.ok) {
        return first;
    }
    if (first.data?.data?.ask_first !== false && !await confirmDialog({
        title: `Ask ${ONLINE_PRESET_HOST} for This ${SENT_TITLE[what]}?`,
        message: `A link opened Tabularr to review a ${what} from ${ONLINE_PRESET_HOST}. Online Presets is off, so Tabularr has not asked the website for it yet.`,
        detail: `Asking sends the ID of the ${what} to ${ONLINE_PRESET_HOST}. Nothing is saved before you review the ${what} and save it. Choose Cancel if you did not send it yourself.`,
        okLabel: "Ask the Website",
        initialFocus: "cancel",
    })) {
        return null;
    }
    toast.info(`Asking ${ONLINE_PRESET_HOST} for the ${what} you sent…`);
    return requestJson(url, {form: {link}, headers: {"HX-Request": "true"}});
}

/**
 * Opens the Title Tags page on the review of a set the website sent, leaving the website's file of it for
 * that page.
 *
 * @param {string} id
 * @param {string} file the set's file as the website gave it
 */
export function handOverSentTagSet(id, file) {
    try {
        sessionStorage.setItem(KEPT, JSON.stringify({id, file}));
    } catch {
        // The page asks the website again.
    }
    location.assign(`/settings/tags#tag-set-review=${id}`);
}

/**
 * The file the media table left for a set, or "".
 * @param {string} id
 * @returns {string}
 */
function keptFile(id) {
    try {
        const kept = JSON.parse(sessionStorage.getItem(KEPT) ?? "null");
        sessionStorage.removeItem(KEPT);
        return kept?.id === id && typeof kept.file === "string" ? kept.file : "";
    } catch {
        return "";
    }
}

/**
 * Opens the review of the set the address names, once the Title Tags page has loaded.
 *
 * @param {string} [sent] the set's id
 * @returns {Promise<void>}
 */
export async function reviewSentTagSetOnArrival(sent = takeArrival()) {
    if (!/^[0-9a-f]{8}$/.test(sent)) {
        return;
    }
    let file = keptFile(sent);
    if (file === "") {
        const asked = await askForSent("/ui/media/presets/online/link", `https://${ONLINE_PRESET_HOST}/p/${sent}`, "tag set");
        if (asked === null) {
            return;
        }
        file = asked.ok && asked.data?.data?.kind === "tag_set" ? String(asked.data.data.file ?? "") : "";
        if (file === "") {
            toast.error(asked.message || `The tag set you sent could not be read from ${ONLINE_PRESET_HOST}.`);
            return;
        }
    }
    const read = await requestJson("/ui/tags/sets/preview", {form: {source: "file", set_json: file}, headers: {"HX-Request": "true"}});
    const preview = read.data?.data;
    if (!read.ok || !preview) {
        toast.error(read.message || "The tag set could not be read.");
        return;
    }
    if (preview.refused !== "" || !preview.plan) {
        toast.error(`${preview.refused} It cannot be imported.`);
        return;
    }
    openReview(preview, "sent");
}

/** @returns {string} */
function takeArrival() {
    const sent = arrived;
    arrived = "";
    if (sent !== "" && ARRIVAL.test(location.hash)) {
        history.replaceState(history.state, "", location.pathname + location.search);
    }
    return sent;
}
