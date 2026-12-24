/**
 * The images of the cues of the Spelling step: which image belongs to which cue, where each line of an
 * image stands over its line of text, and the requests for the images near the screen.
 *
 * The step knows of every image when it opens, its times, its size, and its lines, so a row has its height
 * before its image is there. The images themselves come a few dozen at a time, for the rows in the page
 * alone, and the page forgets the ones shown longest ago.
 */

/**
 * One line of an image, in pixels of the track: its first row and the one after its last, its left and right
 * edge, and the row its letters stand on.
 *
 * @typedef {[number, number, number, number, number]} ImageLine
 * @typedef {{start: number, end: number, width: number, height: number, lines: ImageLine[]}} CueImage an image with
 *   no lines is shown whole, in its own colors
 * @typedef {{track: number, letter: number, images: CueImage[]}} ImageTrack `letter` is how high a capital letter of
 *   the usual line is
 * @typedef {import("app/subtitle-step-table").EditedCue} EditedCue
 * @typedef {{url: string, own: boolean}} Loaded
 */

/** How far the start of a cue may lie from that of its image, in milliseconds, which a video's own clock rounds. */
const SAME_START = 40;

/** How high a capital letter of the page's font is, as a share of its size. */
const CAPITAL = 0.698;

/** How much wider or narrower than it is a line of an image is drawn, so its words stand over those of the text. */
const NARROWEST = 0.86;
const WIDEST = 1.16;

/** With no text under it, a line whose letters are this many times as high as the track's is drawn by its own height. */
const LARGE = 1.6;

/**
 * The images of each cue of the list, by their place in the track. A cue has the image it was read from,
 * wherever a person moved it since, and both halves of a split cue have it. An image whose cue is gone, as after
 * two cues were merged, goes to the cue that shows at its time.
 *
 * @param {EditedCue[]} cues in the order of their starts
 * @param {EditedCue[]} original the file's own cues
 * @param {{start: number, end: number}[]} images in the order of their starts
 * @returns {number[][]}
 */
export function pairImages(cues, original, images) {
    const startOf = new Map(original.map((cue) => [cue.from, cue.start]));
    /** @type {number[][]} */
    const pairs = cues.map(() => []);
    const taken = new Set();
    cues.forEach((cue, index) => {
        const image = nearestStart(images, startOf.get(cue.from) ?? cue.start);
        if (image >= 0) {
            pairs[index].push(image);
            taken.add(image);
        }
    });
    images.forEach((image, number) => {
        const index = taken.has(number) ? -1 : mostTogether(cues, image);
        if (index >= 0) {
            pairs[index].push(number);
        }
    });
    pairs.forEach((numbers) => numbers.sort((a, b) => a - b));
    return pairs;
}

/**
 * @param {{start: number}[]} images
 * @param {number} start
 * @returns {number} the image that starts with a cue, or -1
 */
function nearestStart(images, start) {
    let low = 0;
    let high = images.length;
    while (low < high) {
        const middle = (low + high) >> 1;
        if (images[middle].start < start) {
            low = middle + 1;
        } else {
            high = middle;
        }
    }
    const near = [low - 1, low].filter((index) => images[index] && Math.abs(images[index].start - start) <= SAME_START);
    return near.sort((a, b) => Math.abs(images[a].start - start) - Math.abs(images[b].start - start))[0] ?? -1;
}

/**
 * @param {EditedCue[]} cues
 * @param {{start: number, end: number}} image
 * @returns {number} the cue that shows for the most of the image's time, and for half of it at least, or -1
 */
function mostTogether(cues, image) {
    let best = -1;
    let most = (image.end - image.start) / 2;
    for (let index = 0; index < cues.length && cues[index].start < image.end; index++) {
        const together = Math.min(cues[index].end, image.end) - Math.max(cues[index].start, image.start);
        if (together >= most && together > 0) {
            [best, most] = [index, together];
        }
    }
    return best;
}

/**
 * How large a line of an image is drawn over text of this size: the scale that makes its capital letters as
 * high as the text's, and the one across, which brings its width to that of the text within what still looks
 * like the same letters.
 *
 * The capitals are as high as the track's usual ones, because a line of small letters alone does not show how
 * high its capitals would be. A line in letters of another size, as a title or a line a disc made smaller to fit
 * the picture, is drawn by its own height, which it shows by its width beside that of its text.
 *
 * @param {ImageLine} line
 * @param {number} letter
 * @param {number} em the size of the text, in pixels
 * @param {number} [textWidth] how wide the line of text under it is, or 0 for none
 * @returns {{across: number, down: number, width: number}}
 */
export function lineScale([top, , left, right, base], letter, em, textWidth = 0) {
    const own = Math.max(1, base - top);
    const scaleOf = (/** @type {number} */ height) => (CAPITAL * em) / height;
    const wide = Math.max(1, right - left);
    const off = (/** @type {number} */ height) => Math.abs(Math.log(textWidth / (wide * scaleOf(height))));
    const isOther = letter <= 0 || (textWidth > 0 ? off(letter) > Math.log(WIDEST) && off(own) < off(letter) : own > letter * LARGE);
    const down = scaleOf(isOther ? own : letter);
    const plain = wide * down;
    const pull = textWidth > 0 ? Math.min(WIDEST, Math.max(NARROWEST, textWidth / plain)) : 1;
    return {across: down * pull, down, width: plain * pull};
}

/**
 * The size the text of a cue and its image are drawn at, so the longest line of both fits the column.
 *
 * @param {number[]} widths how wide each line of the text and of the image is at the full size
 * @param {number} room
 * @param {number} em the full size
 * @param {number} least the smallest size
 * @returns {number}
 */
export function fittingSize(widths, room, em, least) {
    const widest = Math.max(1, ...widths);
    return widest <= room ? em : Math.max(least, Math.floor((em * room * 10) / widest) / 10);
}

/**
 * Asks for images and keeps those shown last. Every number asked for in one turn of the page goes into one
 * request, and one is sent at a time, so a fast scroll asks for what it stops at rather than for all it passed.
 *
 * @param {{load: (numbers: number[]) => Promise<Map<number, Loaded>>, wanted: () => number[], shown: (numbers: number[]) => void,
 *   failed: (error: unknown) => void, most?: number, kept?: number}} how `wanted` names the images of the rows in the page,
 *   those on the screen first, and `shown` hears which of them have come
 */
export function imageLoader({load, wanted, shown, failed, most = 40, kept = 400}) {
    /** @type {Map<number, Loaded | null>} null for an image the track does not give */
    const images = new Map();
    let isBusy = false;
    let isAsked = false;
    let isStopped = false;

    const send = async () => {
        isAsked = false;
        if (isBusy || isStopped) {
            return;
        }
        const numbers = wanted().filter((number) => !images.has(number)).slice(0, most);
        if (numbers.length === 0) {
            return;
        }
        isBusy = true;
        try {
            const came = await load(numbers);
            numbers.forEach((number) => images.set(number, came.get(number) ?? null));
            forget(wanted());
            isBusy = false;
            if (!isStopped) {
                shown(numbers);
                void ask();
            }
        } catch (error) {
            isBusy = false;
            if (!isStopped) {
                failed(error);
            }
        }
    };

    const forget = (/** @type {number[]} */ needed) => {
        const inPage = new Set(needed);
        for (const number of images.keys()) {
            if (images.size <= kept) {
                return;
            }
            if (!inPage.has(number)) {
                images.delete(number);
            }
        }
    };

    let answer = Promise.resolve();
    /** @returns {Promise<void>} once the images asked for came, or failed to */
    const ask = () => {
        if (!isAsked && !isStopped) {
            isAsked = true;
            answer = Promise.resolve().then(send);
        }
        return answer;
    };

    return {
        ask,
        /** @param {number} number @returns {Loaded | null | undefined} undefined until it came */
        get(number) {
            const image = images.get(number);
            if (image !== undefined) {
                images.delete(number);
                images.set(number, image);
            }
            return image;
        },
        stop() {
            isStopped = true;
        },
    };
}
