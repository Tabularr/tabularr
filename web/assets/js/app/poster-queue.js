/**
 * The posters a page of cards asks for, a few at a time.
 *
 * A poster the server holds is one quick answer, and a few of those go at once. One it has to
 * fetch from its source holds a PHP worker for as long as the source takes, so a page asks for one
 * of those at a time, and the server answers 503 while another page's is under way. Two workers
 * then always leave one for the pages. A request that got no answer, as while Tabularr starts again,
 * says nothing about the poster, so the page waits before it asks for any and then asks again, as
 * app/picture-retry does for every other picture.
 *
 * A card that left the screen before its turn is never asked for, so a fling over a thousand cards
 * asks for the ones it stops at.
 *
 * Once every card on screen has its poster, the page asks at a low priority for the posters of the
 * next screen that the server holds, a few at a time, and remembers them, so a card shows its
 * poster at once when it comes on screen. Only a poster the server holds and whose address names a
 * version is asked for ahead, so a poster that must come from its source never holds a PHP worker
 * for a card nobody sees, and each scroll replaces the list, so a fling asks ahead only where it
 * stops.
 *
 * The page remembers the posters it has shown, so a card that scrolls away and comes back, or a
 * grid built again for another library, filter, or sort, shows its poster at once with no request.
 * The memory is keyed by the poster's address, which a changed poster changes, so it never shows an
 * old picture for a new match. An address that names no version is of a poster whose source the
 * server asks at the next look, so the memory shows it only to the rows it was asked for, and rows
 * the server sent again ask for it again.
 */

import {busyWaitMs, isWithoutAnswer} from "app/picture-retry";

/**
 * How many bytes of posters the page remembers. The posters the artwork cache holds are 500 pixels
 * high and 63 KB at the median, so this is room for about 1,000 of them.
 */
export const REMEMBERED_BYTES = 64 * 1024 * 1024;

/**
 * @typedef {object} Remembered
 * @property {string} url the poster's address on the server
 * @property {string} address the object address the picture is shown by
 * @property {number} bytes
 * @property {Set<HTMLImageElement>} shownBy the images that show it now
 * @property {object | null} look the row it was asked for when its address names no version, and null for one that names a version
 */

/**
 * Whether a poster's address names a version, which the server gives it while it holds the picture
 * and has no reason to ask its source again. The server lets a browser keep such an address's
 * answer for a day, and answers any other after asking the source when that is due, so only an
 * address with a version names one picture.
 *
 * @param {string} url
 * @returns {boolean}
 */
export function namesAVersion(url) {
    return /[?&]v=[^&]/.test(url);
}

/**
 * The posters a page has shown, the least recently shown given up first once they hold more bytes
 * than the bound. A poster given up while a card still shows it keeps its object address until the
 * last such card lets it go, because revoking it would leave that card a broken picture.
 */
export class PosterMemory {
    /** @param {number} limit the most bytes it holds */
    constructor(limit = REMEMBERED_BYTES) {
        this.limit = limit;
        this.bytes = 0;
        /** @type {Map<string, Remembered>} by address of the poster, the least recently shown first */
        this.posters = new Map();
        /** @type {Map<HTMLImageElement, Remembered>} what each image shows */
        this.images = new Map();
    }

    /**
     * Whether the page remembers a poster.
     *
     * @param {string} url
     * @returns {boolean}
     */
    has(url) {
        return this.posters.has(url);
    }

    /**
     * Remembers a poster asked for ahead of its card, which no image shows yet. A poster
     * remembered already keeps its picture, and the new object address is given up.
     *
     * @param {string} url an address that names a version, see {@link namesAVersion}
     * @param {string} address
     * @param {number} bytes
     */
    hold(url, address, bytes) {
        if (this.posters.has(url)) {
            URL.revokeObjectURL(address);
            return;
        }
        const remembered = {url, address, bytes, shownBy: new Set(), look: null};
        this.posters.set(url, remembered);
        this.bytes += bytes;
        this.fit(remembered);
    }

    /**
     * Shows a remembered poster in an image, and makes it the most recently shown.
     *
     * A poster whose address names no version is shown only to the look it was asked for, which
     * is the row a card draws: the same row is a card that scrolled away and came back, and
     * another row is what the server sent later, when the poster's source may have been due.
     *
     * @param {HTMLImageElement} image
     * @param {string} url the poster's address on the server
     * @param {object | null} [look] the row the image is drawn for
     * @returns {boolean} whether the poster was remembered
     */
    show(image, url, look = null) {
        const remembered = this.posters.get(url);
        if (remembered === undefined || (remembered.look !== null && remembered.look !== look)) {
            return false;
        }
        this.posters.delete(url);
        this.posters.set(url, remembered);
        this.letGo(image);
        remembered.shownBy.add(image);
        this.images.set(image, remembered);
        image.src = remembered.address;
        return true;
    }

    /**
     * Remembers a poster an image shows now, decoded. When the poster is remembered already,
     * because two cards of one title asked at once, the image shows the remembered one and the
     * new object address is given up. A poster remembered for another look is replaced by this
     * answer, which is the newer one.
     *
     * @param {HTMLImageElement} image
     * @param {string} url
     * @param {string} address
     * @param {number} bytes
     * @param {object | null} [look] the row the image is drawn for
     */
    keep(image, url, address, bytes, look = null) {
        if (this.show(image, url, look)) {
            URL.revokeObjectURL(address);
            return;
        }
        this.letGo(image);
        this.giveUp(url);
        // An address without a version that no row asked for is remembered for no later look.
        const remembered = {url, address, bytes, shownBy: new Set([image]), look: namesAVersion(url) ? null : look ?? {}};
        this.posters.set(url, remembered);
        this.images.set(image, remembered);
        this.bytes += bytes;
        this.fit(remembered);
    }

    /**
     * Gives up the least recently shown posters until the rest fit the bound, but never the one
     * just remembered.
     *
     * @param {Remembered} newest
     */
    fit(newest) {
        for (const [oldest, given] of this.posters) {
            if (this.bytes <= this.limit || given === newest) {
                break;
            }
            this.giveUp(oldest);
        }
    }

    /**
     * Stops remembering a poster. Its object address goes once no card shows it.
     *
     * @param {string} url
     */
    giveUp(url) {
        const given = this.posters.get(url);
        if (given === undefined) {
            return;
        }
        this.posters.delete(url);
        this.bytes -= given.bytes;
        if (given.shownBy.size === 0) {
            URL.revokeObjectURL(given.address);
        }
    }

    /**
     * Says an image no longer shows its poster, which stays remembered unless it was given up.
     *
     * @param {HTMLImageElement} image
     * @returns {boolean} whether the image showed a remembered poster
     */
    letGo(image) {
        const remembered = this.images.get(image);
        if (remembered === undefined) {
            return false;
        }
        this.images.delete(image);
        remembered.shownBy.delete(image);
        if (remembered.shownBy.size === 0 && this.posters.get(remembered.url) !== remembered) {
            URL.revokeObjectURL(remembered.address);
        }
        return true;
    }

    /** Gives every poster up, when the page goes. */
    clear() {
        const addresses = new Set([...this.posters.values(), ...this.images.values()].map((remembered) => remembered.address));
        addresses.forEach((address) => URL.revokeObjectURL(address));
        this.posters.clear();
        this.images.clear();
        this.bytes = 0;
    }
}

/** The memory every grid of the page shares, so a grid built again shows what the last one did. */
const pageMemory = new PosterMemory();
let clearsOnUnload = false;

/**
 * Gives up every poster the page remembers, which the page does when it unloads. A page the browser
 * keeps for its Back button keeps them, because it may be shown again.
 */
export function forgetShownPosters() {
    pageMemory.clear();
}

/** Posters the server holds that a page asks for at once. */
export const HELD_AT_ONCE = 4;

/** Posters the server has to fetch that a page asks for at once. */
export const FETCHED_AT_ONCE = 1;

/**
 * Posters of the next screen that a page asks for at once, fewer than the ones on screen, so a card
 * that comes on screen is never kept waiting behind them for long.
 */
export const AHEAD_AT_ONCE = 2;

/** How long cards must rest on screen before their posters are asked for. */
const REST_MS = 80;

/**
 * @typedef {object} Wanted
 * @property {HTMLImageElement} image
 * @property {string} url
 * @property {boolean} held whether the server holds the poster
 * @property {object | null} look the row the image is drawn for
 * @property {() => void} shown
 * @property {boolean} inView
 * @property {AbortController | null} request
 * @property {number} notBefore
 * @property {number} busy how many times in a row the server was too busy for it
 */

/**
 * @typedef {object} Ahead
 * @property {string} url
 * @property {AbortController | null} request
 * @property {number} notBefore
 */

export class PosterQueue {
    /** @param {PosterMemory} memory the posters the page has shown, which every grid of a page shares */
    constructor(memory = pageMemory) {
        /** @type {Map<HTMLImageElement, Wanted>} */
        this.wanted = new Map();
        this.timer = 0;
        this.stopped = false;
        /**
         * @type {Map<HTMLImageElement, string>} The object address each image decodes, to be given
         * up with it, because the memory holds a poster only once it decoded.
         */
        this.addresses = new Map();
        this.memory = memory;
        /** @type {Set<HTMLImageElement>} the images that show a poster of the memory */
        this.showing = new Set();
        /** @type {Map<string, Ahead>} the next screen's posters, in the order they come on screen */
        this.ahead = new Map();
        /** How many requests in a row got no answer, and until when no poster is asked for because of it. */
        this.silences = 0;
        this.silentUntil = 0;
        if (memory === pageMemory && !clearsOnUnload) {
            clearsOnUnload = true;
            addEventListener("pagehide", (event) => {
                if (!event.persisted) {
                    forgetShownPosters();
                }
            });
        }
    }

    /**
     * Shows a poster the page has shown before in an image at once, with no request and no wait.
     *
     * @param {HTMLImageElement} image
     * @param {string} url
     * @param {object | null} [look] the row the image is drawn for, see {@link PosterMemory.show}
     * @returns {boolean} whether the page remembered the poster
     */
    showRemembered(image, url, look = null) {
        if (this.stopped || !this.memory.show(image, url, look)) {
            return false;
        }
        this.showing.add(image);
        return true;
    }

    /**
     * Puts an image's poster in the queue, where it waits until want() says it is on screen.
     *
     * @param {HTMLImageElement} image
     * @param {string} url
     * @param {boolean} held
     * @param {() => void} shown called once the poster is decoded and in place
     * @param {object | null} [look] the row the image is drawn for, see {@link PosterMemory.show}
     */
    add(image, url, held, shown, look = null) {
        this.wanted.set(image, {image, url, held, look, shown, inView: false, request: null, notBefore: 0, busy: 0});
    }

    /**
     * Says an image is on screen, so its poster may be asked for.
     *
     * @param {HTMLImageElement} image
     */
    want(image) {
        const entry = this.wanted.get(image);
        if (entry && !entry.inView) {
            // A poster asked for ahead shows at once, with no request.
            if (entry.request === null && this.memory.show(image, entry.url, entry.look)) {
                this.wanted.delete(image);
                this.showing.add(image);
                entry.shown();
                return;
            }
            entry.inView = true;
            entry.notBefore = Math.max(entry.notBefore, performance.now() + REST_MS);
        }
    }

    /**
     * Takes an image out and cancels its request. A picture it was still decoding is given up, and
     * one the page remembers stays remembered.
     *
     * @param {HTMLImageElement} image
     */
    forget(image) {
        const entry = this.wanted.get(image);
        entry?.request?.abort();
        this.wanted.delete(image);
        const address = this.addresses.get(image);
        if (address !== undefined) {
            URL.revokeObjectURL(address);
            this.addresses.delete(image);
        }
        this.showing.delete(image);
        if (this.memory.letGo(image) || address !== undefined) {
            image.removeAttribute("src");
        }
    }

    /**
     * Names the posters of the next screen, nearest first, which replace the ones named before. A
     * request for a poster no longer named is canceled, and a poster the page remembers already, or
     * whose address names no version, is left out.
     *
     * @param {string[]} urls
     */
    lookAhead(urls) {
        if (this.stopped) {
            return;
        }
        const notBefore = performance.now() + REST_MS;
        /** @type {Map<string, Ahead>} */
        const next = new Map();
        for (const url of urls) {
            if (namesAVersion(url) && !next.has(url) && !this.memory.has(url)) {
                next.set(url, this.ahead.get(url) ?? {url, request: null, notBefore});
            }
        }
        for (const [url, entry] of this.ahead) {
            if (!next.has(url)) {
                entry.request?.abort();
            }
        }
        this.ahead = next;
    }

    /** Asks for the next posters, in the order the cards stand. */
    run() {
        if (this.stopped) {
            return;
        }
        const now = performance.now();
        if (this.silentUntil > now) {
            window.clearTimeout(this.timer);
            this.timer = window.setTimeout(() => this.run(), Math.max(1, this.silentUntil - now));
            return;
        }
        let held = 0;
        let fetched = 0;
        let soonest = Infinity;
        // A card on screen that waits for its poster keeps the next screen's posters waiting, but
        // not one that waits only because the server was too busy to fetch it.
        let onScreenWaits = false;
        for (const entry of this.wanted.values()) {
            if (entry.request !== null) {
                held += entry.held ? 1 : 0;
                fetched += entry.held ? 0 : 1;
                onScreenWaits = onScreenWaits || entry.inView;
            }
        }
        for (const entry of this.wanted.values()) {
            if (entry.request !== null || !entry.inView) {
                continue;
            }
            if (entry.notBefore > now) {
                soonest = Math.min(soonest, entry.notBefore);
                onScreenWaits = onScreenWaits || entry.busy === 0;
                continue;
            }
            onScreenWaits = true;
            if (entry.held ? held >= HELD_AT_ONCE : fetched >= FETCHED_AT_ONCE) {
                continue;
            }
            held += entry.held ? 1 : 0;
            fetched += entry.held ? 0 : 1;
            void this.ask(entry);
        }
        if (!onScreenWaits) {
            let going = 0;
            for (const entry of this.ahead.values()) {
                going += entry.request === null ? 0 : 1;
            }
            for (const entry of this.ahead.values()) {
                if (going >= AHEAD_AT_ONCE) {
                    break;
                }
                if (entry.request !== null) {
                    continue;
                }
                if (entry.notBefore > now) {
                    soonest = Math.min(soonest, entry.notBefore);
                    continue;
                }
                going++;
                void this.askAhead(entry);
            }
        }
        window.clearTimeout(this.timer);
        if (Number.isFinite(soonest)) {
            this.timer = window.setTimeout(() => this.run(), Math.max(1, soonest - now));
        }
    }

    /** @param {Wanted} entry */
    async ask(entry) {
        const request = new AbortController();
        entry.request = request;
        let again = false;
        let answered = true;
        try {
            const response = await fetch(entry.url, {
                signal: request.signal,
                credentials: "same-origin",
                headers: {"Accept": "image/*"},
            });
            if (response.status === 503) {
                again = true;
            } else if (isWithoutAnswer(response.status)) {
                answered = false;
            } else if (response.ok) {
                const blob = await response.blob();
                const address = URL.createObjectURL(blob);
                if (request.signal.aborted) {
                    URL.revokeObjectURL(address);
                } else {
                    entry.image.src = address;
                    this.addresses.set(entry.image, address);
                    // An answer that is not a picture the browser can decode leaves the card its
                    // initials, because showing the image would show the broken picture icon.
                    const decoded = await entry.image.decode().then(() => true, () => false);
                    if (decoded && !request.signal.aborted) {
                        this.addresses.delete(entry.image);
                        this.memory.keep(entry.image, entry.url, address, blob.size, entry.look);
                        this.showing.add(entry.image);
                        entry.shown();
                    }
                }
            }
        } catch {
            // A canceled request leaves the card its initials.
            answered = request.signal.aborted;
        }
        entry.request = null;
        if (!answered) {
            this.silences++;
            this.silentUntil = performance.now() + busyWaitMs(this.silences);
        } else if (!request.signal.aborted) {
            this.silences = 0;
        }
        if (this.wanted.get(entry.image) === entry) {
            if (again) {
                // The server holds what it fetches, so the next try may be a quick one.
                entry.busy++;
                entry.notBefore = performance.now() + busyWaitMs(entry.busy);
                this.wanted.delete(entry.image);
                this.wanted.set(entry.image, entry);
            } else if (answered) {
                this.wanted.delete(entry.image);
            }
        }
        this.run();
    }

    /**
     * Asks at a low priority for a poster of the next screen, and remembers it once it decoded. An
     * answer that is not a picture is given up, and the card asks again when it comes on screen.
     *
     * @param {Ahead} entry
     */
    async askAhead(entry) {
        const request = new AbortController();
        entry.request = request;
        try {
            const response = await fetch(entry.url, {
                signal: request.signal,
                credentials: "same-origin",
                headers: {"Accept": "image/*"},
                priority: "low",
            });
            if (response.ok) {
                const blob = await response.blob();
                const address = URL.createObjectURL(blob);
                const picture = new Image();
                picture.src = address;
                const decoded = await picture.decode().then(() => true, () => false);
                if (decoded && !request.signal.aborted && !this.stopped) {
                    this.memory.hold(entry.url, address, blob.size);
                } else {
                    URL.revokeObjectURL(address);
                }
            }
        } catch {
            // A canceled or failed request leaves the poster to the card's own request.
        }
        entry.request = null;
        if (this.ahead.get(entry.url) === entry) {
            this.ahead.delete(entry.url);
        }
        this.run();
    }

    /** Ends every request when the grid goes, and leaves the posters it showed to the page's memory. */
    stop() {
        this.stopped = true;
        window.clearTimeout(this.timer);
        for (const entry of this.ahead.values()) {
            entry.request?.abort();
        }
        this.ahead.clear();
        for (const image of new Set([...this.wanted.keys(), ...this.addresses.keys(), ...this.showing])) {
            this.forget(image);
        }
    }
}
